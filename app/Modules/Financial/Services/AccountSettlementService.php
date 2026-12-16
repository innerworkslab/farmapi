<?php

namespace App\Modules\Financial\Services;

use App\Models\User;
use App\Modules\Financial\Models\AccountSettlement;
use App\Modules\Financial\Models\Cashbook;
use App\Modules\Financial\Models\CashbookTransaction;
use App\Modules\Financial\Models\CashLedgerCategory;
use App\Modules\Financial\Support\Money;
use App\Modules\Purchasing\Models\PurchaseInvoice;
use App\Modules\Purchasing\Models\PurchasePayment;
use App\Modules\Purchasing\Services\PurchasePayableService;
use App\Modules\Sales\Models\CustomerReceivableEntry;
use App\Modules\Sales\Models\Sale;
use App\Modules\Setup\Models\Customer;
use App\Modules\Setup\Models\Supplier;
use App\Modules\Setup\Models\SupplierPayableEntry;
use App\Support\BranchAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountSettlementService
{
    public function __construct(private readonly CashbookTransactionService $cash, private readonly FinancialControlService $controls) {}

    public function create(string $type, int $accountId, array $data, User $actor): AccountSettlement
    {
        return DB::transaction(function () use ($type, $accountId, $data, $actor): AccountSettlement {
            $model = $type === 'customer' ? Customer::class : Supplier::class;
            $model::query()->lockForUpdate()->findOrFail($accountId);
            $book = Cashbook::query()->findOrFail($data['cashbook_id']);
            BranchAccess::authorize($actor, (int) $book->branch_id);
            if ($book->status !== 'active') {
                throw ValidationException::withMessages(['cashbook_id' => 'Select an active cashbook.']);
            }
            $currency = $book->currency_code;
            if ($type === 'supplier' && $currency !== 'MMK') {
                throw ValidationException::withMessages(['cashbook_id' => 'Supplier settlements currently use MMK cashbooks.']);
            }
            $categoryId = $type === 'customer' ? $data['cash_category_id'] : CashLedgerCategory::query()
                ->where('normalized_name', 'purchases')->where('direction', 'out')->where('status', 'active')->value('id');
            if (! $categoryId || ! CashLedgerCategory::query()->whereKey($categoryId)
                ->where('direction', $type === 'customer' ? 'in' : 'out')->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['cash_category_id' => 'An active cash category with the correct direction is required.']);
            }
            $amount = Money::minor((string) $data['amount']);
            $remark = isset($data['remark']) ? trim($data['remark']) : null;
            $existing = AccountSettlement::query()->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                $transaction = CashbookTransaction::query()->findOrFail($existing->cashbook_transaction_id);
                if ($existing->account_type !== $type || (int) $existing->account_id !== $accountId
                    || (int) $existing->cashbook_id !== (int) $book->id || Money::minor($existing->amount) !== $amount
                    || (int) $transaction->category_id !== (int) $categoryId
                    || $existing->business_date->toDateString() !== $data['settlement_date']
                    || $existing->remark !== $remark) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This key was used for a different settlement.']);
                }

                return $existing->load('allocations');
            }
            $branch = (int) $book->branch_id;
            $date = $data['settlement_date'];
            $offset = 0;
            $targets = $this->targets($type, $accountId, $branch, $currency, $date, $offset);
            $available = max(array_sum(array_column($targets, 'amount')) - $offset, 0);
            if ($amount <= 0 || $amount > $available) {
                throw ValidationException::withMessages(['amount' => 'Payment must be positive and cannot exceed the outstanding balance in this branch and currency.']);
            }
            $settlement = AccountSettlement::query()->create([
                'account_type' => $type, 'account_id' => $accountId, 'branch_id' => $branch, 'cashbook_id' => $book->id,
                'currency_code' => $currency, 'amount' => Money::decimal($amount), 'business_date' => $date, 'remark' => $remark,
                'idempotency_key' => $data['idempotency_key'], 'state' => 'confirmed', 'created_by_id' => $actor->id,
            ]);
            $cash = $this->cash->postForModule([
                'cashbook_id' => $book->id, 'category_id' => $categoryId, 'business_date' => $date,
                'direction' => $type === 'customer' ? 'in' : 'out', 'amount' => Money::decimal($amount),
                'description' => $remark ?: ucfirst($type).' account settlement #'.$settlement->id,
                'idempotency_key' => 'account-settlement-'.$settlement->id, 'created_by_id' => $actor->id,
            ], 'account_settlement', $actor);
            $settlement->update(['cashbook_transaction_id' => $cash->id]);
            $remaining = $amount;
            foreach ($targets as $target) {
                if ($remaining === 0) {
                    break;
                }
                $part = min($remaining, $target['amount']);
                $allocation = $settlement->allocations()->create([
                    'target_type' => $target['type'], 'target_id' => $target['id'], 'amount' => Money::decimal($part),
                ]);
                $this->apply($settlement, $allocation->id, $target['type'], $target['id'], $part, $actor, false);
                $remaining -= $part;
            }

            return $settlement->load('allocations');
        }, 3);
    }

    /** Build FIFO targets while holding the account and invoice locks. */
    private function targets(string $type, int $accountId, int $branch, string $currency, string $date, int &$offset): array
    {
        $customer = $type === 'customer';
        $entries = $customer
            ? CustomerReceivableEntry::query()->where('customer_id', $accountId)->where('branch_id', $branch)->whereNull('sale_id')
            : SupplierPayableEntry::query()->where('supplier_id', $accountId)->where('branch_id', $branch)->where('entry_type', 'not like', 'invoice_%');
        // Legacy standalone balances have no currency. Treat them as MMK only.
        if (! $customer) {
            $entries->where(fn ($q) => $q->where('currency_code', $currency)->orWhereNull('currency_code'));
        }
        $entries = $entries->orderBy('business_date')->orderBy('id')->lockForUpdate()->get();
        $standalone = $entries->sum(fn ($entry) => Money::minor($entry->amount));
        $targets = [];
        if ($currency === 'MMK' && $standalone > 0 && $entries->first()->business_date->toDateString() <= $date) {
            $targets[] = ['type' => 'account', 'id' => null, 'date' => $entries->first()->business_date->toDateString(), 'amount' => $standalone];
        }
        if ($customer) {
            $invoices = Sale::query()->where('customer_id', $accountId)->where('branch_id', $branch)
                ->where('status', 'confirmed')->where('currency_code', $currency)->where('sale_date', '<=', $date)->where('ar_amount', '>', 0)->lockForUpdate()->get();
            foreach ($invoices as $invoice) {
                $targets[] = ['type' => 'invoice', 'id' => $invoice->id, 'date' => $invoice->sale_date->toDateString(), 'amount' => Money::minor($invoice->ar_amount)];
            }
        } else {
            $invoices = PurchaseInvoice::query()->where('supplier_id', $accountId)->where('branch_id', $branch)
                ->whereIn('status', [PurchaseInvoice::STATUS_OPEN, PurchaseInvoice::STATUS_CONFIRMED])
                ->where('invoice_date', '<=', $date)
                ->where(fn ($q) => $q->where('currency_code', $currency)->orWhereNull('currency_code'))
                ->lockForUpdate()->get();
            foreach ($invoices as $invoice) {
                $payments = PurchasePayment::query()->where('purchase_invoice_id', $invoice->id)->get();
                if ($payments->contains(fn ($p) => $p->state === 'draft')) {
                    continue;
                }
                $remaining = Money::minor($invoice->total_amount) - $payments->where('state', 'confirmed')->sum(fn ($p) => Money::minor($p->amount));
                if ($remaining > 0) {
                    $targets[] = ['type' => 'invoice', 'id' => $invoice->id, 'date' => $invoice->invoice_date->toDateString(), 'amount' => $remaining];
                }
            }
        }
        usort($targets, fn ($a, $b) => [$a['date'], $a['id'] ?? 0] <=> [$b['date'], $b['id'] ?? 0]);

        $offset = max(-$standalone, 0);

        return $targets;
    }

    private function apply(AccountSettlement $settlement, int $allocationId, string $targetType, ?int $targetId, int $amount, User $actor, bool $reverse): void
    {
        $key = 'account-allocation-'.$allocationId.($reverse ? '-reverse' : '');
        $delta = $reverse ? $amount : -$amount;
        if ($settlement->account_type === 'customer') {
            if ($targetType === 'invoice') {
                $sale = Sale::query()->lockForUpdate()->findOrFail($targetId);
                $outstanding = Money::minor($sale->ar_amount) + $delta;
                $paid = Money::minor($sale->paid_amount) - $delta;
                $sale->fill(['ar_amount' => Money::decimal($outstanding), 'paid_amount' => Money::decimal($paid),
                    'payment_status' => $outstanding === 0 ? 'paid' : ($paid > 0 ? 'partially_paid' : 'unpaid'), 'version' => $sale->version + 1])->save();
            }
            CustomerReceivableEntry::query()->create([
                'customer_id' => $settlement->account_id, 'sale_id' => $targetId, 'branch_id' => $settlement->branch_id,
                'entry_type' => $reverse ? 'account_settlement_reversal' : 'receipt', 'amount' => Money::decimal($delta),
                'reference' => $key, 'idempotency_key' => $key, 'business_date' => $reverse ? $this->controls->businessDate($settlement->branch_id) : $settlement->business_date,
                'created_by_id' => $actor->id,
            ]);
        } elseif ($targetType === 'invoice') {
            $invoice = PurchaseInvoice::query()->lockForUpdate()->findOrFail($targetId);
            if ($reverse) {
                $payment = PurchasePayment::query()->where('idempotency_key', 'account-allocation-'.$allocationId)->firstOrFail();
                $payment->update(['state' => 'reversed', 'reversal_reason' => $settlement->reversal_reason]);
            } else {
                PurchasePayment::query()->create([
                    'purchase_invoice_id' => $invoice->id, 'branch_id' => $settlement->branch_id, 'cashbook_id' => $settlement->cashbook_id,
                    'category_id' => CashbookTransaction::query()->findOrFail($settlement->cashbook_transaction_id)->category_id,
                    'reference' => 'ALLOC-'.$allocationId, 'idempotency_key' => $key, 'currency_code' => $settlement->currency_code,
                    'business_date' => $settlement->business_date, 'amount' => Money::decimal($amount), 'state' => 'confirmed',
                    'description' => 'Account settlement #'.$settlement->id, 'created_by_id' => $actor->id,
                    'confirmed_by_id' => $actor->id, 'confirmed_at' => now(),
                ]);
            }
            app(PurchasePayableService::class)->append($invoice, $delta, $reverse ? 'invoice_payment_reversal' : 'invoice_settlement', $key, $actor,
                $reverse ? null : $settlement->business_date->toDateString());
        } else {
            SupplierPayableEntry::query()->create([
                'supplier_id' => $settlement->account_id, 'branch_id' => $settlement->branch_id,
                'entry_type' => $reverse ? 'account_settlement_reversal' : 'account_settlement', 'amount' => Money::decimal($delta),
                'currency_code' => $settlement->currency_code, 'reference' => $key, 'idempotency_key' => $key,
                'business_date' => $reverse ? $this->controls->businessDate($settlement->branch_id) : $settlement->business_date, 'created_by_id' => $actor->id,
            ]);
        }
    }

    public function reverse(AccountSettlement $settlement, string $reason, User $actor): AccountSettlement
    {
        return DB::transaction(function () use ($settlement, $reason, $actor): AccountSettlement {
            $model = $settlement->account_type === 'customer' ? Customer::class : Supplier::class;
            $model::withTrashed()->lockForUpdate()->findOrFail($settlement->account_id);
            $settlement = AccountSettlement::query()->lockForUpdate()->findOrFail($settlement->id);
            BranchAccess::authorize($actor, (int) $settlement->branch_id);
            if ($settlement->state === 'reversed') {
                return $settlement->load('allocations');
            }
            $this->cash->reverseForModule(CashbookTransaction::query()->findOrFail($settlement->cashbook_transaction_id), 'account_settlement', $reason, $actor);
            $settlement->update(['state' => 'reversed', 'reversal_reason' => trim($reason)]);
            foreach ($settlement->allocations as $allocation) {
                $this->apply($settlement, $allocation->id, $allocation->target_type, $allocation->target_id, Money::minor($allocation->amount), $actor, true);
            }

            return $settlement->load('allocations');
        }, 3);
    }
}
