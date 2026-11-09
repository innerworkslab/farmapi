<?php

namespace App\Modules\Setup\Resources;

use App\Modules\Financial\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SupplierPayableInvoiceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $total = Money::minor((string) $this->total_amount);
        $paid = Money::minor((string) ($this->confirmed_paid_amount ?? '0'));

        return [
            'id' => $this->id,
            'invoice_number' => $this->invoice_number,
            'supplier_id' => $this->supplier_id,
            'branch_id' => $this->branch_id,
            'branch' => $this->whenLoaded('branch', fn () => [
                'id' => $this->branch->id,
                'code' => $this->branch->code,
                'name' => $this->branch->name,
            ]),
            'invoice_date' => $this->invoice_date?->toDateString(),
            'status' => $this->status,
            'currency_code' => $this->currency_code ?? 'MMK',
            'total_amount' => Money::decimal($total),
            'paid_amount' => Money::decimal($paid),
            'outstanding_amount' => Money::decimal(max($total - $paid, 0)),
        ];
    }
}
