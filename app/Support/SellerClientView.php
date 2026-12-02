<?php

namespace App\Support;

use App\Models\Complaint;

/**
 * A return / complaint as its seller may see the client: name and governorate,
 * like a normal order. Never an e-mail, a phone number or a street address.
 *
 * Call it last, on the model about to be serialized: it replaces the loaded
 * `user` and `order` relations with allow-lists (services load them for their
 * own needs, and they would otherwise go out with the response).
 */
class SellerClientView
{
    private const ORDER_FIELDS = ['id', 'order_number', 'total_amount', 'status', 'return_status', 'created_at', 'wilaya'];

    public static function apply(Complaint $c): Complaint
    {
        $order = $c->order()->first();
        $user  = $c->user()->first();

        $c->unsetRelation('order');
        $c->unsetRelation('user');

        $c->setAttribute('buyer', [
            'is_guest' => $c->isGuest(),
            'name'     => $user?->name ?? $order?->guest_name ?? $order?->recipient_name,
            'wilaya'   => $order?->wilaya,
        ]);
        $c->setAttribute('user', $user ? ['id' => $user->id, 'name' => $user->name] : null);
        $c->setAttribute('order', $order
            ? collect(self::ORDER_FIELDS)->mapWithKeys(fn ($f) => [$f => $order->getAttribute($f)])->all()
            : null);

        return $c;
    }
}
