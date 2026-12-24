<?php

namespace App\Support;

use App\Services\Offers\QuantityOfferService;

/**
 * `offer_badge` on buyer-facing product cards that have a live quantity offer.
 * One query for the whole payload. The storefront shows a promotion or flash
 * badge instead when there is one.
 */
class OfferBadges
{
    public static function apply(mixed $payload): mixed
    {
        $cards = [];
        self::walk($payload, $cards);
        if (!$cards) return $payload;

        $offers = app(QuantityOfferService::class)->liveFor(array_map(fn ($c) => (int) $c->id, $cards));
        foreach ($cards as $card) {
            if ($offer = $offers[(int) $card->id] ?? null) {
                $card->offer_badge = QuantityOfferService::label($offer->preset, QuantityOfferService::rules($offer));
            }
        }
        return $payload;
    }

    /** A product: it has an id, a slug, a price and its shop (packs have pack_price instead). */
    private static function walk(mixed $node, array &$cards, int $depth = 0): void
    {
        if ($depth > 12 || (!is_array($node) && !is_object($node))) return;
        if (is_object($node) && isset($node->id, $node->slug, $node->seller) && is_numeric($node->id)
            && property_exists($node, 'price') && !property_exists($node, 'pack_price')) {
            $cards[] = $node;
        }
        foreach (is_object($node) ? get_object_vars($node) : $node as $child) {
            self::walk($child, $cards, $depth + 1);
        }
    }
}
