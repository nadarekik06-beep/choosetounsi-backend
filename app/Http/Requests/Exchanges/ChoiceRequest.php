<?php

namespace App\Http\Requests\Exchanges;

use App\Services\Exchanges\ExchangeCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Which delivered line, how many units, why: what the suggestions depend on. */
class ChoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;   // ownership: the controller only looks inside the caller's own orders
    }

    public function rules(): array
    {
        return [
            'order_id'       => 'required|integer',
            'order_item_id'  => 'required|integer',
            'quantity'       => 'required|integer|min:1|max:999',
            'complaint_type' => ['required', 'string', Rule::in([...ExchangeCatalog::SELLER_FAULT_REASONS, ...ExchangeCatalog::CLIENT_REASONS])],
            'search'         => 'nullable|string|max:80',
            'category_id'    => 'nullable|integer',
            'page'           => 'nullable|integer|min:1|max:500',
        ];
    }
}
