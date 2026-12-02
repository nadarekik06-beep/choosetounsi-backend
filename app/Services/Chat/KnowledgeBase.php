<?php

namespace App\Services\Chat;

use App\Services\PlatformFacts;

/**
 * Reads config/chatbot_kb.php and turns a topic + section into a localized
 * answer: intro text, numbered steps and buttons.
 *
 * {placeholders} in the KB are filled from PlatformFacts at runtime, so
 * plan prices, product limits, commission rates and the complaint window
 * always match the code that enforces them.
 */
class KnowledgeBase
{
    public const TOPICS = ['become_vendor', 'place_order', 'track_order', 'returns_complaints', 'account_help'];

    private ?array $values = [];

    public function __construct(
        private PlatformFacts $facts,
        private ActionFactory $actions,
    ) {}

    public function hasSection(string $topic, string $section): bool
    {
        return isset(config("chatbot_kb.{$topic}.sections")[$section]);
    }

    /**
     * @return array{intro: string, steps: array<array{title: string, description: string}>, actions: array, context: string, section: string}
     */
    public function answer(string $topic, ?string $section, string $lang): array
    {
        $kb      = config("chatbot_kb.{$topic}");
        $section = $section && isset($kb['sections'][$section]) ? $section : $kb['default'];
        $data    = $kb['sections'][$section];

        // Arabizi has no knowledge-base text of its own: texts stay in Arabic script, only the buttons are translated
        $textLang = $lang === 'tn_arabizi' ? 'ar' : $lang;

        $intro = $this->text($data['intro'], $textLang);
        $steps = array_map(fn (array $step) => [
            'title'       => $this->text($step['title'], $textLang),
            'description' => $this->text($step['text'], $textLang),
        ], $data['steps']);

        // Arabizi texts (config/chatbot_kb_arabizi.php) replace the Arabic-script ones when the section has them
        $az = $lang === 'tn_arabizi' ? config("chatbot_kb_arabizi.{$topic}.{$section}") : null;
        if ($az && count($az['steps']) === count($data['steps'])) {
            $values = $this->exchangeValues('tn_arabizi') + $this->values('fr');
            $intro  = strtr($az['intro'], $values);
            $steps  = array_map(fn (array $s) => ['title' => strtr($s[0], $values), 'description' => strtr($s[1], $values)], $az['steps']);
        }

        $actions = [];
        foreach ($data['links'] ?? [] as $link) {
            $actions[] = $this->actions->link($this->label($link['label'], $lang), $link['url']);
        }
        foreach ($data['quick_replies'] ?? [] as $key) {
            $actions[] = $this->quickReply($key, $lang);
        }

        $context = $intro . "\n" . implode("\n", array_map(
            fn ($i, $s) => ($i + 1) . '. ' . $s['title'] . ': ' . $s['description'],
            array_keys($steps), $steps
        ));

        return [
            'intro'   => $intro,
            'steps'   => $steps,
            'actions' => $this->actions->finalize($actions),
            'context' => $context,
            'section' => $section,
        ];
    }

    /** A quick-reply button from the shared `quick_replies` map. */
    public function quickReply(string $key, string $lang): ?array
    {
        $qr = config("chatbot_kb.quick_replies.{$key}");
        if (!$qr) {
            return null;
        }
        if ($lang === 'tn_arabizi' && ($chip = config("chatbot_darija.kb_chips.{$key}"))) {
            return $this->actions->quickReply($chip[0], $chip[1]);
        }
        $lang = $lang === 'tn_arabizi' ? 'ar' : $lang;
        return $this->actions->quickReply($this->text($qr['label'], $lang), $this->text($qr['message'], $lang));
    }

    /** The 4 starter buttons (greeting, "what can you do"). */
    public function starterActions(string $lang): array
    {
        return $this->actions->finalize(array_map(
            fn ($key) => $this->quickReply($key, $lang),
            ['find_product', 'order_how', 'vendor_apply', 'track_order']
        ));
    }

    // ── Text + placeholders ──────────────────────────────────────────────

    /** A button label; Arabizi buttons come from config('chatbot_darija.kb_labels'). */
    public function label(array $variants, string $lang): string
    {
        if ($lang === 'tn_arabizi') {
            return config('chatbot_darija.kb_labels.' . ($variants['en'] ?? ''), $this->text($variants, 'ar'));
        }

        return $this->text($variants, $lang);
    }

    private function text(array $variants, string $lang): string
    {
        $raw = $variants[$lang] ?? $variants['en'] ?? '';
        return strtr($raw, $this->values($lang));
    }

