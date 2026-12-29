<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Farms\Models\AnimalProfile;
use App\Modules\Farms\Models\FarmAlert;
use App\Modules\Farms\Models\FeedingRecord;
use App\Modules\Farms\Models\FeedingTarget;
use App\Modules\Farms\Models\OperationTarget;
use App\Modules\Setup\Models\FarmInformation;
use App\Modules\Setup\Models\HouseBarn;
use App\Modules\Setup\Models\PenCagePond;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AnimalStockBalance extends Model
{
    protected $table = 'animal_stock_balances';

    protected $fillable = [
        'identity_key', 'item_id', 'branch_id', 'farm_information_id', 'house_barn_id', 'pen_cage_pond_id',
        'stock_uom_id', 'on_hand_quantity', 'reserved_quantity', 'quarantined_quantity', 'damaged_quantity',
        'expired_quantity', 'available_quantity', 'version', 'last_ledger_entry_id',
    ];

    protected function casts(): array
    {
        return [
            'on_hand_quantity' => 'decimal:6', 'reserved_quantity' => 'decimal:6', 'quarantined_quantity' => 'decimal:6',
            'damaged_quantity' => 'decimal:6', 'expired_quantity' => 'decimal:6', 'available_quantity' => 'decimal:6',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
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

    public function stockUom(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Setup\Models\Uom::class, 'stock_uom_id');
    }

    public function profile(): HasOne
    {
        return $this->hasOne(AnimalProfile::class, 'animal_balance_id');
    }

    public function farmAlerts(): HasMany
    {
        return $this->hasMany(FarmAlert::class, 'animal_balance_id');
    }

    public function operationTargets(): HasMany
    {
        return $this->hasMany(OperationTarget::class, 'animal_balance_id');
    }

    public function feedings(): HasMany
    {
        return $this->hasMany(FeedingRecord::class, 'animal_balance_id');
    }

    public function feedingTargets(): HasMany
    {
        return $this->hasMany(FeedingTarget::class, 'animal_balance_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(AnimalStockLedgerEntry::class, 'animal_stock_balance_id');
    }

    public function getLocationAttribute(): ?string
    {
        return $this->penCagePond?->name ?? $this->houseBarn?->name;
    }
}
