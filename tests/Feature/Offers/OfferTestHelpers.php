<?php

namespace Tests\Feature\Offers;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\QuantityOffer;
use App\Models\User;
use App\Services\Delivery\DeliverySettings;
use App\Services\Offers\QuantityOfferService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Delivery\DeliveryTestHelpers;

/**
 * The owner's figures: price 40.000, client delivery fee 8.000, Intigo cost 8.000,
 * parcel S, free plan (15 % up to 100 DT).
 */
trait OfferTestHelpers
{
    use DeliveryTestHelpers;

    protected function setUpOffers(): void
    {
        config(['intigo.mode' => 'fake']);
        $this->setUpDelivery();
        $this->setFees(8, 8, 6);
        app(DeliverySettings::class)->flush();
    }

    protected function separateSeller(User $seller): User
    {
        $this->as($this->admin)->postJson('/api/admin/sellers/delivery-mode', ['seller_ids' => [$seller->id], 'mode' => 'separate'])->assertOk();
        return $seller;
    }

    protected function offer(Product $product, string $preset = QuantityOffer::PRESET_SECOND, array $data = []): QuantityOffer
    {
        return app(QuantityOfferService::class)->save($product->fresh(), ['preset' => $preset] + $data, 'seller', $product->seller_id);
    }

    protected function variant(Product $product, string $label, $price = null, int $stock = 20): ProductVariant
    {
        return ProductVariant::create([
            'product_id' => $product->id, 'sku' => 'SKU-' . $product->id . '-' . $label,
            'price_override' => $price, 'stock' => $stock, 'is_active' => true,
        ]);
    }

    protected function items(int $orderId): \Illuminate\Support\Collection
    {
        return DB::table('order_items')->where('order_id', $orderId)->orderBy('id')->get();
    }

    /** Figures of one quoted or placed order, from the database. */
    protected function assertOrderMoney(array $res, User $seller, string $items, string $commission, string $payout, string $cod): void
    {
        $so = $this->parcel($res['order_id'] ?? $res['id'], $seller);
        $this->assertSame(self::m($items), self::m($so->subtotal) - self::m($so->discount_amount), "products after discount: {$so->subtotal} - {$so->discount_amount}");
        $this->assertSame(self::m($commission), self::m($so->commission_amount), "commission {$so->commission_amount}");
        $this->assertSame(self::m($payout), self::m($so->seller_net_amount), "payout {$so->seller_net_amount}");
        $this->assertSame(self::m($cod), self::m($so->cod_amount), "Intigo COD {$so->cod_amount}");
        $this->assertSame(self::m($cod), self::m($res['total']), "client total {$res['total']}");
        $lines = $this->items((int) $so->order_id)->where('seller_order_id', $so->id);
        $this->assertSame(self::m($so->subtotal), $lines->sum(fn ($l) => self::m($l->total)), 'lines add up to the parcel');
        $this->assertSame(self::m($so->commission_amount), $lines->sum(fn ($l) => self::m($l->commission_amount)), 'line commissions');
        $this->assertBalanced($so);
    }
}
