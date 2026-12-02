<?php

namespace App\Http\Requests\Exchanges;

use App\Services\Returns\ReturnPolicy;

/** The confirmed request (multipart: proof photos). */
class StoreExchangeRequest extends QuoteRequest
{
    public function rules(): array
    {
        $policy = app(ReturnPolicy::class)->enabled();
        $min = $policy ? ReturnPolicy::MIN_PHOTOS : 1;
        $max = $policy ? ReturnPolicy::MAX_PHOTOS : 5;

        return parent::rules() + [
            'description'           => 'required|string|min:20|max:2000',
            'item_unused_confirmed' => 'accepted',
            'expected_total'        => 'required|numeric|min:0',
            'images'                => "required|array|min:{$min}|max:{$max}",
            'images.*'              => 'image|mimes:jpeg,png,jpg,webp|max:5120',
        ];
    }

    public function messages(): array
    {
        return [
            'item_unused_confirmed.accepted' => __('exchange.errors.unused_required'),
            'images.required'                => __('messages.complaint.photo_required'),
        ];
    }
}
