<?php

namespace Tests\Feature\Financial;

use App\Models\User;
use App\Modules\Financial\Models\AssetCategory;
use App\Modules\Financial\Models\CashbookTransaction;
use App\Modules\Financial\Models\CashLedgerCategory;
use App\Modules\Financial\Models\DepreciationScheduleLine;
use App\Modules\Financial\Models\FinancialBranchSetting;
use App\Modules\Financial\Models\FinancialPeriod;
use App\Modules\Financial\Models\FinancialPostingLimit;
use App\Modules\Financial\Services\CashbookService;
use App\Modules\Financial\Services\CashbookTransactionService;
use App\Modules\Financial\Services\DepreciationService;
use App\Modules\Financial\Services\FinancialControlService;
use App\Modules\Financial\Services\StaffAdvanceLedgerService;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Setup\Models\Branch;
use App\Modules\Setup\Models\Staff;
use App\Modules\Setup\Models\Supplier;
use Carbon\CarbonImmutable;
use Database\Seeders\Demo\DemoFinancialControlPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class FinancialIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private array $s;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 10, 9)->setTime(12, 0));
        $permissions = array_merge(DemoFinancialControlPermissionsSeeder::PERMISSIONS, [
            'financial.transactions.view', 'financial.transactions.create', 'financial.transactions.confirm', 'financial.transactions.reverse',
            'financial.reports.view', 'financial.advances.view', 'financial.advances.create', 'financial.advances.confirm', 'financial.advances.reverse',
            'financial.advance-repayments.create', 'financial.advance-repayments.confirm', 'financial.advance-repayments.reverse',
            'financial.categories.update', 'financial.cashbooks.create', 'financial.depreciations.create', 'financial.depreciations.activate',
            'financial.depreciations.post', 'financial.depreciations.reverse', 'purchasing.invoices.update', 'purchasing.invoices.cancel',
            'purchasing.invoices.create', 'purchasing.invoices.view',
            'purchasing.invoices.confirm', 'purchasing.payments.create', 'purchasing.payments.reverse',
        ]);
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $user = User::factory()->create(['account_status' => 'active']);
        $user->givePermissionTo($permissions);
        Sanctum::actingAs($user);
        $branch = Branch::query()->create(['code' => 'FIN', 'name' => 'Finance branch', 'status' => 'active']);
        $user->branches()->attach($branch->id);
        $out = CashLedgerCategory::query()->create(['name' => 'Purchases', 'normalized_name' => 'purchases', 'direction' => 'out', 'report_treatment' => 'expense', 'status' => 'active']);
        $in = CashLedgerCategory::query()->create(['name' => 'Receipts', 'normalized_name' => 'receipts', 'direction' => 'in', 'report_treatment' => 'income', 'reversal_category_id' => $out->id, 'status' => 'active']);
        $out->update(['reversal_category_id' => $in->id]);
        $period = app(FinancialControlService::class)->createPeriod(['branch_id' => $branch->id, 'name' => '2026', 'from_date' => '2026-01-01', 'to_date' => '2026-10-09'], $user);
        app(FinancialControlService::class)->configure($branch->id, ['default_currency' => 'MMK', 'enabled_currencies' => ['MMK'], 'timezone' => 'Asia/Yangon', 'require_open_period' => true, 'require_approval_limit' => true], $user);
        $limit = app(FinancialControlService::class)->setLimit($branch->id, ['user_id' => $user->id, 'currency_code' => 'MMK', 'maximum_amount' => '1000.00', 'allow_self_approval' => true], $user);
        $book = app(CashbookService::class)->create(['branch_id' => $branch->id, 'name' => 'Finance cash', 'type' => 'cash', 'currency_code' => 'MMK', 'opening_balance' => '1000.00', 'effective_date' => '2026-01-01'], $user);
        $this->s = compact('user', 'branch', 'book', 'in', 'out', 'period', 'limit');
    }

    private function draft(string $amount = '10.00', string $direction = 'in', array $extra = []): int
    {
        return app(CashbookTransactionService::class)->createDraft(array_merge([
            'cashbook_id' => $this->s['book']->id, 'category_id' => $this->s[$direction]->id, 'direction' => $direction,
            'amount' => $amount, 'business_date' => '2026-10-09', 'description' => 'Finance test',
            'idempotency_key' => (string) Str::ulid(),
        ], $extra), $this->s['user'])->id;
    }

    private function confirm(int $id)
    {
        return $this->postJson('/api/v1/financial/cashbook-transactions/'.$id.'/confirm');
    }

    public function test_direct_cashbook_transaction_is_posted_once_on_creation(): void
    {
        $url = '/api/v1/financial/cashbook-transactions';
        $body = ['cashbook_id' => $this->s['book']->id, 'category_id' => $this->s['in']->id,
            'direction' => 'in', 'amount' => '25.00', 'business_date' => '2026-10-09',
            'description' => 'Direct receipt', 'idempotency_key' => 'direct-receipt'];
        $id = $this->postJson($url, $body)->assertSuccessful()->assertJsonPath('data.status', 'confirmed')->json('data.id');
        $this->postJson($url, $body)->assertSuccessful()->assertJsonPath('data.id', $id);
        $this->assertDatabaseCount('cashbook_transactions', 1);
        $this->assertDatabaseCount('cashbook_ledger_entries', 2);
        $this->postJson($url, array_merge($body, ['amount' => '1001.00', 'idempotency_key' => 'over-limit']))
            ->assertUnprocessable()->assertJsonValidationErrors('approval');
        $this->assertDatabaseMissing('cashbook_transactions', ['idempotency_key' => 'over-limit']);
    }

    public function test_cashbook_transactions_list_oldest_first_with_id_tiebreaker(): void
    {
        $newest = $this->draft('10.00');
        $oldest = $this->draft('20.00', 'in', ['business_date' => '2026-10-08']);
        $sameDate = $this->draft('30.00');
        $url = '/api/v1/financial/cashbook-transactions?per_page=2';
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.id', $oldest)->assertJsonPath('data.1.id', $newest);
        $this->getJson($url.'&page=2')->assertOk()->assertJsonPath('data.0.id', $sameDate);
    }

    public function test_exact_cash_posting_reversal_and_classification_snapshots_reconcile(): void
    {
        $id = $this->draft('0.10');
        $this->confirm($id)->assertOk();
        $this->confirm($id)->assertOk();
        $this->assertDatabaseCount('cashbook_ledger_entries', 2);
        $this->postJson('/api/v1/financial/cash-ledger-categories/'.$this->s['in']->id, ['report_treatment' => 'excluded'])->assertOk();
        $this->getJson('/api/v1/financial/reports/cash-result?from_date=2026-10-09&to_date=2026-10-09')->assertOk()
            ->assertJsonPath('data.currencies.0.income', '0.10')->assertJsonPath('data.currencies.0.net_cash_result', '0.10');
        $this->postJson('/api/v1/financial/cashbook-transactions/'.$id.'/reverse', ['reason' => 'Correct receipt'])->assertCreated();
        $this->getJson('/api/v1/financial/reports/cash-result')->assertOk()->assertJsonPath('data.currencies.0.income', '0.00');
        $this->getJson('/api/v1/financial/reconciliation')->assertOk()->assertJsonPath('data.passed', true);
        $this->assertSame('1000.00', $this->s['book']->entries()->orderByDesc('id')->value('running_balance'));
    }

    public function test_period_close_blocks_manual_module_opening_and_reversal_posting_until_audited_reopen(): void
    {
        $id = $this->draft();
        $url = '/api/v1/financial/periods/'.$this->s['period']->id;
        $this->postJson($url.'/close', ['reason' => 'Month end'])->assertUnprocessable();
        $this->confirm($id)->assertOk();
        $this->postJson($url.'/close', ['reason' => 'Month end'])->assertOk()->assertJsonPath('data.state', 'closed');
        $blocked = $this->draft('5.00');
        $this->confirm($blocked)->assertUnprocessable()->assertJsonValidationErrors('business_date');
        $this->postJson('/api/v1/financial/cashbook-transactions/'.$id.'/reverse', ['reason' => 'Correct receipt'])->assertUnprocessable();
        $this->postJson('/api/v1/financial/cashbooks', ['branch_id' => $this->s['branch']->id, 'name' => 'Closed opening', 'type' => 'cash', 'opening_balance' => '0', 'effective_date' => '2026-10-09'])->assertUnprocessable();
        $this->assertDatabaseCount('cashbook_ledger_entries', 2);
        $this->postJson($url.'/reopen', [])->assertUnprocessable();
        $this->postJson($url.'/reopen', ['reason' => 'Authorized correction'])->assertOk();
        $this->confirm($blocked)->assertOk();
        $this->assertDatabaseHas('activity_log', ['description' => 'period_reopened']);
    }

    public function test_approval_limits_separate_creator_and_confirmer_and_fail_closed_when_missing(): void
    {
        $this->s['limit']->update(['allow_self_approval' => false, 'maximum_amount' => '20.00']);
        $id = $this->draft('10.00');
        $this->confirm($id)->assertUnprocessable()->assertJsonValidationErrors('approval');
        $other = User::factory()->create(['account_status' => 'active']);
        $other->givePermissionTo('financial.transactions.confirm');
        $other->branches()->attach($this->s['branch']->id);
        Sanctum::actingAs($other);
        $this->confirm($id)->assertUnprocessable()->assertJsonValidationErrors('approval');
        app(FinancialControlService::class)->setLimit($this->s['branch']->id, ['user_id' => $other->id, 'currency_code' => 'MMK', 'maximum_amount' => '5.00', 'allow_self_approval' => false], $this->s['user']);
        $this->confirm($id)->assertUnprocessable();
        FinancialPostingLimit::query()->where('user_id', $other->id)->update(['maximum_amount' => '20.00']);
        $this->confirm($id)->assertOk();
        $this->assertDatabaseHas('cashbook_transactions', ['id' => $id, 'created_by_id' => $this->s['user']->id, 'confirmed_by_id' => $other->id]);
    }

    public function test_reconciliation_identifies_corruption_and_blocks_posting_and_close_without_overwriting(): void
    {
        $id = $this->draft();
        $this->confirm($id)->assertOk();
        DB::table('cashbook_ledger_entries')->where('cashbook_transaction_id', $id)->update(['running_balance' => '999.00']);
        $this->getJson('/api/v1/financial/reconciliation')->assertOk()->assertJsonPath('data.passed', false);
        $next = $this->draft('1.00');
        $this->confirm($next)->assertUnprocessable()->assertJsonValidationErrors('reconciliation');
        $this->assertDatabaseHas('cashbook_ledger_entries', ['cashbook_transaction_id' => $id, 'running_balance' => '999.00']);
        $this->assertDatabaseMissing('cashbook_ledger_entries', ['cashbook_transaction_id' => $next]);
    }

    public function test_only_mmk_is_accepted_and_unclassified_cash_does_not_produce_a_final_net(): void
    {
        $this->postJson('/api/v1/financial/cashbooks', ['branch_id' => $this->s['branch']->id, 'name' => 'USD', 'type' => 'bank', 'currency_code' => 'USD', 'effective_date' => '2026-10-09'])->assertUnprocessable()->assertJsonValidationErrors('currency_code');
        $this->s['in']->update(['report_treatment' => 'unclassified']);
        $this->confirm($this->draft('12.34'))->assertOk();
        $this->s['in']->update(['report_treatment' => 'income']);
        $this->confirm($this->draft('1.23'))->assertOk();
        $this->getJson('/api/v1/financial/reports/cash-result')->assertOk()->assertJsonPath('data.is_complete', false)
            ->assertJsonPath('data.currencies.0.currency_code', 'MMK')->assertJsonPath('data.currencies.0.income', '1.23')
            ->assertJsonPath('data.currencies.0.unclassified_in', '12.34')->assertJsonPath('data.currencies.0.net_cash_result', null);
    }

    public function test_scope_and_action_permissions_protect_controls_and_detail_exports(): void
    {
        $foreign = Branch::query()->create(['code' => 'FOREIGN', 'name' => 'Other branch', 'status' => 'active']);
        $this->getJson('/api/v1/financial/branch-settings/'.$foreign->id)->assertForbidden();
        $this->assertDatabaseHas('activity_log', ['description' => 'financial_access_denied']);
        $this->getJson('/api/v1/financial/reconciliation?branch_id='.$foreign->id)->assertForbidden();
        $this->s['user']->revokePermissionTo('financial.reports.detail');
        $this->getJson('/api/v1/financial/reports/cash-result/export')->assertForbidden();
        $this->s['user']->revokePermissionTo('financial.periods.reopen');
        $this->postJson('/api/v1/financial/periods/'.$this->s['period']->id.'/reopen', ['reason' => 'Unauthorized correction'])->assertForbidden();
    }

    public function test_purchase_confirmation_posts_cash_and_records_only_the_unpaid_payable(): void
    {
        $body = $this->purchaseWithInitialPayment('40.00');
        $response = $this->postJson('/api/v1/purchasing/invoices', $body)->assertCreated()
            ->assertJsonPath('data.status', 'open')->assertJsonPath('data.pending_paid_amount', '40.00')
            ->assertJsonPath('data.payments.0.state', 'draft');
        $id = $response->json('data.id');
        $this->assertDatabaseCount('cashbook_transactions', 0);
        $this->assertDatabaseCount('supplier_payable_entries', 0);
        $url = '/api/v1/purchasing/invoices/'.$id.'/confirm';
        $this->postJson($url, ['cashbook_id' => $this->s['book']->id])->assertOk()
            ->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.posted_paid_amount', '40.00')
            ->assertJsonPath('data.outstanding_amount', '60.00')->assertJsonPath('data.payments.0.state', 'confirmed');
        $this->postJson($url, ['cashbook_id' => $this->s['book']->id])->assertOk();
        $this->assertDatabaseCount('cashbook_transactions', 1);
        $this->assertDatabaseHas('cashbook_ledger_entries', ['direction' => 'out', 'amount' => '40.00', 'running_balance' => '960.00']);
        $this->assertDatabaseHas('supplier_payable_entries', ['entry_type' => 'invoice_payable', 'amount' => '60.00', 'reference' => $response->json('data.invoice_number')]);
        $this->postJson('/api/v1/purchasing/invoices/'.$id, $body)->assertUnprocessable();
    }

    public function test_zero_paid_purchase_confirms_without_cash_outflow(): void
    {
        $body = $this->purchaseWithInitialPayment('0');
        $response = $this->postJson('/api/v1/purchasing/invoices', $body)->assertCreated()
            ->assertJsonPath('data.status', 'open')->assertJsonPath('data.paid_amount', '0.00');
        $id = $response->json('data.id');
        $this->postJson('/api/v1/purchasing/invoices/'.$id.'/confirm', ['cashbook_id' => $this->s['book']->id])
            ->assertOk()->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.outstanding_amount', '100.00');
        $this->assertDatabaseCount('cashbook_transactions', 0);
        $this->assertDatabaseHas('supplier_payable_entries', ['entry_type' => 'invoice_payable', 'amount' => '100.00']);
        $url = '/api/v1/purchasing/invoices/'.$id.'/payments';
        $payment = ['cashbook_id' => $this->s['book']->id, 'amount' => '30.00', 'idempotency_key' => 'settle-1'];
        $paid = $this->postJson($url, $payment)->assertCreated()->assertJsonPath('data.state', 'confirmed')->assertJsonPath('data.cashbook_id', $this->s['book']->id)->json('data.id');
        $this->postJson($url, $payment)->assertCreated()->assertJsonPath('data.id', $paid);
        $this->assertDatabaseCount('cashbook_transactions', 1);
        $this->getJson('/api/v1/purchasing/invoices/'.$id)->assertOk()->assertJsonPath('data.paid_amount', '30.00')->assertJsonPath('data.outstanding_amount', '70.00');
        $this->postJson($url, ['amount' => '71.00', 'idempotency_key' => 'overpay'])->assertUnprocessable();
        $other = app(CashbookService::class)->create(['branch_id' => $this->s['branch']->id, 'name' => 'Other', 'type' => 'cash', 'currency_code' => 'MMK', 'opening_balance' => 0, 'effective_date' => '2026-01-01'], $this->s['user']);
        $other->update(['status' => 'inactive']);
        $this->postJson($url, ['cashbook_id' => $other->id, 'amount' => 1, 'idempotency_key' => 'wrong-book'])->assertUnprocessable()->assertJsonValidationErrors('cashbook_id');
        $entries = \App\Modules\Setup\Models\SupplierPayableEntry::get();
        $this->assertSame(7000, $entries->sum(fn ($entry) => \App\Modules\Financial\Support\Money::minor($entry->amount)));
        Permission::findOrCreate('financial.payables.view', 'web');
        $this->s['user']->givePermissionTo('financial.payables.view');
        $this->getJson('/api/v1/financial/supplier-payables/'.$body['supplier_id'])->assertOk()->assertJsonPath('data.balances.0.outstanding_amount', '70.00');
        $this->getJson('/api/v1/financial/reconciliation')->assertOk()->assertJsonPath('data.passed', true);
    }

    public function test_purchase_cash_failure_and_invalid_payment_roll_back_all_records(): void
    {
        $body = $this->purchaseWithInitialPayment();
        foreach ([['cashbook_id' => $this->s['book']->id], ['paid_amount' => -1], ['paid_amount' => 101], ['paid_amount' => '1.001']] as $bad) {
            $this->postJson('/api/v1/purchasing/invoices', array_replace($body, $bad))->assertUnprocessable();
        }
        $id = $this->postJson('/api/v1/purchasing/invoices', $body)->assertCreated()->json('data.id');
        $url = '/api/v1/purchasing/invoices/'.$id.'/confirm';
        FinancialPeriod::whereKey($this->s['period']->id)->update(['state' => 'closed']);
        $this->postJson($url, ['cashbook_id' => $this->s['book']->id])->assertUnprocessable();
        FinancialPeriod::whereKey($this->s['period']->id)->update(['state' => 'open']);
        FinancialPostingLimit::whereKey($this->s['limit']->id)->update(['maximum_amount' => 10]);
        $this->postJson($url, ['cashbook_id' => $this->s['book']->id])->assertUnprocessable();
        $this->assertDatabaseHas('purchase_invoices', ['id' => $id, 'status' => 'open']);
        $this->assertDatabaseHas('purchase_payments', ['purchase_invoice_id' => $id, 'state' => 'draft', 'cashbook_id' => null]);
        $this->assertDatabaseCount('supplier_payable_entries', 0);
        $this->assertDatabaseCount('cashbook_transactions', 0);
        $this->assertDatabaseCount('cashbook_ledger_entries', 1);
    }

    public function test_fully_paid_purchase_has_no_payable_until_reversal_and_cancellation_clears_it(): void
    {
        $body = $this->purchaseWithInitialPayment('100');
        $response = $this->postJson('/api/v1/purchasing/invoices', $body)->assertCreated();
        $this->assertDatabaseCount('supplier_payable_entries', 0);
        $id = $response->json('data.id');
        $confirmed = $this->postJson('/api/v1/purchasing/invoices/'.$id.'/confirm', ['cashbook_id' => $this->s['book']->id])
            ->assertOk()->assertJsonPath('data.outstanding_amount', '0.00');
        $payment = $confirmed->json('data.payments.0.id');
        $this->postJson('/api/v1/purchasing/payments/'.$payment.'/reverse', ['reason' => 'Correction'])->assertOk();
        $this->getJson('/api/v1/purchasing/invoices/'.$id)->assertOk()->assertJsonPath('data.outstanding_amount', '100.00');
        $this->postJson('/api/v1/purchasing/invoices/'.$id.'/cancel', ['reason' => 'Correction'])->assertOk();
        $this->assertSame(0, \App\Modules\Setup\Models\SupplierPayableEntry::get()->sum(fn ($e) => \App\Modules\Financial\Support\Money::minor($e->amount)));
    }

    private function purchaseWithInitialPayment(string $amount = '40.00'): array
    {
        $supplier = Supplier::create(['code' => 'INLINE-SUP', 'name' => 'Inline supplier', 'type' => 'business', 'phone_number' => '123', 'status' => 'active']);
        $equipment = \App\Modules\Setup\Models\Equipment::create(['code' => 'INLINE-EQ', 'name' => 'Inline item', 'category' => 'farm']);
        $item = app(\App\Modules\Inventory\Services\ItemRegistryService::class)->syncFromMaster($equipment);

        return ['invoice_date' => '2026-10-09', 'supplier_id' => $supplier->id, 'branch_id' => $this->s['branch']->id,
            'currency_code' => 'MMK', 'paid_amount' => $amount,
            'lines' => [['category' => 'equipment', 'item_id' => $item->id, 'quantity' => 2, 'unit_price' => 50]]];
    }

    public function test_payroll_recovery_reduces_loan_without_cash_and_requires_evidence_verification(): void
    {
        $staff = Staff::query()->create(['staff_code' => 'ST-FIN', 'normalized_staff_code' => 'st-fin', 'name' => 'Staff', 'branch_id' => $this->s['branch']->id, 'employment_status' => 'employed', 'status' => 'active']);
        $advanceId = $this->postJson('/api/v1/financial/staff-advances', ['staff_id' => $staff->id, 'principal_amount' => '100', 'cashbook_id' => $this->s['book']->id, 'category_id' => $this->s['out']->id, 'business_date' => '2026-10-09', 'description' => 'Staff loan', 'idempotency_key' => 'loan-1'])->assertOk()->json('data.id');
        $this->postJson('/api/v1/financial/staff-advances/'.$advanceId.'/confirm')->assertOk();
        $url = '/api/v1/financial/staff-advances/'.$advanceId.'/payroll-recoveries';
        $payload = ['amount' => '30.00', 'business_date' => '2026-10-09', 'payroll_reference' => 'PAYROLL-OCT-STAFF-1', 'evidence_reference' => 'approved-payroll/2026-10/staff-1', 'description' => 'Salary deduction', 'idempotency_key' => 'payroll-1'];
        $id = $this->postJson($url, $payload)->assertCreated()->json('data.id');
        $this->postJson('/api/v1/financial/payroll-recoveries/'.$id.'/confirm', [])->assertUnprocessable();
        $this->postJson('/api/v1/financial/payroll-recoveries/'.$id.'/confirm', ['verification_note' => 'Matched approved payslip deduction'])->assertOk();
        $this->postJson('/api/v1/financial/payroll-recoveries/'.$id.'/confirm', ['verification_note' => 'Matched approved payslip deduction'])->assertOk();
        $this->assertSame(7000, app(StaffAdvanceLedgerService::class)->loanBalanceMinor($advanceId));
        $this->assertDatabaseCount('cashbook_transactions', 1);
        $this->assertDatabaseHas('staff_advance_ledger_entries', ['payroll_recovery_id' => $id, 'cashbook_transaction_id' => null, 'entry_type' => 'payroll_recovery']);
        $this->postJson($url, array_merge($payload, ['amount' => '71.00', 'idempotency_key' => 'payroll-2', 'payroll_reference' => 'PAYROLL-NOV-STAFF-1']))->assertUnprocessable();
        $this->postJson('/api/v1/financial/staff-advances/'.$advanceId.'/reverse', ['reason' => 'Reverse loan'])->assertUnprocessable();
        $this->getJson('/api/v1/financial/reconciliation')->assertOk()->assertJsonPath('data.passed', true);
        $this->getJson('/api/v1/financial/reports/cash-result')->assertOk()->assertJsonPath('data.currencies.0.expense', '0.00')->assertJsonPath('data.currencies.0.excluded_out', '100.00');
        $this->postJson('/api/v1/financial/payroll-recoveries/'.$id.'/reverse', ['reason' => 'Payroll correction'])->assertOk();
        $this->assertSame(10000, app(StaffAdvanceLedgerService::class)->loanBalanceMinor($advanceId));
        $this->assertDatabaseCount('cashbook_transactions', 1);
        $this->getJson('/api/v1/financial/reconciliation')->assertOk()->assertJsonPath('data.passed', true);
    }

    public function test_backdate_permission_period_overlap_and_missing_period_are_rechecked(): void
    {
        $this->s['user']->revokePermissionTo('financial.transactions.backdate');
        $id = $this->draft('1.00', 'in', ['business_date' => '2026-10-08']);
        $this->confirm($id)->assertUnprocessable()->assertJsonValidationErrors('business_date');
        $this->postJson('/api/v1/financial/periods', ['branch_id' => $this->s['branch']->id, 'name' => 'Overlap', 'from_date' => '2026-10-01', 'to_date' => '2026-10-31'])->assertUnprocessable();
        FinancialPeriod::query()->whereKey($this->s['period']->id)->update(['to_date' => '2026-10-08']);
        $this->confirm($this->draft('1.00'))->assertUnprocessable();
    }

    public function test_cashbook_transfer_posts_both_sides_atomically_and_is_excluded_from_income_and_expense(): void
    {
        $destination = app(CashbookService::class)->create(['branch_id' => $this->s['branch']->id, 'name' => 'Bank MMK', 'type' => 'bank', 'opening_balance' => '0.00', 'effective_date' => '2026-10-09'], $this->s['user']);
        $payload = ['source_cashbook_id' => $this->s['book']->id, 'destination_cashbook_id' => $destination->id, 'out_category_id' => $this->s['out']->id, 'in_category_id' => $this->s['in']->id, 'amount' => '100', 'description' => 'Cash deposit', 'idempotency_key' => 'transfer-1'];
        $id = $this->postJson('/api/v1/financial/cashbook-transfers', $payload)->assertCreated()->json('data.id');
        $this->s['in']->update(['status' => 'inactive']);
        $this->postJson('/api/v1/financial/cashbook-transfers/'.$id.'/confirm')->assertUnprocessable();
        $this->assertDatabaseCount('cashbook_transactions', 0);
        $this->s['in']->update(['status' => 'active']);
        $this->postJson('/api/v1/financial/cashbook-transfers/'.$id.'/confirm')->assertOk();
        $this->postJson('/api/v1/financial/cashbook-transfers/'.$id.'/confirm')->assertOk();
        $this->assertDatabaseCount('cashbook_transactions', 2);
        $this->assertSame('900.00', $this->s['book']->entries()->orderByDesc('id')->value('running_balance'));
        $this->assertSame('100.00', $destination->entries()->orderByDesc('id')->value('running_balance'));
        $this->getJson('/api/v1/financial/reports/cash-result')->assertOk()->assertJsonPath('data.currencies.0.income', '0.00')->assertJsonPath('data.currencies.0.expense', '0.00');
        $this->postJson('/api/v1/financial/cashbook-transfers/'.$id.'/reverse', ['reason' => 'Bank deposit correction'])->assertOk();
        $this->assertSame('1000.00', $this->s['book']->entries()->orderByDesc('id')->value('running_balance'));
        $this->assertSame('0.00', $destination->entries()->orderByDesc('id')->value('running_balance'));
        $this->getJson('/api/v1/financial/reconciliation')->assertOk()->assertJsonPath('data.passed', true);
    }

    public function test_depreciation_exact_final_deduction_reconciles_and_closed_period_failure_is_visible(): void
    {
        $category = AssetCategory::query()->create(['name' => 'Machines', 'normalized_name' => 'machines', 'status' => 'active']);
        $id = $this->postJson('/api/v1/financial/depreciations', ['asset_name' => 'Machine', 'asset_category_id' => $category->id, 'asset_price' => '10.00', 'monthly_amount' => '6.00', 'start_date' => '2026-09-09', 'cashbook_id' => $this->s['book']->id, 'category_id' => $this->s['out']->id, 'idempotency_key' => 'dep-1'])->assertOk()->json('data.id');
        $this->postJson('/api/v1/financial/depreciations/'.$id.'/activate')->assertOk();
        $lines = DepreciationScheduleLine::query()->where('depreciation_id', $id)->orderBy('id')->get();
        $this->assertSame('6.00', $lines[0]->amount);
        $this->assertSame('4.00', $lines[1]->amount);
        $this->postJson('/api/v1/financial/depreciation-schedule-lines/'.$lines[0]->id.'/post')->assertOk();
        $this->postJson('/api/v1/financial/depreciation-schedule-lines/'.$lines[1]->id.'/post')->assertOk();
        $this->assertDatabaseHas('depreciations', ['id' => $id, 'total_posted_amount' => '10.00', 'status' => 'completed']);
        $this->getJson('/api/v1/financial/reconciliation')->assertOk()->assertJsonPath('data.passed', true);
        $this->postJson('/api/v1/financial/depreciation-schedule-lines/'.$lines[1]->id.'/reverse', ['reason' => 'Correction'])->assertOk();
        $this->assertDatabaseHas('depreciations', ['id' => $id, 'total_posted_amount' => '6.00', 'status' => 'active']);
        $this->getJson('/api/v1/financial/reconciliation')->assertOk()->assertJsonPath('data.passed', true);
        $pending = $this->postJson('/api/v1/financial/depreciations', ['asset_name' => 'Second machine', 'asset_category_id' => $category->id, 'asset_price' => '2.00', 'monthly_amount' => '2.00', 'start_date' => '2026-10-09', 'cashbook_id' => $this->s['book']->id, 'category_id' => $this->s['out']->id, 'idempotency_key' => 'dep-2'])->assertOk()->json('data.id');
        $this->postJson('/api/v1/financial/depreciations/'.$pending.'/activate')->assertOk();
        $this->postJson('/api/v1/financial/periods/'.$this->s['period']->id.'/close', ['reason' => 'Period close'])->assertUnprocessable();
        FinancialPeriod::query()->whereKey($this->s['period']->id)->update(['state' => 'closed']);
        $result = app(DepreciationService::class)->postDueLines(CarbonImmutable::parse('2026-10-09'), $this->s['user']);
        $this->assertSame(1, $result['failed']);
        $this->assertDatabaseHas('depreciation_schedule_lines', ['depreciation_id' => $pending, 'status' => 'failed']);
    }

    public function test_report_export_preserves_filters_and_escapes_spreadsheet_formulas(): void
    {
        $this->confirm($this->draft('3.21', 'in', ['description' => '=SUM(1,2)']))->assertOk();
        $response = $this->get('/api/v1/financial/reports/cash-result/export?from_date=2026-10-09&to_date=2026-10-09&currency_code=MMK')->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('2026-10-09', $csv);
        $this->assertStringContainsString("'=SUM(1,2)", $csv);
        $this->assertStringContainsString('3.21', $csv);
        $this->assertDatabaseHas('activity_log', ['description' => 'cash_result_exported']);
    }

    public function test_historical_classification_is_audited_without_editing_ledger_and_requires_open_period(): void
    {
        $this->s['in']->update(['report_treatment' => 'unclassified']);
        $id = $this->draft('5.00');
        $this->confirm($id)->assertOk();
        $entry = CashbookTransaction::query()->findOrFail($id)->ledgerEntry;
        $this->postJson('/api/v1/financial/cashbook-transactions/'.$id.'/reverse', ['reason' => 'Correction'])->assertCreated();
        $url = '/api/v1/financial/cashbook-ledger-entries/'.$entry->id.'/classify';
        FinancialPeriod::query()->whereKey($this->s['period']->id)->update(['state' => 'closed']);
        $this->postJson($url, ['report_treatment' => 'income', 'reason' => 'Verified sales cash receipt'])->assertUnprocessable();
        FinancialPeriod::query()->whereKey($this->s['period']->id)->update(['state' => 'open']);
        $this->postJson($url, ['report_treatment' => 'income', 'reason' => 'Verified sales cash receipt'])->assertOk();
        $this->assertSame('unclassified', $entry->fresh()->report_treatment);
        $this->assertDatabaseCount('cash_entry_classifications', 2);
        $this->getJson('/api/v1/financial/reports/cash-result')->assertOk()->assertJsonPath('data.is_complete', true)->assertJsonPath('data.currencies.0.income', '0.00');
        $this->postJson('/api/v1/financial/periods/'.$this->s['period']->id.'/close', ['reason' => 'Verified and classified'])->assertOk();
    }

    public function test_missing_branch_policy_is_initialized_with_mmk_defaults(): void
    {
        FinancialBranchSetting::query()->where('branch_id', $this->s['branch']->id)->forceDelete();
        $id = $this->draft('2.00');
        $this->confirm($id)->assertOk();
        $this->assertDatabaseHas('financial_branch_settings', ['branch_id' => $this->s['branch']->id, 'default_currency' => 'MMK', 'timezone' => 'Asia/Yangon', 'require_open_period' => false, 'require_approval_limit' => false]);
        $this->assertDatabaseHas('cashbook_ledger_entries', ['cashbook_transaction_id' => $id, 'amount' => '2.00']);
    }

    public function test_purchase_posts_without_manual_branch_policy_setup_and_defaults_to_mmk(): void
    {
        $body = $this->purchaseWithInitialPayment('40');
        $body['currency_code'] = null;
        FinancialBranchSetting::where('branch_id', $this->s['branch']->id)->forceDelete();
        FinancialPeriod::where('branch_id', $this->s['branch']->id)->delete();
        $id = $this->postJson('/api/v1/purchasing/invoices', $body)->assertCreated()->assertJsonPath('data.currency_code', 'MMK')->json('data.id');
        $this->postJson('/api/v1/purchasing/invoices/'.$id.'/confirm', ['cashbook_id' => $this->s['book']->id])
            ->assertOk()->assertJsonPath('data.paid_amount', '40.00')->assertJsonPath('data.outstanding_amount', '60.00');
        $this->assertDatabaseCount('cashbook_transactions', 1);
    }
}
