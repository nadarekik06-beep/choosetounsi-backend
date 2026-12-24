<?php

namespace App\Notifications\Offers;

use Illuminate\Notifications\Notification;

/** Seller bell: the normal price changed under an offer with typed prices. */
class OfferPriceCheck extends Notification
{
    public function __construct(private int $productId, private string $productName) {}

    public function via($notifiable): array
    {
        return ['database'];
    }

    public function toDatabase($notifiable): array
    {
        return [
            'type'       => 'offer_price_check',
            'title'      => __('messages.offers.price_check_title', [], $notifiable->locale ?: 'fr'),
            'body'       => $this->productName,
            'icon'       => 'package',
            'link'       => '/seller/packs',
            'product_id' => $this->productId,
        ];
    }
}
