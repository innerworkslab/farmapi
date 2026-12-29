<?php

use App\Modules\Setup\Models\Animal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('animals') && Schema::hasColumn('animals', 'animal_category_id')) {
            foreach (['animals_category_type_foreign', 'animals_animal_type_id_foreign'] as $foreignKey) {
                $foreignKeys = array_column(Schema::getForeignKeys('animals'), 'name');
                if (in_array($foreignKey, $foreignKeys, true)) {
                    Schema::table('animals', function (Blueprint $table) use ($foreignKey): void {
                        $table->dropForeign($foreignKey);
                    });
                }
            }

            $categoryIndex = 'animals_animal_type_id_animal_category_id_index';
            if (Schema::hasIndex('animals', $categoryIndex)) {
                Schema::table('animals', function (Blueprint $table) use ($categoryIndex): void {
                    $table->dropIndex($categoryIndex);
                });
            }

            if (Schema::hasColumn('animals', 'animal_category_id')) {
                Schema::table('animals', function (Blueprint $table): void {
                    $table->dropColumn('animal_category_id');
                });
            }

            $foreignKeys = array_column(Schema::getForeignKeys('animals'), 'name');
            if (! in_array('animals_animal_type_id_foreign', $foreignKeys, true)) {
                Schema::table('animals', function (Blueprint $table): void {
                    $table->foreign('animal_type_id', 'animals_animal_type_id_foreign')
                        ->references('id')
                        ->on('animal_types')
                        ->restrictOnDelete();
                });
            }
        }

        if (Schema::hasTable('items') && Schema::hasTable('animals') && Schema::hasTable('animal_types')) {
            DB::table('animals')
                ->join('animal_types', 'animal_types.id', '=', 'animals.animal_type_id')
                ->select('animals.id as animal_id', 'animal_types.name as type_name')
                ->orderBy('animals.id')
                ->chunk(500, function ($animals): void {
                    foreach ($animals as $animal) {
                        DB::table('items')
                            ->where('itemable_type', Animal::class)
                            ->where('itemable_id', $animal->animal_id)
                            ->update(['master_category' => $animal->type_name]);
                    }
                });
        }

        if (Schema::hasTable('animal_categories')) {
            Schema::drop('animal_categories');
        }
    }

    public function down(): void
    {
        // Category removal is intentionally irreversible. The current schema baseline has no category field.
    }
};
