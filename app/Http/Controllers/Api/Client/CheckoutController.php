<?php

namespace App\Http\Controllers\Api\Client;

use App\Exceptions\CouponExhausted;
use App\Exceptions\FlashCustomerLimit;
use App\Exceptions\FlashSaleSoldOut;
use App\Exceptions\InsufficientStock;
use App\Services\Ads\AttributionService;
use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\Order;
use App\Models\OrderItem;
use App\Services\Orders\OrderItemSnapshot;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SellerOrder;
use App\Models\User;
use App\Services\CouponService;
use App\Services\FinancialSnapshotService;
use App\Services\Orders\BuyerOrderNotifier;
use App\Services\Orders\CheckoutGuard;
use App\Services\Orders\OrderPricing;
use App\Services\Orders\PricingException;
use App\Services\Orders\SellerOrderNotifier;
use App\Services\Orders\OrderStock;
use App\Services\Payments\CheckoutPaymentMethods;
use App\Services\WalletService;
use App\Services\StockAlertService;
use App\Services\PromotionService;
use App\Services\Recommendation\InteractionTracker;
use App\Support\GuestCheckout;
use App\Support\Millimes;
use App\Support\TunisianPhone;
use App\Support\ProfileFromCheckout;
use App\Support\ShippingAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Checkout. Every amount comes from App\Services\Orders\OrderPricing: the
 * storefront shows its quote (POST /checkout/quote) and the order is priced
 * again here when placed — prices, fees and totals sent by the client are
 * never trusted (expected_total only detects a change, see priceChanged()).
 *
 * One seller = one parcel (seller_order) with its own delivery fee and COD
 * amount; regular products and packs of the same seller share that parcel.
 */
class CheckoutController extends Controller
{
    private const CART_RELATIONS = [
        'product',
        'variant.attributeOptions.attribute',
        'pack.items.product',
        'pack.items.product.variants.attributeOptions.attribute',
    ];

    public function __construct(
        private WalletService            $walletService,
        private StockAlertService        $stockAlertService,
        private PromotionService         $promoService,
        private FinancialSnapshotService $financialSnapshot,
        private InteractionTracker       $tracker,
        private CouponService            $couponService,
        private SellerOrderNotifier      $sellerNotifier,
        private OrderStock               $orderStock,
        private BuyerOrderNotifier       $buyerNotifier,
        private OrderPricing             $pricing,
        private CheckoutPaymentMethods   $paymentMethods,
        private CheckoutGuard            $guard,
    ) {}

    /**
     * POST /api/checkout/quote
     *
     * What the order will cost, per parcel: the cart (item_ids / coupon_codes)
     * or one product (product_id, variant_id, quantity, coupon_code — buy now).
     */
    public function quote(Request $request)
    {
        $request->validate([
            'item_ids'       => 'nullable|array',
            'item_ids.*'     => 'integer',
            'coupon_codes'   => 'nullable|array',
            'coupon_codes.*' => 'string',
            'product_id'     => 'nullable|integer|exists:products,id',
            'variant_id'     => 'nullable|integer|exists:product_variants,id',
            'quantity'       => 'nullable|integer|min:1|max:100',
            'coupon_code'    => 'nullable|string',
            'phone'          => 'nullable|string|max:30', // guest: delivery phone (coupon per-customer limit)
        ] + self::PIECE_RULES);
        $user = $request->user();

        try {
            $quote = $request->filled('product_id')
                ? $this->buyNowQuote($request, $user, 'cod')
                : $this->pricing->forCart($this->cartRows($request, $user), $request->input('coupon_codes', []), $user?->id, 'cod', $this->guestPhone($request, $user));
        } catch (PricingException $e) {
            return $e->toResponse();
        }

        return response()->json([
            'success' => true,
            'data'    => $this->pricing->present($quote) + ['payment_methods' => $this->paymentMethods->all()]
                + ['offers' => app(\App\Services\Offers\OfferBlocks::class)->forQuote($quote)],
        ]);
    }

