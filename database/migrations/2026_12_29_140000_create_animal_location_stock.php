<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('purchase_receipt_lines')) {
            foreach (['target_house_barn_id', 'target_pen_cage_pond_id'] as $column) {
                if (! Schema::hasColumn('purchase_receipt_lines', $column)) {
                    Schema::table('purchase_receipt_lines', fn (Blueprint $table) => $table->foreignId($column)->nullable()->constrained($column === 'target_house_barn_id' ? 'house_barns' : 'pen_cage_ponds')->restrictOnDelete());
                }
            }
        }
        if (! Schema::hasTable('animal_stock_balances')) {
            Schema::create('animal_stock_balances', function (Blueprint $table): void {
                $table->id();
                $table->string('identity_key')->unique();
                $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('farm_information_id')->nullable()->constrained('farm_information')->nullOnDelete();
                $table->foreignId('house_barn_id')->nullable()->constrained('house_barns')->restrictOnDelete();
                $table->foreignId('pen_cage_pond_id')->nullable()->constrained('pen_cage_ponds')->restrictOnDelete();
                $table->foreignId('stock_uom_id')->constrained('uoms')->restrictOnDelete();
                foreach (['on_hand_quantity', 'reserved_quantity', 'quarantined_quantity', 'damaged_quantity', 'expired_quantity', 'available_quantity'] as $column) {
                    $table->decimal($column, 18, 6)->default(0);
                }
                $table->unsignedInteger('version')->default(1);
                $table->unsignedBigInteger('last_ledger_entry_id')->nullable();
                $table->timestamps();
                $table->index(['farm_information_id', 'house_barn_id', 'pen_cage_pond_id'], 'animal_stock_location_idx');
            });
        }

        if (! Schema::hasTable('animal_stock_ledger_entries')) {
            Schema::create('animal_stock_ledger_entries', function (Blueprint $table): void {
                $table->id();
                $table->string('posting_id')->unique();
                $table->string('posting_batch_id')->index();
                $table->string('source_module')->default('farms');
                $table->string('source_type')->index();
                $table->unsignedBigInteger('source_id');
                $table->string('transaction_type')->index();
                $table->string('direction');
                $table->string('identity_key')->index();
                $table->foreignId('animal_stock_balance_id')->constrained('animal_stock_balances')->restrictOnDelete();
                $table->foreignId('item_id')->constrained('items')->restrictOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
                $table->foreignId('farm_information_id')->nullable()->constrained('farm_information')->nullOnDelete();
                $table->foreignId('house_barn_id')->nullable()->constrained('house_barns')->restrictOnDelete();
                $table->foreignId('pen_cage_pond_id')->nullable()->constrained('pen_cage_ponds')->restrictOnDelete();
                $table->foreignId('stock_uom_id')->constrained('uoms')->restrictOnDelete();
                $table->decimal('original_quantity', 18, 6);
                $table->foreignId('original_uom_id')->constrained('uoms')->restrictOnDelete();
                $table->decimal('conversion_factor', 18, 8)->default(1);
                $table->decimal('quantity_in', 18, 6)->default(0);
                $table->decimal('quantity_out', 18, 6)->default(0);
                $table->decimal('balance_before', 18, 6)->default(0);
                $table->decimal('balance_after', 18, 6)->default(0);
                $table->string('posting_status')->default('posted')->index();
                $table->foreignId('posted_by_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('posted_at')->nullable();
                $table->unsignedBigInteger('original_ledger_entry_id')->nullable();
                $table->string('idempotency_key')->nullable()->unique();
                $table->json('metadata')->nullable();
                $table->timestamps();
                $table->index(['farm_information_id', 'posted_at'], 'animal_led_farm_posted_idx');
                $table->index(['source_type', 'source_id'], 'animal_led_source_idx');
            });
        }

        if (Schema::hasTable('inventory_balances')) {
            DB::table('inventory_balances')->where('category', 'animal')->orderBy('id')->each(function (object $row): void {
                DB::table('animal_stock_balances')->updateOrInsert(['id' => $row->id], [
                    'identity_key' => $row->identity_key,
                    'item_id' => $row->item_id,
                    'branch_id' => $row->branch_id,
                    'farm_information_id' => $row->farm_information_id,
                    'house_barn_id' => null,
                    'pen_cage_pond_id' => null,
                    'stock_uom_id' => $row->stock_uom_id,
                    'on_hand_quantity' => $row->on_hand_quantity,
                    'reserved_quantity' => $row->reserved_quantity,
                    'quarantined_quantity' => $row->quarantined_quantity,
                    'damaged_quantity' => $row->damaged_quantity,
                    'expired_quantity' => $row->expired_quantity,
                    'available_quantity' => $row->available_quantity,
                    'version' => $row->version,
                    'last_ledger_entry_id' => $row->last_ledger_entry_id,
                    'created_at' => $row->created_at,
                    'updated_at' => $row->updated_at,
                ]);
            });
        }

        if (Schema::hasTable('inventory_ledger_entries')) {
            DB::table('inventory_ledger_entries')->where('category', 'animal')->orderBy('id')->each(function (object $row): void {
                $balanceId = DB::table('animal_stock_balances')->where('identity_key', $row->identity_key)->value('id');
                if (! $balanceId) {
                    return;
                }
                DB::table('animal_stock_ledger_entries')->updateOrInsert(['id' => $row->id], [
                    'posting_id' => $row->posting_id,
                    'posting_batch_id' => $row->posting_batch_id,
                    'source_module' => $row->source_module,
                    'source_type' => $row->source_type,
                    'source_id' => $row->source_id,
                    'transaction_type' => $row->transaction_type,
                    'direction' => $row->direction,
                    'identity_key' => $row->identity_key,
                    'animal_stock_balance_id' => $balanceId,
                    'item_id' => $row->item_id,
                    'branch_id' => $row->branch_id,
                    'farm_information_id' => $row->farm_information_id,
                    'house_barn_id' => null,
                    'pen_cage_pond_id' => null,
                    'stock_uom_id' => $row->stock_uom_id,
                    'original_quantity' => $row->original_quantity,
                    'original_uom_id' => $row->original_uom_id,
                    'conversion_factor' => $row->conversion_factor,
                    'quantity_in' => $row->quantity_in,
                    'quantity_out' => $row->quantity_out,
                    'balance_before' => $row->balance_before,
                    'balance_after' => $row->balance_after,
                    'posting_status' => $row->posting_status,
                    'posted_by_id' => $row->posted_by_id,
                    'posted_at' => $row->posted_at,
                    'original_ledger_entry_id' => $row->original_ledger_entry_id,
                    'idempotency_key' => $row->idempotency_key,
                    'metadata' => $row->metadata,
                    'created_at' => $row->created_at,
                    'updated_at' => $row->updated_at,
                ]);
            });
        }

        $this->retarget('farm_animal_profiles', 'animal_balance_id');
        $this->retarget('farm_operation_targets', 'animal_balance_id');
        $this->retarget('farm_alerts', 'animal_balance_id');
        $this->retarget('farm_feeding_plans', 'animal_balance_id');
        $this->retarget('farm_feeding_targets', 'animal_balance_id');
        $this->retarget('farm_feeding_records', 'animal_balance_id');
        $this->retarget('sales', 'inventory_balance_id');

        if (Schema::hasTable('inventory_ledger_entries')) {
            DB::table('inventory_ledger_entries')->where('category', 'animal')->delete();
        }
        if (Schema::hasTable('inventory_balances')) {
            DB::table('inventory_balances')->where('category', 'animal')->delete();
        }
    }

    private function retarget(string $tableName, string $column): void
    {
        if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, $column)) {
            return;
        }
        $foreignKeys = Schema::getForeignKeys($tableName);
        foreach ($foreignKeys as $foreignKey) {
            if (($foreignKey['columns'][0] ?? null) === $column && ($foreignKey['foreign_table'] ?? null) === 'inventory_balances') {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropForeign($foreignKey['name']));
            }
        }
        if (! collect(Schema::getForeignKeys($tableName))->contains(fn ($fk) => ($fk['columns'][0] ?? null) === $column && ($fk['foreign_table'] ?? null) === 'animal_stock_balances')) {
            Schema::table($tableName, fn (Blueprint $table) => $table->foreign($column)->references('id')->on('animal_stock_balances')->restrictOnDelete());
        }
    }

    public function down(): void
    {
        // Animal stock is intentionally kept after deployment; moving it back to warehouses would lose location semantics.
    }
};
