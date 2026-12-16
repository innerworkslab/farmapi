<?php

namespace App\Modules\Setup\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerReceivableInvoiceResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sale_id' => $this->id,
            'invoice_number' => $this->sale_number,
            'customer_id' => $this->customer_id,
            'branch_id' => $this->branch_id,
            'branch' => $this->whenLoaded('branch', fn () => [
                'id' => $this->branch->id, 'code' => $this->branch->code, 'name' => $this->branch->name,
            ]),
            'invoice_date' => $this->sale_date?->toDateString(),
            'status' => $this->status,
            'currency_code' => $this->currency_code,
            'total_amount' => $this->total_amount,
            'paid_amount' => $this->paid_amount,
            'outstanding_amount' => $this->ar_amount,
        ];
    }
}