    /**
     * POST /api/checkout
     *
     * Handles two types of cart rows:
     *   A) Regular product rows  (product_id set, pack_id null)
     *   B) Pack bundle rows      (pack_id set, product_id null)
     */
    public function store(Request $request)
    {
        ShippingAddress::prepare($request);
        $request->validate(ShippingAddress::rules() + [
            'payment_method' => 'nullable|string|in:' . implode(',', CheckoutPaymentMethods::ALL),
            'item_ids'       => 'nullable|array',
            'item_ids.*'     => 'integer',
            'coupon_codes'   => 'nullable|array',
            'coupon_codes.*' => 'string',
            'expected_total' => 'nullable|numeric|min:0',
        ] + self::GUEST_RULES + CheckoutGuard::rules());

        $user          = $request->user();
        $paymentMethod = $request->payment_method ?? 'cod';
        // Same confirmation sent again (double click, network retry): the order it already created
        $idempotencyKey = $this->guard->key($request);
        if ($replay = $this->guard->replay($idempotencyKey, $user, $request)) {
            return $replay;
        }
        if ($blocked = $this->paymentMethodBlocked($paymentMethod)) {
            return $blocked;
        }
        if (!$user && ($refused = $this->guestRefused($request, $paymentMethod))) {
            return $refused;
        }

        $cartItems = $this->cartRows($request, $user);
        if ($cartItems->isEmpty()) {
            return response()->json(['success' => false, 'message' => __('messages.checkout.cart_empty')], 422);
        }

        try {
            $quote = $this->pricing->forCart($cartItems, $request->input('coupon_codes', []), $user?->id, $paymentMethod, $this->guestPhone($request, $user));
        } catch (PricingException $e) {
            return $e->toResponse();
        }

        // A pack price changed since it was added: the cart now shows the new price
        if ($quote['pack_price_changed']) {
            $this->refreshPackSnapshots($cartItems);
        }
        if ($changed = $this->priceChanged($request, $quote)) {
            return $changed;
        }
        if ($short = $this->walletShort($paymentMethod, $user, $quote['total_m'])) {
            return $short;
        }

        $checkingOutIds = $cartItems->pluck('id')->all();

        // Same lines placed seconds ago, or another order of this buyer in progress: nothing created
        [$refused, $lock] = $this->guard->begin($request, $user, $quote, $paymentMethod, $idempotencyKey);
        if ($refused) {
            return $refused;
        }
        try {
            DB::beginTransaction();
            try {
                [$order, $soldLines] = $this->placeOrder($request, $user, $quote, $paymentMethod);

                Cart::whereIn('id', $checkingOutIds)->delete(); // ids come from cartRows(): this buyer's rows only

                // COD / wallet: sellers hear about it now (sent after the commit).
                // Card / D17 wait for the payment: see SellerOrderNotifier.
                $this->sellerNotifier->orderPlaced($order);
                $this->buyerNotifier->orderPlaced($order);
                DB::commit();
            } catch (FlashSaleSoldOut $e) {
                DB::rollBack();
                return $this->flashSoldOut($e);
            } catch (FlashCustomerLimit $e) {
                DB::rollBack();
                return $this->flashCustomerLimit($e);
            } catch (CouponExhausted $e) {
                DB::rollBack();
                return $this->couponExhausted($e);
            } catch (InsufficientStock $e) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => __('messages.checkout.stock_only', ['label' => $e->label, 'stock' => $e->available])], 422);
            } catch (\Throwable $e) {
                DB::rollBack();
                // The same key won a race a moment ago: answer with that order
                if ($this->guard->isDuplicateKey($e) && ($replay = $this->guard->replay($idempotencyKey, $user, $request))) {
                    return $replay;
                }
                Log::error('[Checkout] store failed: ' . $e->getMessage(), ['file' => $e->getFile(), 'line' => $e->getLine()]);
                return response()->json(['success' => false, 'message' => __('messages.checkout.order_failed')], 500);
            }

            $this->afterOrder($request, $order, $soldLines);

            $response = $this->orderResponse($order, $quote, $paymentMethod);
            $this->guard->placed($idempotencyKey, $response, $request, $user, $quote, $paymentMethod);
            return response()->json($response, 201);
        } finally {
            $this->guard->release($lock);
        }
    }

    /**
     * POST /api/checkout/buy-now
     * Single product direct purchase — bypasses cart.
     */
    public function buyNow(Request $request)
    {
        ShippingAddress::prepare($request);
        $request->validate(ShippingAddress::rules() + [
            'product_id'     => 'required|integer|exists:products,id',
            'variant_id'     => 'nullable|integer|exists:product_variants,id',
            'quantity'       => 'required_without:pieces|integer|min:1|max:100',
            'payment_method' => 'nullable|string|in:' . implode(',', CheckoutPaymentMethods::ALL),
            'coupon_code'    => 'nullable|string',
            'expected_total' => 'nullable|numeric|min:0',
        ] + self::PIECE_RULES + self::GUEST_RULES + CheckoutGuard::rules());

        $user          = $request->user();
        $paymentMethod = $request->payment_method ?? 'cod';
        // Same confirmation sent again (double click, network retry): the order it already created
        $idempotencyKey = $this->guard->key($request);
        if ($replay = $this->guard->replay($idempotencyKey, $user, $request)) {
            return $replay;
        }
        if ($blocked = $this->paymentMethodBlocked($paymentMethod)) {
            return $blocked;
        }
        if (!$user && ($refused = $this->guestRefused($request, $paymentMethod))) {
            return $refused;
        }

        try {
            $quote = $this->buyNowQuote($request, $user, $paymentMethod);
        } catch (PricingException $e) {
            return $e->toResponse();
        }

        if ($changed = $this->priceChanged($request, $quote)) {
            return $changed;
        }
        if ($short = $this->walletShort($paymentMethod, $user, $quote['total_m'])) {
            return $short;
        }

        // Same product ordered seconds ago, or another order of this buyer in progress: nothing created
        [$refused, $lock] = $this->guard->begin($request, $user, $quote, $paymentMethod, $idempotencyKey);
        if ($refused) {
            return $refused;
        }
        try {
            DB::beginTransaction();
            try {
                [$order, $soldLines] = $this->placeOrder($request, $user, $quote, $paymentMethod);
                $this->sellerNotifier->orderPlaced($order);
                $this->buyerNotifier->orderPlaced($order);
                DB::commit();
            } catch (FlashSaleSoldOut $e) {
                DB::rollBack();
                return $this->flashSoldOut($e);
            } catch (FlashCustomerLimit $e) {
                DB::rollBack();
                return $this->flashCustomerLimit($e);
            } catch (CouponExhausted $e) {
                DB::rollBack();
                return $this->couponExhausted($e);
            } catch (InsufficientStock $e) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => __('messages.checkout.stock_only', ['label' => $e->label, 'stock' => $e->available])], 422);
            } catch (\Throwable $e) {
                DB::rollBack();
                // The same key won a race a moment ago: answer with that order
                if ($this->guard->isDuplicateKey($e) && ($replay = $this->guard->replay($idempotencyKey, $user, $request))) {
                    return $replay;
                }
                Log::error('[Checkout] buyNow failed: ' . $e->getMessage(), ['file' => $e->getFile(), 'line' => $e->getLine()]);
                return response()->json(['success' => false, 'message' => __('messages.checkout.order_failed')], 500);
            }

            $this->afterOrder($request, $order, $soldLines);

            $response = $this->orderResponse($order, $quote, $paymentMethod);
            $this->guard->placed($idempotencyKey, $response, $request, $user, $quote, $paymentMethod);
            return response()->json($response, 201);
        } finally {
            $this->guard->release($lock);
        }
    }

    // ── Order writer ──────────────────────────────────────────────────────────

    /**
     * Write the order exactly as quoted: one seller_order per parcel, its
     * lines (pack money on the pack's first line per seller, the other pack
     * lines track stock only), stock + flash reservations, then the frozen
     * parcel snapshot. Runs inside the caller's transaction.
     *
     * @return array{0: Order, 1: array} the order and the sold lines for stock alerts
     */
    private function placeOrder(Request $request, ?User $user, array $quote, string $paymentMethod): array
    {
        $dec    = fn (int $m) => Millimes::toDecimal($m);
        $paid   = $paymentMethod === 'wallet' ? 'paid' : 'unpaid';
        $coupons = collect($quote['parcels'])->pluck('coupon')->filter();
        $guestPhone = $this->guestPhone($request, $user);

        $order = Order::create([
            'user_id'             => $user?->id,
            // Guest checkout: who to call (+ the device token below, stored hashed)
            ...($user ? [] : [
                'is_guest'       => true,
                'guest_name'     => trim((string) $request->recipient_name),
                'guest_phone'    => $guestPhone,
                'guest_email'    => $request->filled('email') ? strtolower(trim((string) $request->email)) : null,
            ]),
            'order_number'        => 'ORD-' . strtoupper(Str::random(8)),
            // One order per checkout confirmation (unique: a repeated key cannot create a second one).
            // Only when sent: requests from an older storefront write nothing new.
            ...($request->filled('idempotency_key') ? ['idempotency_key' => $request->input('idempotency_key')] : []),
            'status'              => 'pending',
            'payment_status'      => $paid,
            'payment_method'      => $paymentMethod,
            'subtotal'            => $dec($quote['items_subtotal_m']),
            'discount_amount'     => $dec($quote['discount_m']),
            'coupon_codes'        => $coupons->map(fn ($c) => $c->code)->values()->all() ?: null,
            'shipping_fee'        => $dec($quote['delivery_fee_m']),   // Σ parcel fees
            'shipping_cost'       => $dec($quote['agency_cost_m']),    // Σ agency costs
            'shipping_paid_by'    => $quote['shipping_paid_by'],       // customer | seller | mixed
            'shipping_per_parcel' => true,
            // 'included' as soon as one parcel has delivery inside its prices (each parcel keeps
            // its own mode): Σ display − coupon − multi-item discount + separate fees = total
            'pricing_model'       => $quote['has_included']
                ? \App\Services\Pricing\PricingService::MODEL_INCLUDED
                : \App\Services\Pricing\PricingService::MODEL_SEPARATE,
            'included_fees_total' => $dec($quote['included_fees_total_m']),
            'multi_item_discount' => $dec($quote['multi_item_discount_m']),
            'total_amount'        => $dec($quote['total_m']),
            // Address snapshot: later address-book edits never touch this order.
            ...ShippingAddress::columns($request),
        ]);

        // Guest: the token that opens this order on this phone (/order/track/{token}).
        // Only its hash is stored; the plain value lives on $order for the response and e-mail.
        if (!$user) {
            app(\App\Services\Orders\GuestOrderAccess::class)->issue($order, 'checkout');
        }

        $soldLines = [];
        foreach ($quote['parcels'] as $parcel) {
            $coupon = $parcel['coupon'];
            $sellerOrder = SellerOrder::create([
                'order_id'        => $order->id,
                'seller_id'       => $parcel['seller_id'],
                'status'          => 'pending',
                'payment_status'  => $paid,
                'subtotal'        => $dec($parcel['items_subtotal_m']),
                'coupon_id'       => $coupon?->id,
                'coupon_code'     => $coupon?->code,
                'coupon_type'     => $coupon?->discount_type,
                'coupon_value'    => $coupon?->discount_value,
                'discount_amount' => $dec($parcel['coupon_discount_m']),
            ]);

            foreach ($parcel['lines'] as $line) {
                $line['kind'] === 'pack'
                    ? $this->writePackLine($order, $sellerOrder, $line, $soldLines)
                    : $this->writeProductLine($order, $sellerOrder, $line, $soldLines, $user?->id, $guestPhone);
            }

            $this->financialSnapshot->snapshotParcel($sellerOrder->id, $parcel);

            if ($coupon) {
                $this->couponService->redeem($coupon, $sellerOrder, $order, $user?->id, Millimes::toFloat($parcel['coupon_discount_m']), $guestPhone);
            }
        }

        if ($paymentMethod === 'wallet' && $user) {
            $this->walletService->deductForOrder($user, $order);
        }

        return [$order, $soldLines];
    }

    private function writeProductLine(Order $order, SellerOrder $sellerOrder, array $line, array &$soldLines, ?int $userId = null, ?string $guestPhone = null): void
    {
        $product   = $line['product'];
        $variant   = $line['variant'];
        $qty       = $line['quantity'];
        $c         = $line['commission'];
        $promotion = $line['pricing']['promotion'];
        // Flash sale: per-customer limit, then quota, both under lock in this transaction
        $held      = $this->promoService->reserveForLine($line['pricing'], $qty, $userId, $guestPhone, $product->name)
            ?? throw new FlashSaleSoldOut($product->name);

        // One discount per line (AUDIT M-4): the promotion, else the coupon share, else none
        $coupon = $line['coupon'] ?? null;
        [$type, $sourceId, $appliedM] = match (true) {
            $promotion !== null   => [$line['pricing']['promo_type'] === 'flash_sale' ? 'flash_sale' : 'promotion', $promotion['id'], $line['promo_discount_m']],
            $coupon !== null      => ['coupon', $coupon->id, $c['discount_amount_m']],
            default               => ['none', null, 0],
        };

        // Quantity offer: the line's total is what is paid for these units, frozen with the
        // offer's rules so editing or deleting the offer never changes this order
        $offer   = $line['offer'] ?? null;
        $totalM  = $offer ? $line['total_m'] : $c['total_price_m'];
        $paidUnitM = $offer ? Millimes::divRound($totalM, max(1, $qty)) : $line['unit_m'];
        $offerColumns = [];
        if ($offer) {
            [$type, $sourceId, $appliedM] = ['qty_offer', $offer['offer_id'], $line['offer_discount_m']];
            $offerColumns = [
                'quantity_offer_id'     => $offer['offer_id'],
                'offer_discount_amount' => Millimes::toDecimal($line['offer_discount_m']),
                'offer_snapshot'        => $offer + [
                    'label'        => \App\Services\Offers\QuantityOfferService::label($offer['preset'], $offer['rules']),
                    'quantity'     => $qty,
                    'covered'      => $line['offer_covered'],
                    'line_total_m' => $totalM,
                    'discount_m'   => $line['offer_discount_m'],
                    'coupon_m'     => $line['discount_m'],
                ],
            ];
        }

        OrderItem::create([
            'order_id'              => $order->id,
            'seller_order_id'       => $sellerOrder->id,
            'product_id'            => $product->id,
            'variant_id'            => $variant?->id,
            'promotion_id'          => $promotion['id'] ?? null,
            'promotion_source'      => $line['promotion_source'],
            'flash_reserved'        => $held,
            'variant_label'         => $this->variantLabel($variant),
            ...OrderItemSnapshot::capture($product, $variant), // image + attributes as bought
            'product_name'          => $product->getAttributes()['name'], // order snapshot keeps the seller's original text
            'quantity'              => $qty,
            'unit_price'            => Millimes::toDecimal($paidUnitM),                  // FINAL unit price (offers: rounded, total is exact)
            'original_unit_price'   => Millimes::toDecimal($line['original_unit_m']),   // before the promotion
            'promo_discount_amount' => Millimes::toDecimal($line['promo_discount_m']),  // (original − final) × qty
            'price'                 => Millimes::toDecimal($paidUnitM),
            'total'                 => Millimes::toDecimal($totalM),
            'discount_amount'       => Millimes::toDecimal($line['discount_m']),
            'net_total'             => Millimes::toDecimal($c['net_total_m']),
            'discount_type'         => $type,
            'discount_source_id'    => $sourceId,
            'applied_discount_amount' => Millimes::toDecimal($appliedM),
            'promo_discount_type'   => $promotion['discount_type'] ?? null,
            'promo_discount_value'  => $promotion['discount_value'] ?? null,
            'funded_by'             => $line['funded_by'],
            'platform_funded_amount'=> Millimes::toDecimal($c['platform_funded_m']),
            'commission_percentage' => $c['commission_percentage'],
            'commission_tier_price' => Millimes::toDecimal($line['tier_m']),
            'commission_source'     => $c['commission_source'],
            'commission_override_id' => $c['commission_override_id'],
            'commission_normal_rate' => $c['commission_override_id'] !== null ? $c['normal_rate'] : null,
            'commission_amount'     => Millimes::toDecimal($c['commission_amount_m']),
            'seller_amount'         => Millimes::toDecimal($c['seller_amount_m']),
            'plan_used'             => $c['plan_used'],
            // What the client saw: the columns above stay the seller's (base) amounts
            'parcel_size'                 => $line['size'],
            'included_fee'                => Millimes::toDecimal($line['included_fee_m']),
            'included_fee_total'          => Millimes::toDecimal($line['included_fee_total_m']),
            'display_unit_price'          => Millimes::toDecimal($paidUnitM + $line['included_fee_m']),
            'display_original_unit_price' => Millimes::toDecimal($line['original_unit_m'] + $line['included_fee_m']),
        ] + $offerColumns + OrderStock::lineColumns($product));

        if ($this->orderStock->reserveFor($product, $variant?->id, $qty, $this->stockLabel($product, $variant))) {
            $soldLines[] = ['product_id' => (int) $product->id, 'variant_id' => $variant ? (int) $variant->id : null];
        }
    }

    /**
     * One item of a pack (AUDIT C-1): the line carries its own share of the pack
     * price (allocated by original price, see OrderPricing::packLines), with its
     * own commission and seller amount, so a partial return refunds exactly it.
     */
    private function writePackLine(Order $order, SellerOrder $sellerOrder, array $line, array &$soldLines): void
    {
        $c        = $line['commission'];
        $product  = $line['product'];
        $variant  = $line['variant'];
        $qty      = $line['quantity'];
        $totalM   = $c['total_price_m'];
        $unitM    = Millimes::divRound($totalM, max(1, $qty)); // display; money is on total / net_total
        $savingM  = max(0, $line['original_value_m'] - $totalM);

        OrderItem::create([
            'order_id'              => $order->id,
            'seller_order_id'       => $sellerOrder->id,
            'product_id'            => $product->id,
            'variant_id'            => $variant?->id,
            'variant_label'         => $this->variantLabel($variant),
            ...OrderItemSnapshot::capture($product, $variant), // image + attributes as bought
            'product_name'          => $product->getAttributes()['name'] . ' (Bundle: ' . $line['pack']->name . ')',
            'quantity'              => $qty,
            'unit_price'            => Millimes::toDecimal($unitM),
            'original_unit_price'   => Millimes::toDecimal($line['tier_m']),
            'price'                 => Millimes::toDecimal($unitM),
            'total'                 => Millimes::toDecimal($totalM),
            'discount_amount'       => Millimes::toDecimal($c['discount_amount_m']),
            'net_total'             => Millimes::toDecimal($c['net_total_m']),
            'discount_type'         => 'pack',
            'discount_source_id'    => $line['pack']->id,
            'applied_discount_amount' => Millimes::toDecimal($savingM),
            'pack_id'               => $line['pack']->id,
            'pack_group'            => $line['pack_group'],
            'pack_allocation'       => Millimes::toDecimal($totalM),
            'pack_original_value'   => Millimes::toDecimal($line['original_value_m']),
            // A pack is ONE unit: its fee is spread over its lines like its price
            'parcel_size'           => $line['size'],
            'included_fee_total'    => Millimes::toDecimal($line['included_fee_total_m']),
            'pack_units'            => $line['pack_quantity'],
            'display_unit_price'    => Millimes::toDecimal(Millimes::divRound($totalM + $line['included_fee_total_m'], max(1, $qty))),
            'commission_percentage' => $c['commission_percentage'],
            'commission_tier_price' => Millimes::toDecimal($line['tier_m']),
            'commission_source'     => $c['commission_source'],
            'commission_override_id' => $c['commission_override_id'],
            'commission_normal_rate' => $c['commission_override_id'] !== null ? $c['normal_rate'] : null,
            'commission_amount'     => Millimes::toDecimal($c['commission_amount_m']),
            'seller_amount'         => Millimes::toDecimal($c['seller_amount_m']),
            'plan_used'             => $c['plan_used'],
        ] + OrderStock::lineColumns($product));

        if ($this->orderStock->reserveFor($product, $variant?->id, $qty, $this->stockLabel($product, $variant))) {
            $soldLines[] = ['product_id' => (int) $product->id, 'variant_id' => $variant ? (int) $variant->id : null];
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** The buyer's cart rows: the account's, or (guest) the X-Cart-Token's. */
    private function cartRows(Request $request, ?User $user): Collection
    {
        if (!$user && !GuestCheckout::cartToken($request)) {
            return collect();
        }
        $query = Cart::with(self::CART_RELATIONS)->orderBy('id');
        $user
            ? $query->where('user_id', $user->id)
            : $query->whereNull('user_id')->where('guest_token', GuestCheckout::cartToken($request));
        if (!empty($ids = $request->input('item_ids'))) {
            $query->whereIn('id', $ids);
        }
        return $query->get();
    }

    /** Buy now of one product in several colors / sizes (quantity offers). */
    private const PIECE_RULES = [
        'pieces'              => 'nullable|array|max:100',
        'pieces.*.variant_id' => 'nullable|integer',
        'pieces.*.quantity'   => 'required|integer|min:1|max:100',
    ];

    private function buyNowQuote(Request $request, ?User $user, string $paymentMethod): array
    {
        $product = Product::find($request->product_id);
        $asked   = $request->input('pieces') ?: [['variant_id' => $request->input('variant_id'), 'quantity' => (int) ($request->quantity ?? 1)]];

        // One line per variant
        $quantities = [];
        foreach ($asked as $piece) {
            $key = (int) ($piece['variant_id'] ?? 0);
            $quantities[$key] = ($quantities[$key] ?? 0) + (int) $piece['quantity'];
        }
        $pieces = [];
        foreach ($quantities as $variantId => $quantity) {
            $variant = null;
            if ($variantId) {
                $variant = ProductVariant::with('attributeOptions.attribute')
                    ->where('id', $variantId)->where('product_id', $request->product_id)->first();
                if (!$variant || !$variant->is_active) {
                    throw new PricingException(__('messages.checkout.variant_unavailable'));
                }
            }
            $pieces[] = ['variant' => $variant, 'quantity' => $quantity];
        }
        return $this->pricing->forBuyNowPieces($product, $pieces, $request->input('coupon_code'), $user?->id, $paymentMethod, $this->guestPhone($request, $user));
    }

    // ── Guest checkout ────────────────────────────────────────────────────────

    /** Extra field a guest may send (the delivery address rules are the same as signed in). */
    private const GUEST_RULES = [
        'email' => 'nullable|email:filter|max:191', // guest: only for the order confirmation
    ];

    /** Normalized delivery phone of a guest (null when signed in or invalid). */
    private function guestPhone(Request $request, ?User $user): ?string
    {
        if ($user) {
            return null;
        }
        $phone = TunisianPhone::normalize((string) $request->input('phone', ''));
        return TunisianPhone::isValid($phone) ? $phone : null;
    }

    /**
     * Guest-only rules, before anything is priced: cash on delivery only
     * (wallet and online payments need an account), and at most
     * guest_checkout.max_pending_per_phone unconfirmed orders per phone.
     */
    private function guestRefused(Request $request, string $paymentMethod): ?\Illuminate\Http\JsonResponse
    {
        if ($paymentMethod !== 'cod') {
            return response()->json([
                'success' => false,
                'code'    => 'guest_cod_only',
                'message' => __('messages.guest.cod_only'),
                'errors'  => ['payment_method' => [__('messages.guest.cod_only')]],
            ], 422);
        }

        $max     = max(1, (int) config('guest_checkout.max_pending_per_phone', 3));
        $pending = Order::where('is_guest', true)
            ->where('guest_phone', $this->guestPhone($request, null))
            ->where('status', 'pending')
            ->count();
        if ($pending >= $max) {
            return response()->json([
                'success' => false,
                'code'    => 'guest_too_many_pending',
                'message' => __('messages.guest.too_many_pending', ['max' => $max]),
            ], 429);
        }
        return null;
    }

    /** Disabled methods ("Coming soon" in the storefront) are refused here too. */
    private function paymentMethodBlocked(string $method): ?\Illuminate\Http\JsonResponse
    {
        if ($this->paymentMethods->enabled($method)) {
            return null;
        }
        return response()->json([
            'success' => false,
            'code'    => 'payment_method_unavailable',
            'message' => __('messages.checkout.payment_method_unavailable'),
            'errors'  => ['payment_method' => [__('messages.checkout.payment_method_unavailable')]],
        ], 422);
    }

    private function walletShort(string $method, ?User $user, int $totalM): ?\Illuminate\Http\JsonResponse
    {
        if ($method !== 'wallet' || !$user || Millimes::of($user->wallet_balance) >= $totalM) {
            return null;
        }
        return response()->json(['success' => false, 'message' => __('messages.checkout.insufficient_wallet'), 'data' => ['wallet_balance' => (float) $user->wallet_balance, 'required' => Millimes::toFloat($totalM)]], 422);
    }

    /**
     * The storefront sends the total it showed (expected_total). When the server's
     * total differs (a promotion started/ended, a price or a fee changed) the order
     * is not placed: the customer gets the new total and confirms again. Without
     * expected_total, a pack whose price changed since it was added is refused the
     * same way. The server's numbers are always the ones charged.
     */
    private function priceChanged(Request $request, array $quote): ?\Illuminate\Http\JsonResponse
    {
        $differs = $request->filled('expected_total')
            ? Millimes::of($request->input('expected_total')) !== $quote['total_m']
            : $quote['pack_price_changed'];
        if (!$differs) {
            return null;
        }
        return response()->json([
            'success' => false,
            'code'    => 'price_changed',
            'message' => __('messages.checkout.price_changed'),
            'data'    => ['total' => Millimes::toFloat($quote['total_m']), 'quote' => $this->pricing->present($quote)],
        ], 409);
    }

    private function refreshPackSnapshots(Collection $cartItems): void
    {
        foreach ($cartItems->filter(fn ($i) => $i->isPack() && $i->pack) as $row) {
            if (Millimes::of($row->pack_price_snapshot) !== Millimes::of($row->pack->pack_price)) {
                $row->update(['pack_price_snapshot' => $row->pack->pack_price]);
            }
        }
    }

    private function orderResponse(Order $order, array $quote, string $paymentMethod): array
    {
        $shown = $this->pricing->present($quote);
        return [
            'success'         => true,
            'message'         => __('messages.checkout.order_placed'),
            'order_number'    => $order->order_number,
            'order_id'        => $order->id,
            'subtotal'        => $shown['subtotal'],
            'discount_amount' => $shown['discount_amount'],
            'offer_discount'  => $shown['offer_discount'],
            'multi_item_discount' => $shown['multi_item_discount'],
            'free_delivery'   => $shown['free_delivery'],
            'delivery_fee'    => $shown['delivery_fee'],
            'shipping_fee'    => $shown['shipping_fee'],
            'total'           => $shown['total'],
            'parcels'         => $shown['parcels'],
            'seller_count'    => $shown['parcel_count'],
            'needs_payment'   => $paymentMethod === 'card',
        ] + ($order->is_guest ? [
            'is_guest'       => true,
            'tracking_token' => $order->plainAccessToken ?? $order->tracking_token,
            'phone'          => $order->phone,
            'email'          => $order->guest_email,
            // An account already uses this e-mail / phone: suggest logging in (never auto-attach)
            'has_account'    => $this->guestHasAccount($order),
        ] : []);
    }

    private function guestHasAccount(Order $order): bool
    {
        return User::query()
            ->where(function ($q) use ($order) {
                $q->where('phone', $order->guest_phone);
                if ($order->guest_email) {
                    $q->orWhere('email', $order->guest_email);
                }
            })
            ->exists();
    }

    /** After the commit: stock alerts, purchase signals, ad attribution (never throw). */
    private function afterOrder(Request $request, Order $order, array $soldLines): void
    {
        try {
            $this->stockAlertService->recordSales($soldLines);
        } catch (\Throwable $e) {
            Log::error('[Checkout] fireStockAlerts failed: ' . $e->getMessage());
        }

        try {
            $order->loadMissing('items.product:id,category_id');
            foreach ($order->items as $item) {
                $this->tracker->recordFromRequest($request, 'purchase', $item->product_id, ['category_id' => $item->product?->category_id, 'order_id' => $order->id]);
            }
        } catch (\Throwable $e) {
            Log::warning('[Preferences] purchase log failed: ' . $e->getMessage());
        }
        // Credit lines bought after clicking an ad to that campaign (never throws).
        app(AttributionService::class)->recordOrder($order, InteractionTracker::sessionIdFrom($request));

        // A shopper who skipped /complete-profile: the delivery details fill the empty profile fields.
        // (Guests have no profile.)
        if ($request->user()) {
            try {
                ProfileFromCheckout::fill($request->user(), ShippingAddress::columns($request));
            } catch (\Throwable $e) {
                Log::warning('[Checkout] profile fill failed: ' . $e->getMessage());
            }
        }
    }

    private function variantLabel(?ProductVariant $variant): ?string
    {
        // Same text as the line's snapshot (Multicolore → the seller's description)
        return $variant ? \App\Services\Orders\OrderItemSnapshot::labelOf(\App\Services\Orders\OrderItemSnapshot::attributesOf($variant)) : null;
    }

    /** "Name" or "Name" (Variant) — same label as the pre-flight stock messages. */
    private function stockLabel(Product $product, ?ProductVariant $variant): string
    {
        return $variant ? "\"{$product->name}\" ({$variant->label})" : "\"{$product->name}\"";
    }

    private function flashCustomerLimit(FlashCustomerLimit $e): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'success' => false,
            'code'    => 'flash_customer_limit',
            'message' => __('messages.checkout.flash_customer_limit', ['product' => $e->productName, 'limit' => $e->limit, 'bought' => $e->bought]),
        ], 422);
    }

    /** The coupon's last use was taken by another order a moment ago (AUDIT M-3). */
    private function couponExhausted(CouponExhausted $e): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'success' => false,
            'code'    => 'coupon_unavailable',
            'message' => __('messages.checkout.coupon_unavailable', ['code' => $e->couponCode]),
            'data'    => ['coupon_code' => $e->couponCode],
        ], 422);
    }

    private function flashSoldOut(FlashSaleSoldOut $e): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'success' => false,
            'code'    => 'flash_sold_out',
            'message' => __('messages.checkout.flash_sold_out', ['product' => $e->productName]),
        ], 422);
    }
}
