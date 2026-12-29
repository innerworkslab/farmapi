<?php

namespace App\Modules\Setup\Repositories;

use App\Modules\Setup\Models\Food;

class FoodRepository extends BusinessMasterRepository
{
    protected function modelClass(): string
    {
        return Food::class;
    }

    protected function searchColumns(): array
    {
        return ['code', 'name', 'brand', 'manufacturer'];
    }

    protected function filterColumns(): array
    {
        return ['food_category_id' => 'food_category_id', 'default_supplier_id' => 'default_supplier_id', 'status' => 'status'];
    }

    protected function relations(): array
    {
        return ['foodCategory', 'purchaseUom', 'stockUom', 'consumptionUom', 'defaultSupplier'];
    }
}
