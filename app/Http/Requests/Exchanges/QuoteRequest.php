<?php

namespace App\Http\Requests\Exchanges;

class QuoteRequest extends ChoiceRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'new_product_id' => 'required|integer',
            'new_variant_id' => 'nullable|integer',
        ];
    }
}
