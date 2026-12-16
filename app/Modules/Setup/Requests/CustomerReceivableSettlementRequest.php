<?php

namespace App\Modules\Setup\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CustomerReceivableSettlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'sale_id' => ['sometimes', 'integer', Rule::exists('sales', 'id')
                ->where('customer_id', $this->route('customer')?->id)->where('status', 'confirmed')->whereNull('deleted_at')],
            'cashbook_id' => ['required', 'integer', 'exists:cashbooks,id'],
            'cash_category_id' => ['required', 'integer', 'exists:cash_ledger_categories,id'],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'settlement_date' => ['required', 'date_format:Y-m-d'],
            'remark' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'max:100'],
            'currency_code' => ['prohibited'],
        ];
    }
}
