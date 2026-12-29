<?php

namespace App\Modules\Inventory\Services;

use App\Models\User;
use App\Modules\Inventory\Models\AnimalStockBalance;
use App\Modules\Inventory\Models\AnimalStockLedgerEntry;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AnimalStockMovementService
{
    public function post(AnimalStockBalance $balance, float $delta, string $source, int $sourceId, User $actor, string $key, array $metadata = []): AnimalStockLedgerEntry
    {
        $before = (float) $balance->on_hand_quantity;
        $after = round($before + $delta, 6);
        $restricted = (float) $balance->reserved_quantity + (float) $balance->quarantined_quantity + (float) $balance->damaged_quantity + (float) $balance->expired_quantity;
        if ($after < 0 || ($delta < 0 && $after < $restricted && $source !== 'mortality')) {
            throw ValidationException::withMessages(['quantity' => 'Quantity exceeds eligible animal stock.']);
        }
        if ($source === 'mortality' && $after < (float) $balance->reserved_quantity) {
            throw ValidationException::withMessages(['quantity' => 'Release animal reservations before recording this mortality.']);
        }

        $ledger = AnimalStockLedgerEntry::query()->create([
            'posting_id' => 'AMOV-'.Str::uuid(),
            'posting_batch_id' => $source.'-'.$sourceId,
            'source_module' => $source === 'animal_receipt' ? 'purchasing' : (str_starts_with($source, 'sale') ? 'sales' : 'farms'),
            'source_type' => $source,
            'source_id' => $sourceId,
            'transaction_type' => $source,
            'direction' => $delta < 0 ? 'out' : 'in',
            'identity_key' => $balance->identity_key,
            'animal_stock_balance_id' => $balance->id,
            'item_id' => $balance->item_id,
            'branch_id' => $balance->branch_id,
            'farm_information_id' => $balance->farm_information_id,
            'house_barn_id' => $balance->house_barn_id,
            'pen_cage_pond_id' => $balance->pen_cage_pond_id,
            'stock_uom_id' => $balance->stock_uom_id,
            'original_quantity' => abs($delta),
            'original_uom_id' => $balance->stock_uom_id,
            'conversion_factor' => 1,
            'quantity_in' => max(0, $delta),
            'quantity_out' => max(0, -$delta),
            'balance_before' => $before,
            'balance_after' => $after,
            'posting_status' => 'posted',
            'posted_by_id' => $actor->id,
            'posted_at' => now(),
            'idempotency_key' => $key,
            'metadata' => $metadata,
        ]);

        $balance->on_hand_quantity = $after;
        if ($source === 'mortality') {
            $remaining = max(0, $after - (float) $balance->reserved_quantity);
            foreach (['quarantined_quantity', 'damaged_quantity', 'expired_quantity'] as $field) {
                $balance->{$field} = min((float) $balance->{$field}, $remaining);
                $remaining -= (float) $balance->{$field};
            }
        }
        $balance->available_quantity = max(0, $after - (float) $balance->reserved_quantity - (float) $balance->quarantined_quantity - (float) $balance->damaged_quantity - (float) $balance->expired_quantity);
        $balance->last_ledger_entry_id = $ledger->id;
        $balance->version++;
        $balance->save();

        return $ledger;
    }
}
