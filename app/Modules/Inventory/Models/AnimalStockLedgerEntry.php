<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Setup\Models\FarmInformation;
use App\Modules\Setup\Models\HouseBarn;
use App\Modules\Setup\Models\PenCagePond;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AnimalStockLedgerEntry extends Model
{
    protected $table = 'animal_stock_ledger_entries';

    protected $fillable = [
        'posting_id', 'posting_batch_id', 'source_module', 'source_type', 'source_id', 'transaction_type', 'direction',
        'identity_key', 'animal_stock_balance_id', 'item_id', 'branch_id', 'farm_information_id', 'house_barn_id',
        'pen_cage_pond_id', 'stock_uom_id', 'original_quantity', 'original_uom_id', 'conversion_factor', 'quantity_in',
        'quantity_out', 'balance_before', 'balance_after', 'posting_status', 'posted_by_id', 'posted_at',
        'original_ledger_entry_id', 'idempotency_key', 'metadata',
    ];

    protected function casts(): array
    {
        return ['posted_at' => 'datetime', 'metadata' => 'array'];
    }

    public function balance(): BelongsTo
    {
        return $this->belongsTo(AnimalStockBalance::class, 'animal_stock_balance_id');
    }

    public function farmInformation(): BelongsTo
    {
        return $this->belongsTo(FarmInformation::class);
    }

    public function houseBarn(): BelongsTo
    {
        return $this->belongsTo(HouseBarn::class);
    }

    public function penCagePond(): BelongsTo
    {
        return $this->belongsTo(PenCagePond::class);
    }
}
