<?php

use App\Modules\Auth\Controllers\AuthController;
use App\Modules\Setup\Controllers\FarmLocationController;
use App\Modules\Auth\Controllers\AuthorizationController;
use App\Modules\Farms\Controllers\FarmController;
use App\Modules\Farms\Controllers\FarmOperationController;
use App\Modules\Farms\Controllers\FarmReportController;
use App\Modules\Farms\Controllers\FeedingController;
use App\Modules\Financial\Controllers\AssetCategoryController;
use App\Modules\Financial\Controllers\CashbookController;
use App\Modules\Financial\Controllers\CustomerReceivableController;
use App\Modules\Financial\Controllers\SupplierPayableController;
use App\Modules\Financial\Controllers\CashbookReportController;
use App\Modules\Financial\Controllers\CashbookTransactionController;
use App\Modules\Financial\Controllers\CashbookTransferController;
use App\Modules\Financial\Controllers\CashLedgerCategoryController;
use App\Modules\Financial\Controllers\DepreciationController;
use App\Modules\Financial\Controllers\FinancialControlController;
use App\Modules\Financial\Controllers\FinancialIntegrityController;
use App\Modules\Financial\Controllers\PayrollRecoveryController;
use App\Modules\Financial\Controllers\StaffAdvanceController;
use App\Modules\Financial\Controllers\StaffAdvanceRepaymentController;
use App\Modules\Financial\Middleware\FinancialSecurityAudit;
use App\Modules\Inventory\Controllers\InventoryAdjustmentController as OperationalInventoryAdjustmentController;
use App\Modules\Inventory\Controllers\InventoryBalanceController;
use App\Modules\Inventory\Controllers\InventoryConfirmationController;
use App\Modules\Inventory\Controllers\InventoryLedgerController;
use App\Modules\Inventory\Controllers\ItemController;
use App\Modules\Purchasing\Controllers\PurchaseInvoiceController;
use App\Modules\Purchasing\Controllers\PurchasePaymentController;
use App\Modules\Purchasing\Controllers\PurchaseReceiptController;
use App\Modules\Sales\Controllers\SaleController;
use App\Modules\Setup\Controllers\ActivityLogController;
use App\Modules\Setup\Controllers\AdminController;
use App\Modules\Setup\Controllers\AnimalClassificationController;
use App\Modules\Setup\Controllers\AnimalController;
use App\Modules\Setup\Controllers\BranchController;
use App\Modules\Setup\Controllers\CustomerController;
use App\Modules\Setup\Controllers\EquipmentController;
use App\Modules\Setup\Controllers\FarmInformationController;
use App\Modules\Setup\Controllers\FoodController;
use App\Modules\Setup\Controllers\FoodCategoryController;
use App\Modules\Setup\Controllers\GeographyController;
use App\Modules\Setup\Controllers\InventoryController;
use App\Modules\Setup\Controllers\MedicineController;
use App\Modules\Setup\Controllers\RoleController;
use App\Modules\Setup\Controllers\StaffController;
use App\Modules\Setup\Controllers\SupplierController;
use App\Modules\Setup\Controllers\UomController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('/auth/login', [AuthController::class, 'login']);

    Route::prefix('setup')->group(function (): void {
        Route::get('divisions', [GeographyController::class, 'divisions']);
        Route::get('divisions/{division}/townships', [GeographyController::class, 'townships'])->whereNumber('division');
    });

    Route::middleware(['auth:sanctum', 'active_user'])->group(function (): void {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);

        Route::get('/authorization/permissions', [AuthorizationController::class, 'permissions'])
            ->middleware('permission:authorization.permissions.view');

        Route::prefix('sales')->middleware(FinancialSecurityAudit::class)->group(function (): void {
            Route::get('/', [SaleController::class, 'index'])->middleware('permission:sales.view');
            Route::get('farms', [SaleController::class, 'farms'])->middleware('permission:sales.view');
            Route::get('batches', [SaleController::class, 'batches'])->middleware('permission:sales.view');
            Route::get('customers', [SaleController::class, 'customers'])->middleware('permission:sales.view');
            Route::post('/', [SaleController::class, 'store'])->middleware('permission:sales.manage');
            Route::get('{sale}/invoice', [SaleController::class, 'invoice'])->middleware('permission:sales.view');
            Route::get('{sale}', [SaleController::class, 'show'])->middleware('permission:sales.view');
            Route::post('{sale}', [SaleController::class, 'update'])->middleware('permission:sales.manage');
            Route::delete('{sale}', [SaleController::class, 'destroy'])->middleware('permission:sales.manage');
            Route::post('{sale}/confirm', [SaleController::class, 'confirm'])->middleware('permission:sales.manage');
            Route::post('{sale}/receipts', [SaleController::class, 'receive'])->middleware('permission:sales.manage');
            Route::post('{sale}/cancel', [SaleController::class, 'cancel'])->middleware('permission:sales.manage');
        });

        Route::prefix('setup')->group(function (): void {
            foreach (['animal-types', 'animal-breeds'] as $kind) {
                $permission = 'setup.'.str_replace('-', '_', $kind);
                $readPermission = $permission.'.view|setup.animals.view|setup.animals.create|setup.animals.update';
                if ($kind === 'animal-types') {
                    $readPermission .= '|setup.medicines.view|setup.medicines.create|setup.medicines.update';
                }
                Route::get($kind, [AnimalClassificationController::class, 'index'])->defaults('classification_kind', $kind)->middleware('permission:'.$readPermission);
                Route::post($kind, [AnimalClassificationController::class, 'store'])->defaults('classification_kind', $kind)->middleware('permission:'.$permission.'.create');
                Route::get($kind.'/{classification}', [AnimalClassificationController::class, 'show'])->whereNumber('classification')->defaults('classification_kind', $kind)->middleware('permission:'.$readPermission);
                Route::post($kind.'/{classification}', [AnimalClassificationController::class, 'update'])->whereNumber('classification')->defaults('classification_kind', $kind)->middleware('permission:'.$permission.'.update');
                Route::post($kind.'/{classification}/toggle-status', [AnimalClassificationController::class, 'toggleStatus'])->whereNumber('classification')->defaults('classification_kind', $kind)->middleware('permission:'.$permission.'.update');
                Route::delete($kind.'/{classification}', [AnimalClassificationController::class, 'destroy'])->whereNumber('classification')->defaults('classification_kind', $kind)->middleware('permission:'.$permission.'.delete');
            }

            Route::get('branches', [BranchController::class, 'index'])->middleware('permission:setup.branches.view');
            Route::post('branches', [BranchController::class, 'store'])->middleware('permission:setup.branches.create');
            Route::get('branches/{branch}', [BranchController::class, 'show'])->middleware('permission:setup.branches.view');
            Route::post('branches/{branch}', [BranchController::class, 'update'])->middleware('permission:setup.branches.update');
            Route::post('branches/{branch}/toggle-status', [BranchController::class, 'toggleStatus'])->middleware('permission:setup.branches.update');
            Route::delete('branches/{branch}', [BranchController::class, 'destroy'])->middleware('permission:setup.branches.delete');

            Route::get('roles', [RoleController::class, 'index'])->middleware('permission:setup.roles.view');
            Route::post('roles', [RoleController::class, 'store'])->middleware('permission:setup.roles.create');
            Route::get('roles/{role}', [RoleController::class, 'show'])->middleware('permission:setup.roles.view');
            Route::post('roles/{role}', [RoleController::class, 'update'])->middleware('permission:setup.roles.update');
            Route::post('roles/{role}/toggle-status', [RoleController::class, 'toggleStatus'])->middleware('permission:setup.roles.update');
            Route::delete('roles/{role}', [RoleController::class, 'destroy'])->middleware('permission:setup.roles.delete');

            Route::get('admins', [AdminController::class, 'index'])->middleware('permission:setup.admins.view');
            Route::post('admins', [AdminController::class, 'store'])->middleware('permission:setup.admins.create');
            Route::get('admins/{admin}', [AdminController::class, 'show'])->middleware('permission:setup.admins.view');
            Route::post('admins/{admin}', [AdminController::class, 'update'])->middleware('permission:setup.admins.update');
            Route::delete('admins/{admin}', [AdminController::class, 'destroy'])->middleware('permission:setup.admins.delete');

            Route::get('customers', [CustomerController::class, 'index'])->middleware('permission:setup.customers.view');
            Route::post('customers', [CustomerController::class, 'store'])->middleware('permission:setup.customers.create');
            Route::get('customers/{customer}', [CustomerController::class, 'show'])->middleware('permission:setup.customers.view');
            Route::post('customers/{customer}', [CustomerController::class, 'update'])->middleware('permission:setup.customers.update');
            Route::post('customers/{customer}/toggle-status', [CustomerController::class, 'toggleStatus'])->middleware('permission:setup.customers.update');
            Route::delete('customers/{customer}', [CustomerController::class, 'destroy'])->middleware('permission:setup.customers.delete');

            Route::get('suppliers', [SupplierController::class, 'index'])->middleware('permission:setup.suppliers.view');
            Route::post('suppliers', [SupplierController::class, 'store'])->middleware('permission:setup.suppliers.create');
            Route::get('suppliers/{supplier}', [SupplierController::class, 'show'])->middleware('permission:setup.suppliers.view');
            Route::post('suppliers/{supplier}', [SupplierController::class, 'update'])->middleware('permission:setup.suppliers.update');
            Route::post('suppliers/{supplier}/toggle-status', [SupplierController::class, 'toggleStatus'])->middleware('permission:setup.suppliers.update');
            Route::delete('suppliers/{supplier}', [SupplierController::class, 'destroy'])->middleware('permission:setup.suppliers.delete');

            Route::get('staff', [StaffController::class, 'index'])->middleware('permission:setup.staff.view');
            Route::post('staff', [StaffController::class, 'store'])->middleware('permission:setup.staff.create');
            Route::get('staff/{staff}', [StaffController::class, 'show'])->middleware('permission:setup.staff.view');
            Route::post('staff/{staff}', [StaffController::class, 'update'])->middleware('permission:setup.staff.update');
            Route::post('staff/{staff}/toggle-status', [StaffController::class, 'toggleStatus'])->middleware('permission:setup.staff.update');

            Route::get('uoms', [UomController::class, 'index'])->middleware('permission:setup.uoms.view');
            Route::post('uoms', [UomController::class, 'store'])->middleware('permission:setup.uoms.create');
            Route::get('uoms/{uom}', [UomController::class, 'show'])->middleware('permission:setup.uoms.view');
            Route::post('uoms/{uom}', [UomController::class, 'update'])->middleware('permission:setup.uoms.update');
            Route::post('uoms/{uom}/toggle-status', [UomController::class, 'toggleStatus'])->middleware('permission:setup.uoms.update');
            Route::delete('uoms/{uom}', [UomController::class, 'destroy'])->middleware('permission:setup.uoms.delete');

            Route::get('inventories', [InventoryController::class, 'index'])->middleware('permission:setup.inventories.view');
            Route::post('inventories', [InventoryController::class, 'store'])->middleware('permission:setup.inventories.create');
            Route::get('inventories/{inventory}', [InventoryController::class, 'show'])->middleware('permission:setup.inventories.view');
            Route::post('inventories/{inventory}', [InventoryController::class, 'update'])->middleware('permission:setup.inventories.update');
            Route::post('inventories/{inventory}/toggle-status', [InventoryController::class, 'toggleStatus'])->middleware('permission:setup.inventories.update');
            Route::delete('inventories/{inventory}', [InventoryController::class, 'destroy'])->middleware('permission:setup.inventories.delete');

            Route::get('foods', [FoodController::class, 'index'])->middleware('permission:setup.foods.view');
            Route::post('foods', [FoodController::class, 'store'])->middleware('permission:setup.foods.create');
            Route::get('foods/{food}', [FoodController::class, 'show'])->middleware('permission:setup.foods.view');
            Route::post('foods/{food}', [FoodController::class, 'update'])->middleware('permission:setup.foods.update');
            Route::post('foods/{food}/toggle-status', [FoodController::class, 'toggleStatus'])->middleware('permission:setup.foods.update');
            Route::delete('foods/{food}', [FoodController::class, 'destroy'])->middleware('permission:setup.foods.delete');

            $foodCategoryReadPermission = 'setup.food_categories.view|setup.foods.view|setup.foods.create|setup.foods.update';
            Route::get('food-categories', [FoodCategoryController::class, 'index'])->middleware('permission:'.$foodCategoryReadPermission);
            Route::post('food-categories', [FoodCategoryController::class, 'store'])->middleware('permission:setup.food_categories.create');
            Route::get('food-categories/{foodCategory}', [FoodCategoryController::class, 'show'])->middleware('permission:'.$foodCategoryReadPermission);
            Route::post('food-categories/{foodCategory}', [FoodCategoryController::class, 'update'])->middleware('permission:setup.food_categories.update');
            Route::post('food-categories/{foodCategory}/toggle-status', [FoodCategoryController::class, 'toggleStatus'])->middleware('permission:setup.food_categories.update');
            Route::delete('food-categories/{foodCategory}', [FoodCategoryController::class, 'destroy'])->middleware('permission:setup.food_categories.delete');

            Route::get('medicines', [MedicineController::class, 'index'])->middleware('permission:setup.medicines.view');
            Route::post('medicines', [MedicineController::class, 'store'])->middleware('permission:setup.medicines.create');
            Route::get('medicines/{medicine}', [MedicineController::class, 'show'])->middleware('permission:setup.medicines.view');
            Route::post('medicines/{medicine}', [MedicineController::class, 'update'])->middleware('permission:setup.medicines.update');
            Route::post('medicines/{medicine}/toggle-status', [MedicineController::class, 'toggleStatus'])->middleware('permission:setup.medicines.update');
            Route::delete('medicines/{medicine}', [MedicineController::class, 'destroy'])->middleware('permission:setup.medicines.delete');

            Route::get('animals', [AnimalController::class, 'index'])->middleware('permission:setup.animals.view');
            Route::post('animals', [AnimalController::class, 'store'])->middleware('permission:setup.animals.create');
            Route::get('animals/{animal}', [AnimalController::class, 'show'])->middleware('permission:setup.animals.view');
            Route::post('animals/{animal}', [AnimalController::class, 'update'])->middleware('permission:setup.animals.update');
            Route::delete('animals/{animal}', [AnimalController::class, 'destroy'])->middleware('permission:setup.animals.delete');

            Route::get('equipment', [EquipmentController::class, 'index'])->middleware('permission:setup.equipment.view');
            Route::post('equipment', [EquipmentController::class, 'store'])->middleware('permission:setup.equipment.create');
            Route::get('equipment/{equipment}', [EquipmentController::class, 'show'])->middleware('permission:setup.equipment.view');
            Route::post('equipment/{equipment}', [EquipmentController::class, 'update'])->middleware('permission:setup.equipment.update');
            Route::delete('equipment/{equipment}', [EquipmentController::class, 'destroy'])->middleware('permission:setup.equipment.delete');

            Route::get('farm-information', [FarmInformationController::class, 'index'])->middleware('permission:setup.farm-information.view');
            foreach (['house-barns', 'pen-cage-ponds'] as $kind) {
                $permission = 'setup.'.str_replace('-', '_', $kind);
                $read = $permission.'.view|setup.farm-information.view|setup.farm-information.create|setup.farm-information.update|farms.view';
                Route::get($kind, [FarmLocationController::class, 'index'])->defaults('location_kind', $kind)->middleware('permission:'.$read);
                Route::post($kind, [FarmLocationController::class, 'store'])->defaults('location_kind', $kind)->middleware('permission:'.$permission.'.create');
                Route::get($kind.'/{location}', [FarmLocationController::class, 'show'])->whereNumber('location')->defaults('location_kind', $kind)->middleware('permission:'.$read);
                Route::post($kind.'/{location}', [FarmLocationController::class, 'update'])->whereNumber('location')->defaults('location_kind', $kind)->middleware('permission:'.$permission.'.update');
                Route::post($kind.'/{location}/toggle-status', [FarmLocationController::class, 'toggleStatus'])->whereNumber('location')->defaults('location_kind', $kind)->middleware('permission:'.$permission.'.update');
                Route::delete($kind.'/{location}', [FarmLocationController::class, 'destroy'])->whereNumber('location')->defaults('location_kind', $kind)->middleware('permission:'.$permission.'.delete');
            }
            Route::post('farm-information', [FarmInformationController::class, 'store'])->middleware('permission:setup.farm-information.create');
            Route::get('farm-information/{farmInformation}', [FarmInformationController::class, 'show'])->middleware('permission:setup.farm-information.view');
            Route::post('farm-information/{farmInformation}', [FarmInformationController::class, 'update'])->middleware('permission:setup.farm-information.update');
            Route::delete('farm-information/{farmInformation}', [FarmInformationController::class, 'destroy'])->middleware('permission:setup.farm-information.delete');
            Route::get('activity-logs', [ActivityLogController::class, 'index'])->middleware('permission:setup.audit.view');
            Route::get('activity-logs/{activityLog}', [ActivityLogController::class, 'show'])->middleware('permission:setup.audit.view');
        });
        Route::prefix('inventory')->group(function (): void {
            Route::get('items', [ItemController::class, 'index'])->middleware('permission:inventory.items.view');
            Route::get('items/{item}', [ItemController::class, 'show'])->middleware('permission:inventory.items.view');
            Route::get('balances', [InventoryBalanceController::class, 'index'])->middleware('permission:inventory.balances.view');
            Route::get('ledger', [InventoryLedgerController::class, 'index'])->middleware('permission:inventory.ledger.view');

            Route::get('confirmations', [InventoryConfirmationController::class, 'index'])->middleware('permission:inventory.confirmations.view');
            Route::get('confirmations/{confirmation}', [InventoryConfirmationController::class, 'show'])->middleware('permission:inventory.confirmations.view');

            Route::get('adjustments', [OperationalInventoryAdjustmentController::class, 'index'])->middleware('permission:inventory.adjustments.view');
            Route::post('adjustments', [OperationalInventoryAdjustmentController::class, 'store'])->middleware('permission:inventory.adjustments.create');
            Route::get('adjustments/{adjustment}', [OperationalInventoryAdjustmentController::class, 'show'])->middleware('permission:inventory.adjustments.view');
            Route::post('adjustments/{adjustment}', [OperationalInventoryAdjustmentController::class, 'update'])->middleware('permission:inventory.adjustments.update');
            Route::post('adjustments/{adjustment}/submit', [OperationalInventoryAdjustmentController::class, 'submit'])->middleware('permission:inventory.adjustments.submit');
            Route::post('adjustments/{adjustment}/confirm', [OperationalInventoryAdjustmentController::class, 'confirm'])->middleware('permission:inventory.adjustments.confirm');
            Route::post('adjustments/{adjustment}/reject', [OperationalInventoryAdjustmentController::class, 'reject'])->middleware('permission:inventory.adjustments.confirm');
            Route::post('adjustments/{adjustment}/reverse', [OperationalInventoryAdjustmentController::class, 'reverse'])->middleware('permission:inventory.adjustments.reverse');
        });
        Route::prefix('farms')->group(function (): void {
            Route::get('/', [FarmController::class, 'index'])->middleware('permission:farms.view');
            Route::get('notifications', [FarmReportController::class, 'notifications'])->middleware('permission:farms.view');
            Route::post('alerts/{alert}/investigation', [FarmReportController::class, 'investigate'])->middleware('permission:farms.manage');
            Route::get('{farmInformation}/summary', [FarmReportController::class, 'summary'])->middleware('permission:farms.view');
            Route::get('{farmInformation}/timeline', [FarmReportController::class, 'timeline'])->middleware('permission:farms.view');
            Route::get('{farmInformation}/mortality', [FarmReportController::class, 'mortality'])->middleware('permission:farms.view');
            Route::get('{farmInformation}/alerts', [FarmReportController::class, 'alerts'])->middleware('permission:farms.view');
            Route::get('{farmInformation}/feeding-plans', [FarmReportController::class, 'plans'])->middleware('permission:farms.view');
            Route::post('{farmInformation}/feeding-plans', [FarmReportController::class, 'savePlan'])->middleware('permission:farms.manage');
            Route::get('{farmInformation}/settings', [FarmReportController::class, 'settings'])->middleware('permission:farms.view');
            Route::post('{farmInformation}/settings', [FarmReportController::class, 'saveSettings'])->middleware('permission:farms.manage');
            Route::post('{farmInformation}/toggle-status', [FarmReportController::class, 'toggleStatus'])->middleware('permission:farms.manage');
            Route::get('operations', [FarmOperationController::class, 'index'])->middleware('permission:farms.view');
            Route::post('operations', [FarmOperationController::class, 'store'])->middleware('permission:farms.manage');
            Route::get('operations/{operation}', [FarmOperationController::class, 'show'])->middleware('permission:farms.view');
            Route::post('operations/{operation}', [FarmOperationController::class, 'update'])->middleware('permission:farms.manage');
            Route::post('operations/{operation}/submit', [FarmOperationController::class, 'submit'])->middleware('permission:farms.manage');
            Route::post('operations/{operation}/confirm', [FarmOperationController::class, 'confirm'])->middleware('permission:farms.manage');
            Route::post('operations/{operation}/reject', [FarmOperationController::class, 'reject'])->middleware('permission:farms.manage');
            Route::post('operations/{operation}/complete-follow-up', [FarmOperationController::class, 'completeFollowUp'])->middleware('permission:farms.manage');
            Route::post('operations/{operation}/reverse', [FarmOperationController::class, 'reverse'])->middleware('permission:farms.manage');
            Route::get('feedings', [FeedingController::class, 'index'])->middleware('permission:farms.view');
            Route::post('feedings', [FeedingController::class, 'store'])->middleware('permission:farms.manage');
            Route::get('feedings/{feeding}', [FeedingController::class, 'show'])->middleware('permission:farms.view');
            Route::post('feedings/{feeding}', [FeedingController::class, 'update'])->middleware('permission:farms.manage');
            Route::post('feedings/{feeding}/submit', [FeedingController::class, 'submit'])->middleware('permission:farms.manage');
            Route::post('feedings/{feeding}/confirm', [FeedingController::class, 'confirm'])->middleware('permission:farms.manage');
            Route::post('feedings/{feeding}/reverse', [FeedingController::class, 'reverse'])->middleware('permission:farms.manage');
            Route::post('feedings/{feeding}/reject', [FeedingController::class, 'reject'])->middleware('permission:farms.manage');
            Route::get('{farmInformation}', [FarmController::class, 'show'])->middleware('permission:farms.view');
            Route::get('{farmInformation}/animal-view-summary', [FarmController::class, 'animalViewSummary'])->middleware('permission:farms.view');
            Route::get('{farmInformation}/animals', [FarmController::class, 'animals'])->middleware('permission:farms.view');
            Route::get('{farmInformation}/animals/{animalBalance}', [FarmController::class, 'animal'])->middleware('permission:farms.view');
        });

        Route::prefix('financial')->middleware(FinancialSecurityAudit::class)->group(function (): void {

            Route::get('customer-receivables', [CustomerReceivableController::class, 'index'])->middleware('permission:financial.receivables.view');
            Route::get('customer-receivables/{customer}', [CustomerReceivableController::class, 'receivables'])->middleware('permission:financial.receivables.view');
            Route::get('customer-receivables/{customer}/open-invoices', [CustomerReceivableController::class, 'outstandingReceivableInvoices'])->middleware('permission:financial.receivables.view');
            Route::post('customer-receivables/{customer}/settlements', [CustomerReceivableController::class, 'settleReceivableInvoice'])->middleware('permission:financial.receivables.settle');
            Route::post('customer-receivables/{customer}/settlements/{settlement}/reverse', [CustomerReceivableController::class, 'reverseSettlement'])->middleware('permission:financial.receivables.reverse');
            Route::post('customer-receivables/{customer}/adjustments', [CustomerReceivableController::class, 'adjustReceivable'])->middleware('permission:financial.receivables.adjust');

            Route::get('supplier-payables', [SupplierPayableController::class, 'index'])->middleware('permission:financial.payables.view');
            Route::get('supplier-payables/{supplier}', [SupplierPayableController::class, 'payables'])->middleware('permission:financial.payables.view');
            Route::get('supplier-payables/{supplier}/open-invoices', [SupplierPayableController::class, 'outstandingPayableInvoices'])->middleware('permission:financial.payables.view');
            Route::post('supplier-payables/{supplier}/settlements', [SupplierPayableController::class, 'settlePayableInvoice'])->middleware('permission:financial.payables.settle');
            Route::post('supplier-payables/{supplier}/settlements/{settlement}/reverse', [SupplierPayableController::class, 'reverseSettlement'])->middleware('permission:financial.payables.reverse');
            Route::post('supplier-payables/{supplier}/adjustments', [SupplierPayableController::class, 'adjustPayable'])->middleware('permission:financial.payables.adjust');

            Route::post('cashbook-ledger-entries/{entry}/classify', [FinancialIntegrityController::class, 'classify'])->middleware('permission:financial.reports.classify');
            Route::get('cashbook-transfers', [CashbookTransferController::class, 'index'])->middleware('permission:financial.transfers.view');
            Route::post('cashbook-transfers', [CashbookTransferController::class, 'store'])->middleware('permission:financial.transfers.create');
            Route::post('cashbook-transfers/{transfer}/confirm', [CashbookTransferController::class, 'confirm'])->middleware('permission:financial.transfers.confirm');
            Route::post('cashbook-transfers/{transfer}/reverse', [CashbookTransferController::class, 'reverse'])->middleware('permission:financial.transfers.reverse');
            Route::post('cashbook-transfers/{transfer}/cancel', [CashbookTransferController::class, 'cancel'])->middleware('permission:financial.transfers.create');
            Route::get('staff-advances/{staffAdvance}/payroll-recoveries', [PayrollRecoveryController::class, 'index'])->middleware('permission:financial.advances.view');
            Route::post('staff-advances/{staffAdvance}/payroll-recoveries', [PayrollRecoveryController::class, 'store'])->middleware('permission:financial.payroll-recoveries.create');
            Route::post('payroll-recoveries/{recovery}/confirm', [PayrollRecoveryController::class, 'confirm'])->middleware('permission:financial.payroll-recoveries.confirm');
            Route::post('payroll-recoveries/{recovery}/reverse', [PayrollRecoveryController::class, 'reverse'])->middleware('permission:financial.payroll-recoveries.reverse');
            Route::post('payroll-recoveries/{recovery}/cancel', [PayrollRecoveryController::class, 'cancel'])->middleware('permission:financial.payroll-recoveries.create');
            Route::get('branch-settings/{branch}', [FinancialControlController::class, 'settings'])->middleware('permission:financial.controls.view');
            Route::post('branch-settings/{branch}', [FinancialControlController::class, 'configure'])->middleware('permission:financial.controls.manage');
            Route::get('posting-limits/{branch}', [FinancialControlController::class, 'limits'])->middleware('permission:financial.controls.view');
            Route::post('posting-limits/{branch}', [FinancialControlController::class, 'setLimit'])->middleware('permission:financial.controls.manage');
            Route::get('periods', [FinancialControlController::class, 'periods'])->middleware('permission:financial.controls.view');
            Route::post('periods', [FinancialControlController::class, 'createPeriod'])->middleware('permission:financial.controls.manage');
            Route::post('periods/{period}/close', [FinancialControlController::class, 'close'])->middleware('permission:financial.periods.close');
            Route::post('periods/{period}/reopen', [FinancialControlController::class, 'reopen'])->middleware('permission:financial.periods.reopen');
            Route::get('reconciliation', [FinancialIntegrityController::class, 'reconcile'])->middleware('permission:financial.reconciliation.view');
            Route::get('reports/cash-result', [FinancialIntegrityController::class, 'cashResult'])->middleware('permission:financial.reports.view');
            Route::get('reports/cash-result/export', [FinancialIntegrityController::class, 'export'])->middleware(['permission:financial.reports.export', 'permission:financial.reports.detail']);
            Route::get('staff-advance-balances', [StaffAdvanceController::class, 'balances'])->middleware('permission:financial.advances.view');
            Route::get('staff-advance-history/{staff}', [StaffAdvanceController::class, 'history'])->middleware('permission:financial.advances.view');
            Route::get('staff-advances', [StaffAdvanceController::class, 'index'])->middleware('permission:financial.advances.view');
            Route::post('staff-advances', [StaffAdvanceController::class, 'store'])->middleware('permission:financial.advances.create');
            Route::get('staff-advances/{staffAdvance}', [StaffAdvanceController::class, 'show'])->middleware('permission:financial.advances.view');
            Route::post('staff-advances/{staffAdvance}', [StaffAdvanceController::class, 'update'])->middleware('permission:financial.advances.update');
            Route::post('staff-advances/{staffAdvance}/confirm', [StaffAdvanceController::class, 'confirm'])->middleware('permission:financial.advances.confirm');
            Route::post('staff-advances/{staffAdvance}/reverse', [StaffAdvanceController::class, 'reverse'])->middleware('permission:financial.advances.reverse');
            Route::get('staff-advances/{staffAdvance}/repayments', [StaffAdvanceController::class, 'repayments'])->middleware('permission:financial.advances.view');
            Route::post('staff-advances/{staffAdvance}/repayments', [StaffAdvanceController::class, 'storeRepayment'])->middleware('permission:financial.advance-repayments.create');
            Route::get('staff-advance-repayments/{repayment}', [StaffAdvanceRepaymentController::class, 'show'])->middleware('permission:financial.advances.view');
            Route::post('staff-advance-repayments/{repayment}', [StaffAdvanceRepaymentController::class, 'update'])->middleware('permission:financial.advance-repayments.update');
            Route::post('staff-advance-repayments/{repayment}/confirm', [StaffAdvanceRepaymentController::class, 'confirm'])->middleware('permission:financial.advance-repayments.confirm');
            Route::post('staff-advance-repayments/{repayment}/reverse', [StaffAdvanceRepaymentController::class, 'reverse'])->middleware('permission:financial.advance-repayments.reverse');
            Route::post('staff-advance-repayments/{repayment}/cancel', [StaffAdvanceRepaymentController::class, 'cancel'])->middleware('permission:financial.advance-repayments.cancel');

            Route::get('asset-categories', [AssetCategoryController::class, 'index'])->middleware('permission:financial.asset-categories.view');
            Route::post('asset-categories', [AssetCategoryController::class, 'store'])->middleware('permission:financial.asset-categories.create');
            Route::get('asset-categories/{assetCategory}', [AssetCategoryController::class, 'show'])->middleware('permission:financial.asset-categories.view');
            Route::post('asset-categories/{assetCategory}', [AssetCategoryController::class, 'update'])->middleware('permission:financial.asset-categories.update');
            Route::post('asset-categories/{assetCategory}/toggle-status', [AssetCategoryController::class, 'setStatus'])->middleware('permission:financial.asset-categories.update');

            Route::get('depreciations', [DepreciationController::class, 'index'])->middleware('permission:financial.depreciations.view');
            Route::post('depreciations', [DepreciationController::class, 'store'])->middleware('permission:financial.depreciations.create');
            Route::get('depreciations/{depreciation}', [DepreciationController::class, 'show'])->middleware('permission:financial.depreciations.view');
            Route::post('depreciations/{depreciation}', [DepreciationController::class, 'update'])->middleware('permission:financial.depreciations.update');
            Route::post('depreciations/{depreciation}/activate', [DepreciationController::class, 'activate'])->middleware('permission:financial.depreciations.activate');
            Route::post('depreciations/{depreciation}/cancel', [DepreciationController::class, 'cancel'])->middleware('permission:financial.depreciations.cancel');
            Route::get('depreciations/{depreciation}/schedule', [DepreciationController::class, 'schedule'])->middleware('permission:financial.depreciations.view');
            Route::post('depreciation-schedule-lines/{line}/post', [DepreciationController::class, 'postLine'])->middleware('permission:financial.depreciations.post');
            Route::post('depreciation-schedule-lines/{line}/reverse', [DepreciationController::class, 'reverseLine'])->middleware('permission:financial.depreciations.reverse');

            Route::get('cash-ledger-categories', [CashLedgerCategoryController::class, 'index'])->middleware('permission:financial.categories.view');
            Route::post('cash-ledger-categories', [CashLedgerCategoryController::class, 'store'])->middleware('permission:financial.categories.create');
            Route::get('cash-ledger-categories/{category}', [CashLedgerCategoryController::class, 'show'])->middleware('permission:financial.categories.view');
            Route::post('cash-ledger-categories/{category}', [CashLedgerCategoryController::class, 'update'])->middleware('permission:financial.categories.update');
            Route::post('cash-ledger-categories/{category}/toggle-status', [CashLedgerCategoryController::class, 'setStatus'])->middleware('permission:financial.categories.update');

            Route::get('cashbooks', [CashbookController::class, 'index'])->middleware('permission:financial.cashbooks.view');
            Route::post('cashbooks', [CashbookController::class, 'store'])->middleware('permission:financial.cashbooks.create');
            Route::get('cashbooks/{cashbook}', [CashbookController::class, 'show'])->middleware('permission:financial.cashbooks.view');
            Route::post('cashbooks/{cashbook}', [CashbookController::class, 'update'])->middleware('permission:financial.cashbooks.update');
            Route::post('cashbooks/{cashbook}/deactivate', [CashbookController::class, 'deactivate'])->middleware('permission:financial.cashbooks.deactivate');
            Route::get('cashbooks/{cashbook}/ledger', [CashbookController::class, 'ledger'])->middleware('permission:financial.transactions.view');
            Route::get('cashbooks/{cashbook}/daily-summary', [CashbookController::class, 'dailySummary'])->middleware('permission:financial.reports.view');

            Route::get('cashbook-transactions', [CashbookTransactionController::class, 'index'])->middleware('permission:financial.transactions.view');
            Route::post('cashbook-transactions', [CashbookTransactionController::class, 'store'])->middleware(['permission:financial.transactions.create', 'permission:financial.transactions.confirm']);
            Route::get('cashbook-transactions/{transaction}', [CashbookTransactionController::class, 'show'])->middleware('permission:financial.transactions.view');
            Route::post('cashbook-transactions/{transaction}', [CashbookTransactionController::class, 'update'])->middleware('permission:financial.transactions.update');
            Route::post('cashbook-transactions/{transaction}/confirm', [CashbookTransactionController::class, 'confirm'])->middleware('permission:financial.transactions.confirm');
            Route::post('cashbook-transactions/{transaction}/cancel', [CashbookTransactionController::class, 'cancel'])->middleware('permission:financial.transactions.cancel');
            Route::post('cashbook-transactions/{transaction}/reverse', [CashbookTransactionController::class, 'reverse'])->middleware('permission:financial.transactions.reverse');
            Route::get('cashbook-reports/consolidated', [CashbookReportController::class, 'consolidated'])->middleware('permission:financial.reports.view');
            Route::get('cashbook-reports/categories', [CashbookReportController::class, 'categories'])->middleware('permission:financial.reports.view');
        });
        Route::prefix('purchasing')->middleware(FinancialSecurityAudit::class)->group(function (): void {
            Route::get('invoices/{invoice}/payments', [PurchasePaymentController::class, 'index'])->middleware('permission:purchasing.payments.view');
            Route::post('invoices/{invoice}/payments', [PurchasePaymentController::class, 'store'])->middleware('permission:purchasing.payments.create');
            Route::post('payments/{payment}/confirm', [PurchasePaymentController::class, 'confirm'])->middleware('permission:purchasing.payments.confirm');
            Route::post('payments/{payment}/reverse', [PurchasePaymentController::class, 'reverse'])->middleware('permission:purchasing.payments.reverse');
            Route::post('payments/{payment}/cancel', [PurchasePaymentController::class, 'cancel'])->middleware('permission:purchasing.payments.create');
            Route::get('invoices', [PurchaseInvoiceController::class, 'index'])->middleware('permission:purchasing.invoices.view');
            Route::post('invoices', [PurchaseInvoiceController::class, 'store'])->middleware('permission:purchasing.invoices.create');
            Route::get('invoices/{invoice}', [PurchaseInvoiceController::class, 'show'])->middleware('permission:purchasing.invoices.view');
            Route::post('invoices/{invoice}', [PurchaseInvoiceController::class, 'update'])->middleware('permission:purchasing.invoices.update');
            Route::post('invoices/{invoice}/confirm', [PurchaseInvoiceController::class, 'confirm'])->middleware('permission:purchasing.invoices.confirm');
            Route::post('invoices/{invoice}/cancel', [PurchaseInvoiceController::class, 'cancel'])->middleware('permission:purchasing.invoices.cancel');

            Route::get('receipts', [PurchaseReceiptController::class, 'index'])->middleware('permission:purchasing.receipts.view');
            Route::post('receipts', [PurchaseReceiptController::class, 'store'])->middleware('permission:purchasing.receipts.create');
            Route::get('receipts/{receipt}', [PurchaseReceiptController::class, 'show'])->middleware('permission:purchasing.receipts.view');
            Route::post('receipts/{receipt}', [PurchaseReceiptController::class, 'update'])->middleware('permission:purchasing.receipts.update');
            Route::post('receipts/{receipt}/confirm', [PurchaseReceiptController::class, 'confirm'])->middleware('permission:purchasing.receipts.confirm');
        });
    });
});
