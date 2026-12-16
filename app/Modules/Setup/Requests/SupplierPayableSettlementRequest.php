<?php

namespace App\Modules\Setup\Requests;

use App\Modules\Purchasing\Models\PurchaseInvoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SupplierPayableSettlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $supplier = $this->route('supplier');

        return [
            'purchase_invoice_id' => [
                'sometimes', 'integer',
                Rule::exists('purchase_invoices', 'id')
                    ->where('supplier_id', $supplier?->id)
                    ->whereIn('status', [PurchaseInvoice::STATUS_OPEN, PurchaseInvoice::STATUS_CONFIRMED]),
            ],
            'cashbook_id' => ['required', 'integer', 'exists:cashbooks,id'],
            'amount' => ['required', 'numeric', 'gt:0', 'regex:/^\d{1,16}(?:\.\d{1,2})?$/'],
            'settlement_date' => ['required', 'date_format:Y-m-d'],
            'remark' => ['nullable', 'string', 'max:1000'],
            'business_date' => ['sometimes', 'date_format:Y-m-d'],
            'description' => ['sometimes', 'string', 'min:1', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'max:100', 'not_regex:/^purchase-invoice-initial-/'],
            'currency_code' => ['prohibited'],
            'invoice_currency_code' => ['prohibited'],
            'category_id' => ['prohibited'],
        ];
    }
}