    private function values(string $lang): array
    {
        if (isset($this->values[$lang])) {
            return $this->values[$lang];
        }

        $plans = $this->facts->plans();
        $table = $this->facts->commissionTable();

        $values = [
            '{green_max}'       => (string) $plans['free']['max_products'],
            '{red_max}'         => (string) $plans['red']['max_products'],
            '{red_price}'       => $this->money($plans['red']['price'], $lang),
            '{black_price}'     => $this->money($plans['black']['price'], $lang),
            '{red_reduction}'   => $this->num($table['reductions']['red'] ?? 0),
            '{black_reduction}' => $this->num($table['reductions']['black'] ?? 0),
            '{min_rate}'        => $this->num($table['floor']),
            '{complaint_hours}' => (string) $this->facts->complaintWindowHours(),
            '{tier_list}'       => $this->tierList($table['tiers'], $lang),
        ];
        foreach (['free' => 'green', 'red' => 'red', 'black' => 'black'] as $key => $name) {
            // max_products null = unlimited (admin-managed): never print an empty number
            $phrase = $this->productLimit($plans[$key]['max_products'] ?? null, $lang);
            $values["{{$name}_products}"]     = $phrase;
            $values["{{$name}_products_cap}"] = mb_strtoupper(mb_substr($phrase, 0, 1)) . mb_substr($phrase, 1);
            $values["{{$name}_commission}"] = $this->percentRange($plans[$key]['commission_min'], $plans[$key]['commission_max'], $lang);
        }

        return $this->values[$lang] = $values + $this->exchangeValues($lang);
    }

    /**
     * The exchange sentences, from the admin settings: switched off, the fee,
     * the window and whether a wrong or defective item is free of it.
     * Sentences live in config('chatbot_kb.exchange_phrases').
     */
    private function exchangeValues(string $lang): array
    {
        $x = $this->facts->exchange();
        $phrases = config("chatbot_kb.exchange_phrases.{$lang}") ?? config('chatbot_kb.exchange_phrases.en');
        $fill = [
            '{hours}' => (string) $x['window_hours'],
            '{fee}'   => $this->money($x['exchange_fee'], $lang === 'tn_arabizi' ? 'fr' : $lang),
        ];
        $say = fn (string $key) => strtr($phrases[$x['enabled'] ? $key : "off_{$key}"] ?? '', $fill);

        return [
            '{exchange_time}'      => $say('time'),
            '{exchange_delivered}' => $say('delivered'),
            '{exchange_what}'      => $say('what'),
            '{exchange_fees}'      => $say('fees') . ($x['enabled'] ? ' ' . $phrases[$x['waive_fee_seller_fault'] ? 'fault_free' : 'fault_paid'] : ''),
            '{exchange_how}'       => $say('how'),
        ];
    }

    private function productLimit(?int $max, string $lang): string
    {
        if ($max === null) {
            return ['en' => 'unlimited products', 'fr' => 'produits illimités', 'ar' => 'منتجات بلا حدود'][$lang] ?? 'unlimited products';
        }
        return match ($lang) {
            'fr'    => "jusqu'à {$max} produits",
            'ar'    => "حتى {$max} منتج",
            default => "up to {$max} products",
        };
    }

    private function tierList(array $tiers, string $lang): string
    {
        $parts = [];
        $low   = null;
        foreach ($tiers as $tier) {
            $rate = $this->percent($tier['rate'], $lang);
            if ($low === null) {
                $range = ['en' => 'up to ', 'fr' => 'jusqu\'à ', 'ar' => 'حتى '][$lang] . $this->money($tier['max'], $lang);
            } elseif ($tier['max'] === null) {
                $range = ['en' => 'above ', 'fr' => 'au-delà de ', 'ar' => 'أكثر من '][$lang] . $this->money($low, $lang);
            } else {
                $range = $lang === 'ar'
                    ? 'من ' . $this->num($low) . ' إلى ' . $this->money($tier['max'], $lang)
                    : $this->num($low) . '–' . $this->money($tier['max'], $lang);
            }
            $parts[] = "{$range}: {$rate}";
            $low = $tier['max'];
        }
        return ucfirst(implode(' · ', $parts)) . '.';
    }

    private function percentRange(float $min, float $max, string $lang): string
    {
        return $min === $max
            ? $this->percent($min, $lang)
            : $this->num($min) . '–' . $this->percent($max, $lang);
    }

    private function percent(float $value, string $lang): string
    {
        return $this->num($value) . ($lang === 'fr' ? ' %' : '%');
    }

    private function money(?float $value, string $lang): string
    {
        return $this->num((float) $value) . ($lang === 'ar' ? ' د.ت' : ' DT');
    }

    private function num(float $value): string
    {
        return abs($value - round($value)) < 0.0005 ? (string) (int) round($value) : rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
