<?php

namespace Database\Seeders;

use App\Modules\Setup\Models\FoodCategory;
use Illuminate\Database\Seeder;

class FoodCategorySeeder extends Seeder
{
    public function run(): void
    {
        $category = FoodCategory::withTrashed()->firstOrCreate(
            ['normalized_name' => 'feed'],
            ['name' => 'Feed', 'status' => FoodCategory::STATUS_ACTIVE]
        );
        if ($category->trashed()) {
            $category->restore();
        }
        if ($category->status !== FoodCategory::STATUS_ACTIVE) {
            $category->update(['status' => FoodCategory::STATUS_ACTIVE]);
        }
    }

    public static function feedCategoryId(): int
    {
        return (int) FoodCategory::query()->where('normalized_name', 'feed')->firstOrFail()->id;
    }
}
