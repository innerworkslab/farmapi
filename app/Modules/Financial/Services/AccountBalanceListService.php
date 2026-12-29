<?php

namespace App\Modules\Financial\Services;

use App\Models\User;
use App\Modules\Financial\Support\Money;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Purchasing\Models\PurchasePayment;
use App\Modules\Sales\Models\CustomerReceivableEntry;
use App\Modules\Sales\Models\Sale;
use App\Modules\Setup\Models\SupplierPayableEntry;
use App\Modules\Setup\Repositories\CustomerRepository;
use App\Modules\Setup\Repositories\SupplierRepository;
use App\Support\BranchAccess;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class AccountBalanceListService
{
    public function __construct(private readonly CustomerRepository $customers, private readonly SupplierRepository $suppliers) {}

    public function paginate(string $type, array $filters, User $actor): LengthAwarePaginator
    {
        $customer = $type === 'customer';
        $paginator = ($customer ? $this->customers : $this->suppliers)->paginate($filters, $actor);
        $accounts = $paginator->getCollection();
        if ($accounts->isEmpty()) {
            return $paginator;
        }
        $ids = $accounts->modelKeys();
        $balances = [];
        $add = function ($id, ?string $currency, int $invoiced, int $paid, int $opening) use (&$balances): void {
            $currency ??= 'MMK';
            $row = $balances[$id][$currency] ?? ['invoiced' => 0, 'paid' => 0, 'opening' => 0];
            $row['invoiced'] += $invoiced;
            $row['paid'] += $paid;
            $row['opening'] += $opening;
            $balances[$id][$currency] = $row;
        };
        if ($customer) {
            $sales = BranchAccess::scope(Sale::query()->whereIn('customer_id', $ids)->where('status', 'confirmed'), $actor)
                ->selectRaw('customer_id as account_id, currency_code, SUM(total_amount) as invoiced, SUM(paid_amount) as paid')
                ->groupBy('customer_id', 'currency_code')->get();
            foreach ($sales as $sale) {
                $add($sale->account_id, $sale->currency_code, Money::minor((string) $sale->invoiced), Money::minor((string) $sale->paid), 0);
            }
            $entries = BranchAccess::scope(CustomerReceivableEntry::query()->whereIn('customer_id', $ids)->whereNull('sale_id'), $actor)
                ->selectRaw('customer_id as account_id, entry_type, SUM(amount) as amount')->groupBy('customer_id', 'entry_type')->get();
            foreach ($entries as $entry) {
                $amount = Money::minor((string) $entry->amount);
                $isPayment = in_array($entry->entry_type, ['receipt', 'account_settlement_reversal'], true);
                $add($entry->account_id, 'MMK', 0, $isPayment ? -$amount : 0, $isPayment ? 0 : $amount);
            }
        } else {
            $paid = PurchasePayment::query()->where('state', 'confirmed')->select('purchase_invoice_id')
                ->selectRaw('SUM(amount) as paid')->groupBy('purchase_invoice_id');
            $invoices = BranchAccess::scope(PurchaseInvoice::query()->whereIn('supplier_id', $ids), $actor, 'purchase_invoices.branch_id')
                ->leftJoinSub($paid, 'payments', fn ($join) => $join->on('payments.purchase_invoice_id', '=', 'purchase_invoices.id'))
                ->whereIn('purchase_invoices.status', [PurchaseInvoice::STATUS_OPEN, PurchaseInvoice::STATUS_CONFIRMED])
                ->selectRaw('supplier_id as account_id, currency_code, SUM(total_amount) as invoiced, SUM(COALESCE(payments.paid, 0)) as paid')
                ->groupBy('supplier_id', 'currency_code')->get();
            foreach ($invoices as $invoice) {
                $add($invoice->account_id, $invoice->currency_code, Money::minor((string) $invoice->invoiced), Money::minor((string) $invoice->paid), 0);
            }
            $entries = BranchAccess::scope(SupplierPayableEntry::query()->whereIn('supplier_id', $ids)
                ->where('entry_type', 'not like', 'invoice_%'), $actor)
                ->selectRaw('supplier_id as account_id, currency_code, entry_type, SUM(amount) as amount')
                ->groupBy('supplier_id', 'currency_code', 'entry_type')->get();
            foreach ($entries as $entry) {
                $amount = Money::minor((string) $entry->amount);
                $isPayment = in_array($entry->entry_type, ['account_settlement', 'account_settlement_reversal'], true);
                $add($entry->account_id, $entry->currency_code, 0, $isPayment ? -$amount : 0, $isPayment ? 0 : $amount);
            }
        }
        $paginator->setCollection($accounts->map(function ($account) use ($balances) {
            $rows = [];
            foreach ($balances[$account->id] ?? [] as $currency => $row) {
                $rows[] = ['currency_code' => $currency, 'total_invoiced' => Money::decimal($row['invoiced']),
                    'total_paid' => Money::decimal($row['paid']), 'opening_balance' => Money::decimal($row['opening']),
                    'balance' => Money::decimal($row['opening'] + $row['invoiced'] - $row['paid'])];
            }
            $single = count($rows) === 1 ? $rows[0] : null;
            $balance = $single['balance'] ?? ($rows ? null : '0.00');
            $credit = $balance === null ? null : max(Money::minor($balance), 0);

            return ['id' => $account->id, 'code' => $account->code, 'name' => $account->name, 'status' => $account->status,
                'currency_code' => $single['currency_code'] ?? null, 'total_invoiced' => $single['total_invoiced'] ?? ($rows ? null : '0.00'),
                'total_paid' => $single['total_paid'] ?? ($rows ? null : '0.00'), 'balance' => $balance,
                'credit_limit' => Money::decimal(Money::minor((string) ($account->credit_limit ?? '0'))),
                'total_credit' => $credit === null ? null : Money::decimal($credit),
                'available_credit' => $credit === null ? null : Money::decimal(max(Money::minor((string) ($account->credit_limit ?? '0')) - $credit, 0)),
                'balances' => $rows];
        }));

        return $paginator;
    }
}
