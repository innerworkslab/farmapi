<?php

namespace App\Modules\Financial\Services;

use App\Models\User;
use App\Modules\Financial\Models\Cashbook;
use App\Modules\Financial\Models\CashbookLedgerEntry;
use App\Modules\Financial\Models\CashbookTransaction;
use App\Modules\Financial\Models\CashLedgerCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CashbookTransactionService
{
    public function __construct(private readonly CashbookService $cashbooks, private readonly CashLedgerCategoryService $categories, private readonly FinancialControlService $controls) {}

    public function find(CashbookTransaction $transaction, User $actor): CashbookTransaction
    {
        $transaction = CashbookTransaction::query()->with(['cashbook', 'category', 'ledgerEntry.category', 'reversedByTransaction'])->findOrFail($transaction->id);
        $this->cashbooks->find($transaction->cashbook, $actor);

        return $transaction;
    }

    /** @param array<string, mixed> $data */
    public function createAndConfirm(array $data, User $actor): CashbookTransaction
    {
        return DB::transaction(function () use ($data, $actor): CashbookTransaction {
            $transaction = $this->createDraft($data, $actor);

            return $transaction->status === CashbookTransaction::STATUS_DRAFT
                ? $this->confirm($transaction, $actor)
                : $transaction;
        });
    }

    /** @param array<string, mixed> $data */
    public function createDraft(array $data, User $actor): CashbookTransaction
    {
        return DB::transaction(function () use ($data, $actor): CashbookTransaction {
            $cashbook = app(FinancialControlService::class)->lockCashbook($data['cashbook_id'], $actor);
            $this->cashbooks->assertBranchAccess($cashbook->branch, $actor);
            if ($cashbook->status !== Cashbook::STATUS_ACTIVE) {
                throw ValidationException::withMessages(['cashbook_id' => 'An active cashbook is required.']);
            }
            $category = $this->categories->findActiveForDirection((int) $data['category_id'], $data['direction']);

            $payload = [
                'business_date' => $data['business_date'] ?? $this->controls->businessDate((int) $cashbook->branch_id),
                'direction' => $data['direction'],
                'category_id' => $category->id,
                'amount' => $this->formatMinor($this->toMinor($data['amount'])),
                'description' => trim($data['description']),
                'external_reference' => $this->normalizeReference($data['external_reference'] ?? null),
            ];

            if (! empty($data['idempotency_key'])) {
                $existing = CashbookTransaction::query()->where('idempotency_key', $data['idempotency_key'])->first();
                if ($existing) {
                    if ($existing->source_type !== 'manual' || (int) $existing->cashbook_id !== (int) $cashbook->id ||
                        $existing->business_date->toDateString() !== $payload['business_date'] ||
                        $existing->direction !== $payload['direction'] ||
                        (int) $existing->category_id !== (int) $payload['category_id'] ||
                        $this->toMinor($existing->amount) !== $this->toMinor($payload['amount']) ||
                        $existing->description !== $payload['description'] ||
                        $existing->external_reference !== $payload['external_reference']) {
                        throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for different transaction data.']);
                    }

                    return $existing->load(['cashbook', 'category', 'ledgerEntry.category', 'reversedByTransaction']);
                }
            }

            if ($payload['external_reference'] !== null && $cashbook->transactions()->where('external_reference', $payload['external_reference'])->exists()) {
                throw ValidationException::withMessages(['external_reference' => 'This external reference has already been used in the cashbook.']);
            }

            $transaction = $cashbook->transactions()->create([
                'reference' => $this->newReference(),
                'category_id' => $payload['category_id'],
                'external_reference' => $payload['external_reference'],
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'business_date' => $payload['business_date'],
                'direction' => $payload['direction'],
                'amount' => $payload['amount'],
                'description' => $payload['description'],
                'source_type' => 'manual',
                'status' => CashbookTransaction::STATUS_DRAFT,
                'created_by_id' => $actor->id,
                'version' => 1,
            ]);

            return $transaction->load(['cashbook', 'category', 'ledgerEntry.category', 'reversedByTransaction']);
        });
    }

    /** @param array<string, mixed> $data */
    public function updateDraft(CashbookTransaction $transaction, array $data, User $actor): CashbookTransaction
    {
        return DB::transaction(function () use ($transaction, $data, $actor): CashbookTransaction {
            $transaction = CashbookTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            $cashbook = app(FinancialControlService::class)->lockCashbook($transaction->cashbook_id, $actor);
            $this->cashbooks->assertBranchAccess($cashbook->branch, $actor);
            if ($transaction->status !== CashbookTransaction::STATUS_DRAFT) {
                throw ValidationException::withMessages(['transaction' => 'Only draft transactions can be edited.']);
            }

            if (array_key_exists('external_reference', $data)) {
                $externalReference = $this->normalizeReference($data['external_reference']);
                if ($externalReference !== null && $cashbook->transactions()->where('external_reference', $externalReference)->where('id', '<>', $transaction->id)->exists()) {
                    throw ValidationException::withMessages(['external_reference' => 'This external reference has already been used in the cashbook.']);
                }
                $transaction->external_reference = $externalReference;
            }
            if (isset($data['business_date'])) {
                $transaction->business_date = $data['business_date'];
            }
            if (isset($data['direction'])) {
                $transaction->direction = $data['direction'];
            }
            if (isset($data['category_id'])) {
                $transaction->category_id = $data['category_id'];
            }
            $this->categories->findActiveForDirection((int) $transaction->category_id, $transaction->direction);
            if (isset($data['amount'])) {
                $transaction->amount = $this->formatMinor($this->toMinor($data['amount']));
            }
            if (isset($data['description'])) {
                $transaction->description = trim($data['description']);
            }

            $transaction->version++;
            $transaction->save();

            return $transaction->refresh()->load(['cashbook', 'category', 'ledgerEntry.category', 'reversedByTransaction']);
        });
    }

    public function confirm(CashbookTransaction $transaction, User $actor): CashbookTransaction
    {
        return DB::transaction(function () use ($transaction, $actor): CashbookTransaction {
            $transaction = CashbookTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            $cashbook = app(FinancialControlService::class)->lockCashbook($transaction->cashbook_id, $actor);
            $this->cashbooks->assertBranchAccess($cashbook->branch, $actor);

            if ($transaction->status === CashbookTransaction::STATUS_CONFIRMED) {
                return $transaction->load(['cashbook', 'category', 'ledgerEntry.category', 'reversedByTransaction']);
            }
            if ($transaction->status !== CashbookTransaction::STATUS_DRAFT) {
                throw ValidationException::withMessages(['transaction' => 'Only draft transactions can be confirmed.']);
            }
            $this->assertPostable($transaction, $cashbook, $actor);
            $category = $this->categories->findActiveForDirection((int) $transaction->category_id, $transaction->direction);

            $this->postLedgerEntry($cashbook, $transaction->reference, $transaction->business_date->toDateString(),
                $transaction->description, 'manual', $transaction->direction, $transaction->amount, $actor, $category->id);

            $transaction->status = CashbookTransaction::STATUS_CONFIRMED;
            $transaction->confirmed_by_id = $actor->id;
            $transaction->confirmed_at = now();
            $transaction->version++;
            $transaction->save();

            return $transaction->refresh()->load(['cashbook', 'category', 'ledgerEntry.category', 'reversedByTransaction']);
        });
    }

    public function cancelDraft(CashbookTransaction $transaction, string $reason, User $actor): CashbookTransaction
    {
        return DB::transaction(function () use ($transaction, $reason, $actor) {
            $transaction = CashbookTransaction::query()->lockForUpdate()->findOrFail($transaction->id);
            $this->cashbooks->find($transaction->cashbook, $actor);
            if ($transaction->status === CashbookTransaction::STATUS_CANCELLED) {
                return $transaction;
            }
            if ($transaction->source_type !== 'manual' || $transaction->status !== CashbookTransaction::STATUS_DRAFT) {
                throw ValidationException::withMessages(['transaction' => 'Only manual drafts can be cancelled here.']);
            }
            $transaction->status = CashbookTransaction::STATUS_CANCELLED;
            $transaction->version++;
            $transaction->save();
            activity('financial')->causedBy($actor)->performedOn($transaction)->withProperties(['reason' => trim($reason)])->log('cash_draft_cancelled');

            return $transaction->load(['cashbook', 'category', 'ledgerEntry.category', 'reversedByTransaction']);
        });
    }

    /** @param array<string, mixed> $data */
    public function postForModule(array $data, string $sourceType, User $actor): CashbookTransaction
    {
        return DB::transaction(function () use ($data, $sourceType, $actor): CashbookTransaction {
            $cashbook = app(FinancialControlService::class)->lockCashbook($data['cashbook_id'], $actor);
            $this->cashbooks->assertBranchAccess($cashbook->branch, $actor);
            $existing = CashbookTransaction::query()->where('idempotency_key', $data['idempotency_key'])->first();
            $amount = $this->formatMinor($this->toMinor($data['amount']));
            if ($existing) {
                return $this->existingModulePosting($existing, $data, $sourceType, $amount);
            }

            $this->categories->findActiveForDirection((int) $data['category_id'], $data['direction']);
            if ($cashbook->status !== Cashbook::STATUS_ACTIVE) {
                throw ValidationException::withMessages(['cashbook_id' => 'An active cashbook is required.']);
            }

            $reference = $this->newReference();
            $transaction = $cashbook->transactions()->create([
                'category_id' => $data['category_id'],
                'reference' => $reference,
                'external_reference' => $data['external_reference'] ?? null,
                'idempotency_key' => $data['idempotency_key'],
                'business_date' => $data['business_date'],
                'direction' => $data['direction'],
                'amount' => $amount,
                'description' => trim($data['description']),
                'source_type' => $sourceType,
                'status' => CashbookTransaction::STATUS_CONFIRMED,
                'created_by_id' => $data['created_by_id'] ?? $actor->id,
                'confirmed_by_id' => $actor->id,
                'confirmed_at' => now(),
                'version' => 1,
            ]);

            $this->assertPostable($transaction, $cashbook, $actor);
            $this->postLedgerEntry($cashbook, $reference, $transaction->business_date->toDateString(),
                $transaction->description, $sourceType, $transaction->direction, $transaction->amount, $actor, (int) $transaction->category_id);

            return $transaction->load(['cashbook', 'category', 'ledgerEntry.category', 'reversedByTransaction']);
        });
    }

    /** @param array<string, mixed> $data */
    private function existingModulePosting(CashbookTransaction $existing, array $data, string $sourceType, string $amount): CashbookTransaction
    {
        if ($existing->source_type !== $sourceType ||
            (int) $existing->cashbook_id !== (int) $data['cashbook_id'] ||
            (int) $existing->category_id !== (int) $data['category_id'] ||
            $existing->direction !== $data['direction'] ||
            $existing->business_date->toDateString() !== $data['business_date'] ||
            $this->toMinor($existing->amount) !== $this->toMinor($amount) ||
            $existing->description !== trim($data['description']) ||
            $existing->external_reference !== ($data['external_reference'] ?? null)) {
            throw ValidationException::withMessages(['idempotency_key' => 'This idempotency key was already used for different cash posting data.']);
        }
        if ($existing->status !== CashbookTransaction::STATUS_CONFIRMED) {
            throw ValidationException::withMessages(['idempotency_key' => 'This cash posting key is already associated with a non-confirmed transaction.']);
        }

        return $existing->load(['cashbook', 'category', 'ledgerEntry.category', 'reversedByTransaction']);
    }

    public function reverseForModule(CashbookTransaction $transaction, string $sourceType, string $reason, User $actor): CashbookTransaction
    {
        return DB::transaction(function () use ($transaction, $sourceType, $reason, $actor): CashbookTransaction {
            $transaction = CashbookTransaction::query()->with(['ledgerEntry', 'category.reversalCategory'])->lockForUpdate()->findOrFail($transaction->id);
            $cashbook = app(FinancialControlService::class)->lockCashbook($transaction->cashbook_id, $actor);
            $this->cashbooks->assertBranchAccess($cashbook->branch, $actor);

            if ($transaction->source_type !== $sourceType) {
                throw ValidationException::withMessages(['transaction' => 'This transaction must be reversed through its owning module.']);
            }
            if ($transaction->status !== CashbookTransaction::STATUS_CONFIRMED || $transaction->reversedByTransaction()->exists()) {
                throw ValidationException::withMessages(['transaction' => 'Only confirmed, unreversed transactions can be reversed.']);
            }

            $reverseDirection = $transaction->direction === 'in' ? 'out' : 'in';
            $reverseCategory = $transaction->category?->reversalCategory;
            if (! $reverseCategory || $reverseCategory->status !== CashLedgerCategory::STATUS_ACTIVE || $reverseCategory->direction !== $reverseDirection) {
                throw ValidationException::withMessages(['category_id' => 'Configure an active opposite-direction reversal category before reversing this transaction.']);
            }

            $reference = $this->newReference();
            $reversal = $cashbook->transactions()->create([
                'category_id' => $reverseCategory->id,
                'reference' => $reference,
                'business_date' => $this->controls->businessDate((int) $cashbook->branch_id),
                'direction' => $reverseDirection,
                'amount' => $transaction->amount,
                'description' => 'Reversal of '.$transaction->reference.': '.trim($reason),
                'source_type' => $sourceType.'_reversal',
                'status' => CashbookTransaction::STATUS_CONFIRMED,
                'created_by_id' => $transaction->created_by_id,
                'confirmed_by_id' => $actor->id,
                'confirmed_at' => now(),
                'reverses_transaction_id' => $transaction->id,
                'version' => 1,
            ]);

            $this->assertPostable($reversal, $cashbook, $actor);
            $this->postLedgerEntry($cashbook, $reference, $reversal->business_date->toDateString(),
                $reversal->description, $sourceType.'_reversal', $reverseDirection, $reversal->amount, $actor,
                (int) $reverseCategory->id, $transaction->ledgerEntry?->id);

            $transaction->status = CashbookTransaction::STATUS_REVERSED;
            $transaction->reversed_by_id = $actor->id;
            $transaction->reversed_at = now();
            $transaction->reversal_reason = trim($reason);
            $transaction->version++;
            $transaction->save();

            return $reversal->load(['cashbook', 'category', 'ledgerEntry.category', 'reversedByTransaction']);
        });
    }

    public function reverse(CashbookTransaction $transaction, string $reason, User $actor): CashbookTransaction
    {
        return DB::transaction(function () use ($transaction, $reason, $actor): CashbookTransaction {
            $transaction = CashbookTransaction::query()->with('ledgerEntry')->lockForUpdate()->findOrFail($transaction->id);
            $cashbook = app(FinancialControlService::class)->lockCashbook($transaction->cashbook_id, $actor);
            $this->cashbooks->assertBranchAccess($cashbook->branch, $actor);

            if ($transaction->source_type !== 'manual') {
                throw ValidationException::withMessages(['transaction' => 'Transactions owned by another module must be reversed through that module.']);
            }
            if ($transaction->status !== CashbookTransaction::STATUS_CONFIRMED) {
                throw ValidationException::withMessages(['transaction' => 'Only confirmed transactions can be reversed.']);
            }
            if ($transaction->reversedByTransaction()->exists()) {
                throw ValidationException::withMessages(['transaction' => 'This transaction has already been reversed.']);
            }

            $reverseDirection = $transaction->direction === 'in' ? 'out' : 'in';
            $originalCategory = $this->categories->findActiveForDirection((int) $transaction->category_id, $transaction->direction);
            $reverseCategory = $originalCategory->reversalCategory;
            if (! $reverseCategory || $reverseCategory->status !== CashLedgerCategory::STATUS_ACTIVE || $reverseCategory->direction !== $reverseDirection) {
                throw ValidationException::withMessages(['transaction' => 'Set an active opposite-direction reversal category before reversing this transaction.']);
            }
            $reference = $this->newReference();
            $reversal = $cashbook->transactions()->create([
                'category_id' => $reverseCategory->id,
                'reference' => $reference,
                'business_date' => $this->controls->businessDate((int) $cashbook->branch_id),
                'direction' => $reverseDirection,
                'amount' => $transaction->amount,
                'description' => 'Reversal of '.$transaction->reference.': '.trim($reason),
                'source_type' => 'manual_reversal',
                'status' => CashbookTransaction::STATUS_CONFIRMED,
                'created_by_id' => $transaction->created_by_id,
                'confirmed_by_id' => $actor->id,
                'confirmed_at' => now(),
                'reverses_transaction_id' => $transaction->id,
                'version' => 1,
            ]);

            $this->assertPostable($reversal, $cashbook, $actor);
            $this->postLedgerEntry(
                $cashbook,
                $reference,
                $reversal->business_date->toDateString(),
                $reversal->description,
                'manual_reversal',
                $reverseDirection,
                $reversal->amount,
                $actor,
                $reverseCategory->id,
                $transaction->ledgerEntry?->id
            );

            $transaction->status = CashbookTransaction::STATUS_REVERSED;
            $transaction->reversed_by_id = $actor->id;
            $transaction->reversed_at = now();
            $transaction->reversal_reason = trim($reason);
            $transaction->version++;
            $transaction->save();

            return $reversal->refresh()->load(['cashbook', 'category', 'ledgerEntry.category', 'reversedByTransaction']);
        });
    }

    private function assertPostable(CashbookTransaction $transaction, Cashbook $cashbook, User $actor): void
    {
        $this->controls->assertPosting($transaction, $cashbook, $actor);
        if ($cashbook->status !== Cashbook::STATUS_ACTIVE) {
            throw ValidationException::withMessages(['cashbook_id' => 'Cashbook is inactive.']);
        }
        if ($transaction->business_date->lt($cashbook->effective_date)) {
            throw ValidationException::withMessages(['business_date' => 'Transaction date cannot be before the cashbook effective date.']);
        }
        if ($this->toMinor($transaction->amount) <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be greater than zero.']);
        }
        if ($transaction->direction === 'out' && $this->currentBalanceMinor($cashbook) < $this->toMinor($transaction->amount)) {
            throw ValidationException::withMessages(['amount' => 'The cashbook does not have enough balance for this payment.']);
        }
    }

    private function postLedgerEntry(
        Cashbook $cashbook,
        string $reference,
        string $date,
        string $description,
        string $source,
        string $direction,
        string $amount,
        User $actor,
        int $categoryId,
        ?int $reversalOfEntryId = null
    ): CashbookLedgerEntry {
        $previousBalance = $this->currentBalanceMinor($cashbook);
        $minor = $this->toMinor($amount);
        $balance = $direction === 'in' ? $previousBalance + $minor : $previousBalance - $minor;
        if ($balance < 0) {
            throw ValidationException::withMessages(['amount' => 'The transaction would create a negative cashbook balance.']);
        }
        if ($balance > 999999999999999999) {
            throw ValidationException::withMessages(['amount' => 'The resulting cashbook balance exceeds the supported monetary range.']);
        }

        return $cashbook->entries()->create([
            'report_treatment' => $reversalOfEntryId
                ? CashbookLedgerEntry::query()->with('classification')->findOrFail($reversalOfEntryId)->effectiveTreatment()
                : (in_array($source, ['staff_advance_disbursement', 'staff_advance_repayment', 'cashbook_transfer'], true)
                    ? 'excluded' : CashLedgerCategory::query()->findOrFail($categoryId)->report_treatment),
            'reference' => $reference,
            'entry_date' => $date,
            'description' => $description,
            'source_type' => $source,
            'direction' => $direction,
            'category_id' => $categoryId,
            'amount' => $this->formatMinor($minor),
            'running_balance' => $this->formatMinor($balance),
            'cashbook_transaction_id' => CashbookTransaction::query()->where('reference', $reference)->value('id'),
            'reversal_of_entry_id' => $reversalOfEntryId,
            'created_by_id' => $actor->id,
        ]);
    }

    private function currentBalanceMinor(Cashbook $cashbook): int
    {
        return $this->toMinor($cashbook->entries()->orderByDesc('id')->lockForUpdate()->value('running_balance') ?? $cashbook->opening_balance);
    }

    private function newReference(): string
    {
        return 'CBT-'.Str::upper((string) Str::ulid());
    }

    private function normalizeReference(?string $reference): ?string
    {
        $reference = trim((string) $reference);

        return $reference === '' ? null : $reference;
    }

    private function toMinor(string|int|float $amount): int
    {
        $value = trim((string) $amount);
        if (! preg_match('/^(\d{1,16})(?:\.(\d{1,2}))?$/', $value, $matches)) {
            throw ValidationException::withMessages(['amount' => 'Amount must be a non-negative value with at most two decimal places.']);
        }

        return ((int) $matches[1] * 100) + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    private function formatMinor(int $minor): string
    {
        return intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }
}
