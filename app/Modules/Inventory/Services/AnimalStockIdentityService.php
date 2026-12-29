<?php

namespace App\Modules\Inventory\Services;

class AnimalStockIdentityService
{
    /** @param array<string, mixed> $attributes */
    public function key(array $attributes): string
    {
        $identity = [
            'item_id' => $attributes['item_id'] ?? null,
            'branch_id' => $attributes['branch_id'] ?? null,
            'farm_information_id' => $attributes['farm_information_id'] ?? null,
            'house_barn_id' => $attributes['house_barn_id'] ?? null,
            'pen_cage_pond_id' => $attributes['pen_cage_pond_id'] ?? null,
            'stock_uom_id' => $attributes['stock_uom_id'] ?? null,
        ];
        ksort($identity);

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }
}
