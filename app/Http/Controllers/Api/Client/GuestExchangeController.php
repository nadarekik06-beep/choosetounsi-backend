<?php

namespace App\Http\Controllers\Api\Client;

use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** The same exchange for a guest: the X-Order-Token opens exactly one order (guest.order). */
class GuestExchangeController extends ExchangeController
{
    protected function ownedOrders(Request $request): Builder
    {
        return Order::whereKey($this->guestOrder($request)->id);
    }

    protected function client(Request $request): ?User
    {
        return $this->guestOrder($request)->user;
    }

    private function guestOrder(Request $request): Order
    {
        $order = $request->attributes->get('guest_order');
        abort_unless($order instanceof Order, 404);
        return $order;
    }
}
