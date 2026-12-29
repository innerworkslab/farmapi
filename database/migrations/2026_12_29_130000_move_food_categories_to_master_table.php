<?php

use App\Modules\Setup\Models\Food;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('foods') || ! Schema::hasTable('food_categories')) {
            return;
        }

        if (! Schema::hasColumn('foods', 'food_category_id')) {
            Schema::table('foods', function (Blueprint $table): void {
                $table->unsignedBigInteger('food_category_id')->nullable()->after('name');
            });
        }

        if (Schema::hasColumn('foods', 'category')) {
            DB::table('foods')->whereNull('food_category_id')->orderBy('id')->select('id', 'category')->chunkById(500, function ($foods): void {
                foreach ($foods as $food) {
                    $name = trim(preg_replace('/\s+/u', ' ', (string) $food->category) ?? (string) $food->category);
                    if ($name === '') {
                        $name = 'Uncategorized';
                    }
                    $normalized = mb_strtolower($name);
                    $category = DB::table('food_categories')->where('normalized_name', $normalized)->first();
                    if (! $category) {
                        $categoryId = DB::table('food_categories')->insertGetId([
                            'name' => $name,
                            'normalized_name' => $normalized,
                            'status' => 'active',
                            'version' => 1,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    } else {
                        $categoryId = $category->id;
                    }

                    DB::table('foods')->where('id', $food->id)->update(['food_category_id' => $categoryId]);
                }
            });
        }

        if (DB::table('foods')->whereNull('food_category_id')->exists()) {
            $category = DB::table('food_categories')->where('normalized_name', 'uncategorized')->first();
            if (! $category) {
                $categoryId = DB::table('food_categories')->insertGetId([
                    'name' => 'Uncategorized',
                    'normalized_name' => 'uncategorized',
                    'status' => 'active',
                    'version' => 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                $categoryId = $category->id;
            }
            DB::table('foods')->whereNull('food_category_id')->update(['food_category_id' => $categoryId]);
        }

        $foodCategoryColumn = collect(Schema::getColumns('foods'))->firstWhere('name', 'food_category_id');
        if ($foodCategoryColumn && $foodCategoryColumn['nullable']) {
            Schema::table('foods', function (Blueprint $table): void {
                $table->unsignedBigInteger('food_category_id')->nullable(false)->change();
            });
        }

        foreach (['foods_category_status_index', 'foods_target_animal_type_status_index'] as $index) {
            if (Schema::hasIndex('foods', $index)) {
                Schema::table('foods', function (Blueprint $table) use ($index): void {
                    $table->dropIndex($index);
                });
            }
        }

        foreach (['category', 'target_animal_type'] as $column) {
            if (Schema::hasColumn('foods', $column)) {
                Schema::table('foods', function (Blueprint $table) use ($column): void {
                    $table->dropColumn($column);
                });
            }
        }

        $foreignKeys = array_column(Schema::getForeignKeys('foods'), 'name');
        if (! in_array('foods_food_category_id_foreign', $foreignKeys, true)) {
            Schema::table('foods', function (Blueprint $table): void {
                $table->foreign('food_category_id', 'foods_food_category_id_foreign')
                    ->references('id')
                    ->on('food_categories')
                    ->restrictOnDelete();
            });
        }

        if (! Schema::hasIndex('foods', ['food_category_id', 'status'])) {
            Schema::table('foods', function (Blueprint $table): void {
                $table->index(['food_category_id', 'status']);
            });
        }

        if (Schema::hasTable('items')) {
            DB::table('foods')
                ->join('food_categories', 'food_categories.id', '=', 'foods.food_category_id')
                ->select('foods.id as food_id', 'food_categories.name as category_name')
                ->orderBy('foods.id')
                ->chunk(500, function ($foods): void {
                    foreach ($foods as $food) {
                        DB::table('items')
                            ->where('itemable_type', Food::class)
                            ->where('itemable_id', $food->food_id)
                            ->update(['master_category' => $food->category_name]);
                    }
                });
        }
    }

    public function down(): void
    {
        // The legacy target_animal_type values are intentionally discarded and cannot be reconstructed.
    }
};
