<?php

namespace App\Modules\Setup\Services;

use App\Modules\Inventory\Services\ItemRegistryService;
use App\Modules\Setup\Models\Food;
use App\Modules\Setup\Models\FoodCategory;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FoodCategoryService
{
    public function __construct(private readonly ItemRegistryService $items) {}

    /** @param array<string, mixed> $filters */
    public function paginate(array $filters): LengthAwarePaginator
    {
        return FoodCategory::query()
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where('name', 'like', '%'.trim($search).'%'))
            ->orderBy('name')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 15));
    }

    /** @param array<string, mixed> $data */
    public function create(array $data): FoodCategory
    {
        try {
            return DB::transaction(function () use ($data): FoodCategory {
                $name = $this->cleanName($data['name']);
                $normalized = $this->normalizeName($name);
                $this->assertNameAvailable($normalized);

                return FoodCategory::query()->create([
                    'name' => $name,
                    'normalized_name' => $normalized,
                    'status' => FoodCategory::STATUS_ACTIVE,
                    'version' => 1,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'A food category with this name already exists.']);
        }
    }

    /** @param array<string, mixed> $data */
    public function update(FoodCategory $category, array $data): FoodCategory
    {
        try {
            return DB::transaction(function () use ($category, $data): FoodCategory {
                $category = FoodCategory::query()->lockForUpdate()->findOrFail($category->id);
                $name = $this->cleanName($data['name']);
                $normalized = $this->normalizeName($name);
                $this->assertNameAvailable($normalized, $category->id);
                $renamed = $category->name !== $name;
                $category->name = $name;
                $category->normalized_name = $normalized;
                $category->version++;
                $category->save();

                if ($renamed) {
                    $foods = Food::withTrashed()->where('food_category_id', $category->id)->lockForUpdate()->get();
                    foreach ($foods as $food) {
                        if (! $food->trashed()) {
                            $this->items->syncFromMaster($food);
                        }
                    }
                }

                return $category->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'A food category with this name already exists.']);
        }
    }

    public function toggleStatus(FoodCategory $category): FoodCategory
    {
        return DB::transaction(function () use ($category): FoodCategory {
            $category = FoodCategory::query()->lockForUpdate()->findOrFail($category->id);
            $category->status = $category->status === FoodCategory::STATUS_ACTIVE
                ? FoodCategory::STATUS_INACTIVE
                : FoodCategory::STATUS_ACTIVE;
            $category->version++;
            $category->save();

            return $category->refresh();
        });
    }

    public function delete(FoodCategory $category): void
    {
        DB::transaction(function () use ($category): void {
            $category = FoodCategory::query()->lockForUpdate()->findOrFail($category->id);
            if (Food::withTrashed()->where('food_category_id', $category->id)->exists()) {
                throw ValidationException::withMessages(['food_category' => 'This category is used by food records. Deactivate it instead of deleting it.']);
            }

            $category->delete();
        });
    }

    public function assertActive(int $id): void
    {
        $category = FoodCategory::query()->lockForUpdate()->find($id);
        if (! $category || $category->status !== FoodCategory::STATUS_ACTIVE) {
            throw ValidationException::withMessages(['food_category_id' => 'Select an active food category.']);
        }
    }

    private function assertNameAvailable(string $normalized, ?int $ignoreId = null): void
    {
        $query = FoodCategory::withTrashed()->where('normalized_name', $normalized);
        if ($ignoreId !== null) {
            $query->whereKeyNot($ignoreId);
        }
        if ($query->exists()) {
            throw ValidationException::withMessages(['name' => 'A food category with this name already exists.']);
        }
    }

    private function cleanName(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    }

    private function normalizeName(string $name): string
    {
        return mb_strtolower($this->cleanName($name));
    }
}
