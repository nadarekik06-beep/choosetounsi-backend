<?php

namespace App\Http\Controllers\Api\Seller;

use App\Http\Controllers\Api\OfferManagementController;
use Illuminate\Http\Request;

class SellerOfferController extends OfferManagementController
{
    protected function ownerId(Request $request): ?int
    {
        return (int) $request->user()->id;
    }

    protected function role(): string
    {
        return 'seller';
    }
}
