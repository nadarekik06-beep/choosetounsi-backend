<?php

namespace Tests\Feature\Chat;

use App\Models\SellerSubscription;
use App\Models\User;
use App\Services\Chat\ActionFactory;
use App\Services\Chat\GroqClient;
use App\Services\ChatMemory;
use App\Services\CommissionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * POST /api/ai/chat end to end, with Groq mocked as unavailable (so the
 * "always reply" fallbacks are what's tested) and throwaway users/orders
 * rolled back after each test.
 *
 * Run only this folder:  php vendor/bin/phpunit tests/Feature/Chat
 */
class ChatEndpointTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(GroqClient::class, function ($mock) {
            $mock->shouldReceive('chatJson')->andReturnNull();
            $mock->shouldReceive('chat')->andReturnNull();
        });
    }

    private function chat(string $message, ?string $token = null, ?string $session = null, ?string $locale = null)
    {
        // Sanctum's guard caches the resolved user, and withHeaders() persists
        // across requests in a test — reset both so a "guest" call is really anonymous.
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        return $this->withHeaders($token ? ['Authorization' => "Bearer {$token}"] : [])
            ->postJson('/api/ai/chat', [
                'message'    => $message,
                'session_id' => $session ?? 'test_' . Str::random(12),
            ] + ($locale ? ['locale' => $locale] : []));
    }

    private function makeUser(string $role = 'client'): User
    {
        return User::create([
            'name'      => 'Chat Test ' . Str::random(5),
            'email'     => 'chat_' . Str::random(10) . '@test.local',
            'password'  => bcrypt('secret-password'),
            'role'      => $role,
            'is_active' => true,
        ]);
    }

    private function makeOrder(User $user, string $status = 'out_for_delivery'): string
    {
        $number = 'ORD-' . strtoupper(Str::random(8));
        DB::table('orders')->insert([
            'user_id'        => $user->id,
            'order_number'   => $number,
            'total_amount'   => 42.5,
            'status'         => $status,
            'payment_status' => 'unpaid',
            'payment_method' => 'cod',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);
        return $number;
    }

    public function test_response_shape_is_always_complete(): void
    {
        $this->chat('hello')
            ->assertOk()
            ->assertJsonStructure(['success', 'reply', 'language', 'intent', 'products', 'steps', 'actions'])
            ->assertJsonPath('intent', 'greeting')
            ->assertJsonCount(4, 'actions');
    }

    public function test_how_to_answer_uses_live_plan_prices_and_commission(): void
    {
        $res  = $this->chat('what are the seller plans?')->assertOk()->assertJsonPath('intent', 'become_vendor');
        $text = collect($res->json('steps'))->map(fn ($s) => $s['title'] . ' ' . $s['description'])->implode("\n");

        $red   = (int) SellerSubscription::PLAN_PRICES['red'];
        $black = (int) SellerSubscription::PLAN_PRICES['black'];
        $range = app(CommissionService::class)->rateRangeForPlan('black');

        $this->assertStringContainsString("{$red} DT", $text);
        $this->assertStringContainsString("{$black} DT", $text);
        $this->assertStringContainsString((int) $range['min'] . '–' . (int) $range['max'] . '%', $text);
    }

    public function test_every_link_action_is_internal(): void
    {
        $messages = ['comment devenir vendeur ?', 'how do I pay?', 'I want to return a product', 'I forgot my password', 'what categories do you have?', 'where is my order?'];

        foreach ($messages as $message) {
            foreach ($this->chat($message)->json('actions') as $action) {
                $this->assertContains($action['type'], ['link', 'quick_reply']);
                if ($action['type'] === 'link') {
                    $this->assertTrue(ActionFactory::isAllowedUrl($action['url']), "{$message} → {$action['url']}");
                } else {
                    $this->assertNotEmpty($action['message']);
                }
            }
        }
    }

    public function test_guest_asking_for_orders_gets_a_login_button(): void
    {
        $res = $this->chat('where is my order?')->assertOk()->assertJsonPath('intent', 'track_order');

        $this->assertSame([], $res->json('steps'));
        $this->assertContains('/auth/login?redirect=/orders', array_column($res->json('actions'), 'url'));
    }

    public function test_orders_are_only_shown_to_their_owner(): void
    {
        $alice = $this->makeUser();
        $bob   = $this->makeUser();
        $aliceOrder = $this->makeOrder($alice);
        $bobOrder   = $this->makeOrder($bob, 'delivered');

        $token = $alice->createToken('chat-test')->plainTextToken;

        // Even naming Bob's order number explicitly must not reveal it.
        $res   = $this->chat("where is my order {$bobOrder}?", $token)->assertOk()->assertJsonPath('intent', 'track_order');
        $steps = json_encode($res->json('steps'), JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString($aliceOrder, $steps);
        $this->assertStringNotContainsString($bobOrder, $steps);
        $this->assertStringContainsString('Out for Delivery', $steps);
    }

    public function test_order_answers_are_not_cached_across_users(): void
    {
        $alice = $this->makeUser();
        $aliceOrder = $this->makeOrder($alice);

        $this->chat('track my order', $alice->createToken('t')->plainTextToken, 'shared_session_1');

        // Same message, same session id, but a guest now: must not see Alice's order.
        $res = $this->chat('track my order', null, 'shared_session_1');
        $this->assertStringNotContainsString($aliceOrder, $res->getContent());
        $this->assertContains('/auth/login?redirect=/orders', array_column($res->json('actions'), 'url'));
    }

    public function test_memory_is_reset_when_the_user_changes(): void
    {
        $memory = app(ChatMemory::class);
        $memory->remember('mem_session', 7, 'hi', 'hello', 'en', ['keywords' => ['robe']], [['id' => 1, 'price' => 10]]);

        $this->assertNotEmpty($memory->get('mem_session', 7)['turns']);
        $this->assertSame([], $memory->get('mem_session', null)['turns']);
        $this->assertNull($memory->get('mem_session', 8)['filters']);
    }

    public function test_search_still_replies_when_groq_is_down(): void
    {
        $res = $this->chat('robe entre 20 et 50 dt', null, null, 'fr')->assertOk();

        $this->assertNotEmpty($res->json('reply'));
        $this->assertSame('fr', $res->json('language'));
    }

    public function test_reply_uses_the_storefront_language(): void
    {
        // The latest message wins: a French message is answered in French whatever the storefront language is.
        $this->assertSame('fr', $this->chat('bonjour', null, null, 'ar')->assertOk()->json('language'));
        $this->assertSame('fr', $this->chat('bonjour', null, null, 'en')->assertOk()->json('language'));
        // No language signal at all ('iphone 13') → the storefront language decides.
        $this->assertSame('ar', $this->chat('iphone 13', null, null, 'ar')->assertOk()->json('language'));
        $this->assertSame('en', $this->chat('iphone 13', null, null, 'en')->assertOk()->json('language'));
    }

    /**
     * @dataProvider urls
     */
    public function test_action_url_allowlist(string $url, bool $allowed): void
    {
        $this->assertSame($allowed, ActionFactory::isAllowedUrl($url), $url);
    }

    public function urls(): array
    {
        return [
            ['/become-a-vendor', true],
            ['/orders', true],
            ['/category/fashion-clothing', true],
            ['/products/robe-rouge-ete', true],
            ['/auth/login?redirect=/orders', true],
            ['#cart', true],
            ['/contact', true],
            ['/privacy', true],
            ['/terms', true],
            ['https://wa.me/21657252576', false],   // outside links never become buttons (number is in the text)
            ['https://evil.example/phish', false],
            ['//evil.example', false],
            ['javascript:alert(1)', false],
            ['/auth/login?redirect=https://evil.example', false],
            ['/auth/login?redirect=//evil.example', false],
            ['/admin', false],
            ['/category/../admin', false],
            ['/cart', false],
            ['/orders?x=<script>', false],
        ];
    }

    /** choosetounsi.tn has no mailbox (no MX): the bot sends people to the contact page and WhatsApp instead. */
    public function test_knowledge_base_has_no_domain_email_and_points_to_contact(): void
    {
        $this->assertDoesNotMatchRegularExpression('/[\w.+-]+@choosetounsi\.(tn|com)/i', json_encode(config('chatbot_kb'), JSON_UNESCAPED_UNICODE));

        $kb = app(\App\Services\Chat\KnowledgeBase::class);
        foreach (['fr', 'en', 'ar'] as $lang) {
            $answer = $kb->answer('account_help', 'wallet', $lang);
            $text   = json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->assertStringContainsString('https://choosetounsi.tn/contact', $text, $lang);
            $this->assertStringContainsString('+216 57 252 576', $text, $lang);
            $this->assertContains('/contact', array_column(array_filter($answer['actions'], fn ($a) => $a && $a['type'] === 'link'), 'url'), $lang);
        }
    }

    /**
     * The returns answer follows the exchange-first policy: 48 h from delivery, the same item can't be
     * returned twice, exchange first, 2-3 photos, cash refund by the courier, the changed-mind return fee
     * and the excluded categories. Numbers come from PlatformFacts, never from the text.
     */
    public function test_returns_answer_matches_the_exchange_first_policy_in_the_three_languages(): void
    {
        $kb = app(\App\Services\Chat\KnowledgeBase::class);
        $expected = [
            'en' => ['48 hours', 'twice', 'always offered first', '2 to 3 photos', 'in cash', 'return fee', 'underwear'],
            'fr' => ['48 heures', 'deux fois', 'toujours proposé en premier', '2 à 3 photos', 'espèces', 'frais de retour', 'sous-vêtements'],
            'ar' => ['48 ساعة', 'مرتين', 'التبديل يتقترح دايمًا', 'من 2 لين 3', 'كاش', 'مصاريف الإرجاع', 'الملابس الداخلية'],
        ];
        $stale = ['one complaint per order', 'une réclamation par commande', 'شكوى وحدة لكل طلبية', 'You can add a photo', 'Payé en ligne'];

        foreach ($expected as $lang => $phrases) {
            $text = json_encode($kb->answer('returns_complaints', 'file', $lang), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $text = str_replace('\\/', '/', stripslashes($text));
            foreach ($phrases as $phrase) {
                $this->assertStringContainsString($phrase, $text, "{$lang}: {$phrase}");
            }
            foreach ($stale as $old) {
                $this->assertStringNotContainsString($old, $text, "{$lang}: stale text {$old}");
            }
            $this->assertStringNotContainsString('{complaint_hours}', $text, "{$lang}: placeholder filled");
            $this->assertStringNotContainsString('{exchange_', $text, "{$lang}: placeholder filled");
        }
    }

    /** The chatbot's exchange rules follow the admin settings, in every language and in arabizi. */
    public function test_exchange_rules_in_the_chatbot_follow_the_admin_settings(): void
    {
        $settings = app(\App\Services\Exchanges\ExchangeSettings::class);
        $say = function (string $lang) {
            return json_encode((new \App\Services\Chat\KnowledgeBase(app(\App\Services\PlatformFacts::class), app(\App\Services\Chat\ActionFactory::class)))
                ->answer('returns_complaints', 'file', $lang), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        };
        $settings->update(['enabled' => true, 'client_fee' => 17, 'window_hours' => 72, 'waive_fee_seller_fault' => true], null);
        foreach (['en' => 'same shop', 'fr' => 'même boutique', 'ar' => 'نفس المتجر', 'tn_arabizi' => 'nafs el boutique'] as $lang => $shop) {
            $text = $say($lang);
            foreach ([$shop, '72', '17'] as $expected) {
                $this->assertStringContainsString($expected, $text, "{$lang}: {$expected}");
            }
            $this->assertSame(0, preg_match('/\{[a-z_]+\}/', $text), "{$lang}: every placeholder filled");
        }
        $this->assertStringContainsString('no exchange fee when the item is wrong', $say('en'));

        $settings->update(['waive_fee_seller_fault' => false], null);
        $this->assertStringContainsString('also applies when the item is wrong', $say('en'));

        $settings->update(['enabled' => false], null);
        $off = $say('en');
        $this->assertStringContainsString('Exchanges are not available', $off);
        $this->assertStringNotContainsString('17 DT', $off);
    }
    /**
     * Arabic / darija wallet questions (المحفظة, محفظة, رصيد, نشحن…) get the wallet answer
     * from the rules alone (Groq is stubbed to fail here), with the contact page + WhatsApp.
     *
     * @dataProvider arabicWalletQuestions
     */
    public function test_arabic_wallet_questions_get_the_wallet_answer(string $message): void
    {
        $res = $this->chat($message, null, null, 'ar')->assertOk()->assertJsonPath('intent', 'account_help')->assertJsonPath('language', 'ar');
        $body = json_encode($res->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('محفظة', $res->json('reply'), $message);
        $this->assertStringContainsString('https://choosetounsi.tn/contact', $body, $message);
        $this->assertStringContainsString('+216 57 252 576', $body, $message);
        $this->assertContains('/contact', array_column($res->json('actions'), 'url'), $message);
    }

    public function arabicWalletQuestions(): array
    {
        return [
            'المحفظة + نزيد فلوس' => ['كيفاش نزيد فلوس في المحفظة؟'],
            'نشحن المحفظة'       => ['كيفاش نشحن المحفظة'],
            'نشحن محفظة'         => ['نحب نشحن محفظة'],
            'رصيد'               => ['قداش رصيدي؟'],
            'شحن الرصيد'         => ['كيفاش نشحن الرصيد متاعي'],
            'MSA'                => ['كيف أضيف رصيدًا إلى محفظتي؟'],
        ];
    }

    public function test_public_platform_endpoints_match_the_code(): void
    {
        config(['services.d17.account_number' => '']);
        $this->getJson('/api/checkout/payment-info')->assertOk()->assertJsonPath('data.d17_account_number', null);

        $plans = collect($this->getJson('/api/seller-plans')->assertOk()->json('data'))->keyBy('key');
        foreach (['free', 'red', 'black'] as $plan) {
            $range = app(CommissionService::class)->rateRangeForPlan($plan);
            $this->assertEquals(SellerSubscription::PLAN_PRICES[$plan], $plans[$plan]['price']);
            $this->assertEquals($range['min'], $plans[$plan]['commission_min']);
            $this->assertEquals($range['max'], $plans[$plan]['commission_max']);
        }
    }
}
