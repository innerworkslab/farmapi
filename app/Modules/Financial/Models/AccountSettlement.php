<?php

namespace App\Modules\Financial\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountSettlement extends Model
{
    protected $fillable = ['account_type', 'account_id', 'branch_id', 'cashbook_id', 'cashbook_transaction_id', 'currency_code', 'amount', 'business_date', 'remark', 'idempotency_key', 'state', 'reversal_reason', 'created_by_id'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'business_date' => 'date'];
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(AccountSettlementAllocation::class);
    }
}
