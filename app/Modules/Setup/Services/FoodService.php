<?php

namespace App\Modules\Setup\Services;

use App\Modules\Inventory\Services\ItemRegistryService;
use App\Modules\Inventory\Services\ItemUomService;
use App\Modules\Setup\Repositories\FoodRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class FoodService extends BusinessMasterService
{
    public function __construct(FoodRepository $repository, private readonly ItemRegistryService $items)
    {
        parent::__construct($repository);
    }

    /** @param array<string, mixed> $data */
    public function create(array $data): Model
    {
        return DB::transaction(function () use ($data): Model {
            $data['code'] = 'TMP-'.\Illuminate\Support\Str::uuid();
            app(FoodCategoryService::class)->assertActive((int) $data['food_category_id']);
            app(ItemUomService::class)->validateMaster($data, 'consumption_uom_id');
            $food = $this->repository->create($data);
            $this->items->syncFromMaster($food);

            return $food->refresh()->load('item');
        });
    }

    /** @param array<string, mixed> $data */
    public function update(Model $model, array $data): Model
    {
        unset($data['code']);

        return DB::transaction(function () use ($model, $data): Model {
            $model = $model->newQuery()->lockForUpdate()->findOrFail($model->id);
            if ((int) $model->food_category_id !== (int) $data['food_category_id']) {
                app(FoodCategoryService::class)->assertActive((int) $data['food_category_id']);
            }
            app(ItemUomService::class)->validateMaster($data, 'consumption_uom_id', $model);
            $food = $this->repository->update($model, $data);
            $this->items->syncFromMaster($food);

            return $food->refresh()->load('item');
        });
    }

    public function toggleStatus(Model $model): Model
    {
        return DB::transaction(function () use ($model): Model {
            $food = $this->repository->toggleStatus($model);
            $this->items->syncFromMaster($food);

            return $food->refresh()->load('item');
        });
    }

    public function delete(Model $model): void
    {
        DB::transaction(function () use ($model): void {
            $this->items->deactivateFromMaster($model);
            $this->repository->delete($model);
        });
    }
}
