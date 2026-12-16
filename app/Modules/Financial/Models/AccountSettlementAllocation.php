<?php

namespace App\Modules\Financial\Models;

use Illuminate\Database\Eloquent\Model;

class AccountSettlementAllocation extends Model
{
    protected $fillable = ['account_settlement_id', 'target_type', 'target_id', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }
}
