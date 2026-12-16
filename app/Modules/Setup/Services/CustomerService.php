<?php

namespace App\Modules\Setup\Services;

use App\Models\User;
use App\Modules\Financial\Support\Money;
use App\Modules\Sales\Models\CustomerReceivableEntry;
use App\Modules\Sales\Models\Sale;
use App\Modules\Sales\Services\SaleService;
use App\Modules\Setup\Models\Customer;
use App\Modules\Setup\Models\Branch;
use App\Modules\Setup\Repositories\CustomerRepository;
use App\Support\BranchAccess;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CustomerService extends BusinessMasterService
{
    public function __construct(CustomerRepository $repository)
    {
        parent::__construct($repository);
    }

    /** @param array<string, mixed> $filters */
    public function paginate(array $filters, ?User $actor = null): LengthAwarePaginator
    {
        $paginator = parent::paginate($filters, $actor);
        $customers = $paginator->getCollection();
        if ($customers->isEmpty()) {
            return $paginator;
        }

        $entries = CustomerReceivableEntry::query()->whereIn('customer_id', $customers->modelKeys());
        if ($actor !== null) {
            $entries = BranchAccess::scope($entries, $actor);
        }
        $balances = $entries
            ->selectRaw('customer_id, SUM(amount) as balance')
            ->groupBy('customer_id')
            ->pluck('balance', 'customer_id');

        $customers->each(function (Customer $customer) use ($balances): void {
            $totalCredit = max(Money::minor((string) ($balances[$customer->id] ?? '0')), 0);
            $availableCredit = max(Money::minor((string) ($customer->credit_limit ?? '0')) - $totalCredit, 0);

            $customer->setAttribute('total_credit', Money::decimal($totalCredit));
            $customer->setAttribute('available_credit', Money::decimal($availableCredit));
        });

        return $paginator;
    }

    public function createWithOpeningBalance(array $data, User $actor): Customer
    {
        return DB::transaction(function () use ($data, $actor): Customer {
            $branchId = $data['opening_balance_branch_id'] ?? $data['preferred_branch_id'] ?? null;
            unset($data['opening_balance_branch_id']);
            if ((float) ($data['opening_balance'] ?? 0) > 0) {
                $data['opening_balance_date'] = today();
            }
            $codeBranch = Branch::query()->findOrFail($data['preferred_branch_id']);
            BranchAccess::authorize($actor, (int) $codeBranch->id);
            $data['code'] = app(BranchMasterCodeGenerator::class)->next($codeBranch, 'customers', 'CUS');
            $customer = $this->create($data)->load('preferredBranch');
            activity('setup')->performedOn($customer)->causedBy($actor)
                ->withProperties(['attributes' => $customer->only($customer->getFillable())])
                ->log('Customer created');
            $amount = (float) ($data['opening_balance'] ?? 0);
            if ($amount > 0) {
                BranchAccess::authorize($actor, (int) $branchId);
                CustomerReceivableEntry::query()->create([
                    'customer_id' => $customer->id, 'sale_id' => null, 'branch_id' => $branchId,
                    'entry_type' => 'opening_balance', 'amount' => $amount,
                    'reference' => 'CUSTOMER-OPENING-'.$customer->id,
                    'idempotency_key' => 'customer-'.$customer->id.'-opening-balance',
                    'business_date' => today(), 'created_by_id' => $actor->id,
                ]);
                activity('setup')->performedOn($customer)->causedBy($actor)
                    ->withProperties(['amount' => $amount, 'branch_id' => $branchId, 'business_date' => today()->toDateString()])
                    ->log('Customer opening receivable posted');
            }

            return $customer;
        });
    }

    public function update(Model $model, array $data): Model
    {
        unset($data['code']);
        unset($data['opening_balance_date']);
        if ($model instanceof Customer && CustomerReceivableEntry::query()->where('customer_id', $model->id)->where('entry_type', 'opening_balance')->exists()) {
            if ((float) ($data['opening_balance'] ?? $model->opening_balance) !== (float) $model->opening_balance) {
                throw ValidationException::withMessages(['opening_balance' => 'Posted opening receivables are immutable. Record a dated receivable adjustment instead.']);
            }
        }

        return parent::update($model, $data);
    }

    public function adjustReceivable(Customer $customer, array $data, User $actor): CustomerReceivableEntry
    {
        return DB::transaction(function () use ($customer, $data, $actor): CustomerReceivableEntry {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            BranchAccess::authorize($actor, (int) $data['branch_id']);
            $existing = CustomerReceivableEntry::query()->where('idempotency_key', $data['idempotency_key'])->lockForUpdate()->first();
            if ($existing) {
                if ($existing->entry_type !== 'adjustment' || (int) $existing->customer_id !== (int) $customer->id || (int) $existing->branch_id !== (int) $data['branch_id'] || Money::minor($existing->amount) !== Money::minor($data['amount']) || $existing->reference !== mb_substr($data['reason'], 0, 255)) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This key was used for a different receivable adjustment.']);
                }

                return $existing;
            }

            $amount = Money::minor((string) $data['amount']);
            if ($amount < 0) {
                $balance = CustomerReceivableEntry::query()
                    ->where('customer_id', $customer->id)->where('branch_id', $data['branch_id'])
                    ->lockForUpdate()->get(['amount'])
                    ->sum(fn (CustomerReceivableEntry $entry): int => Money::minor($entry->amount));
                if ($balance + $amount < 0) {
                    throw ValidationException::withMessages(['amount' => 'Adjustment cannot reduce the branch receivable below zero.']);
                }
            }
            $entry = CustomerReceivableEntry::query()->create([
                'customer_id' => $customer->id, 'sale_id' => null, 'branch_id' => $data['branch_id'],
                'entry_type' => 'adjustment', 'amount' => $data['amount'], 'reference' => mb_substr($data['reason'], 0, 255),
                'idempotency_key' => $data['idempotency_key'], 'business_date' => today(), 'created_by_id' => $actor->id,
            ]);
            activity('setup')->performedOn($customer)->causedBy($actor)
                ->withProperties(['entry_id' => $entry->id, 'amount' => $entry->amount, 'branch_id' => $entry->branch_id, 'reason' => $data['reason']])
                ->log('Customer receivable adjusted');

            return $entry;
        });
    }

    public function receivableRecords(Customer $customer, User $actor): array
    {
        $entries = BranchAccess::scope(
            CustomerReceivableEntry::query()->where('customer_id', $customer->id),
            $actor,
        )->orderBy('business_date')->orderBy('id')->get();
        $balance = $entries->sum(fn (CustomerReceivableEntry $entry): int => Money::minor($entry->amount));

        $sales = BranchAccess::scope(Sale::query()->where('customer_id', $customer->id)->where('status', 'confirmed'), $actor)
            ->selectRaw('currency_code, SUM(total_amount) as invoice_amount, SUM(paid_amount) as paid_amount')
            ->groupBy('currency_code')->get();
        $standalone = $entries->whereNull('sale_id');
        $opening = $standalone->whereNotIn('entry_type', ['receipt', 'account_settlement_reversal'])->sum(fn (CustomerReceivableEntry $entry): int => Money::minor($entry->amount));
        $standalonePaid = -$standalone->whereIn('entry_type', ['receipt', 'account_settlement_reversal'])->sum(fn (CustomerReceivableEntry $entry): int => Money::minor($entry->amount));
        $balances = $sales->map(function ($sale) use (&$opening, &$standalonePaid): array {
            $initial = $sale->currency_code === 'MMK' ? $opening : 0;
            $extraPaid = $sale->currency_code === 'MMK' ? $standalonePaid : 0;
            $opening -= $initial;
            $standalonePaid -= $extraPaid;
            $invoiced = Money::minor((string) $sale->invoice_amount);
            $paid = Money::minor((string) $sale->paid_amount);

            return ['currency_code' => $sale->currency_code, 'opening_balance' => Money::decimal($initial),
                'invoice_amount' => Money::decimal($invoiced), 'paid_amount' => Money::decimal($paid + $extraPaid),
                'outstanding_amount' => Money::decimal($initial + $invoiced - $paid - $extraPaid)];
        })->all();
        if ($opening !== 0 || $standalonePaid !== 0 || $balances === []) {
            $balances[] = ['currency_code' => 'MMK', 'opening_balance' => Money::decimal($opening),
                'invoice_amount' => '0.00', 'paid_amount' => Money::decimal($standalonePaid), 'outstanding_amount' => Money::decimal($opening - $standalonePaid)];
        }

        return [
            'customer_id' => $customer->id,
            'entries' => $entries->map(fn (CustomerReceivableEntry $entry): array => [
                'id' => $entry->id,
                'sale_id' => $entry->sale_id,
                'branch_id' => $entry->branch_id,
                'cashbook_transaction_id' => $entry->cashbook_transaction_id,
                'entry_type' => $entry->entry_type,
                'amount' => $entry->amount,
                'business_date' => $entry->business_date->toDateString(),
                'reference' => $entry->reference,
            ])->all(),
            'outstanding_balance' => Money::decimal($balance),
            'balances' => $balances,
        ];
    }

    /** @param array<string, mixed> $filters */
    public function outstandingReceivableInvoices(Customer $customer, array $filters, User $actor): LengthAwarePaginator
    {
        return BranchAccess::scope(Sale::query()->where('customer_id', $customer->id), $actor)
            ->where('status', 'confirmed')->where('ar_amount', '>', 0)
            ->with('branch')
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where('sale_number', 'like', "%{$search}%"))
            ->orderByDesc('sale_date')->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 15));
    }

    /** @param array<string, mixed> $data */
    public function settleReceivableInvoice(Customer $customer, array $data, User $actor): Sale
    {
        $sale = Sale::query()->where('customer_id', $customer->id)->where('status', 'confirmed')->findOrFail($data['sale_id']);

        return app(SaleService::class)->receive($sale, $data, $actor);
    }
}
