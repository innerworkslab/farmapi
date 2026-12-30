<?php

namespace Database\Seeders;

use App\Modules\Financial\Models\CashLedgerCategory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SalesReceiptCategorySeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $sales = CashLedgerCategory::withTrashed()->firstOrCreate(
                ['normalized_name' => 'sales receipts', 'direction' => CashLedgerCategory::DIRECTION_IN],
                ['name' => 'Sales Receipts', 'report_treatment' => 'income', 'status' => CashLedgerCategory::STATUS_ACTIVE]
            );

            $reversal = CashLedgerCategory::withTrashed()->firstOrCreate(
                ['normalized_name' => 'sales receipt reversal', 'direction' => CashLedgerCategory::DIRECTION_OUT],
                ['name' => 'Sales Receipt Reversal', 'report_treatment' => 'unclassified', 'status' => CashLedgerCategory::STATUS_ACTIVE]
            );

            foreach ([$sales, $reversal] as $category) {
                if ($category->trashed()) {
                    $category->restore();
                }
                if ($category->status !== CashLedgerCategory::STATUS_ACTIVE) {
                    $category->status = CashLedgerCategory::STATUS_ACTIVE;
                    $category->save();
                }
            }

            $sales->reversal_category_id = $reversal->id;
            $sales->save();
            $reversal->reversal_category_id = $sales->id;
            $reversal->save();
        });
    }
}
