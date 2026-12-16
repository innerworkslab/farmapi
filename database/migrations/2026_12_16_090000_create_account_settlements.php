<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_settlements', function (Blueprint $table): void {
            $table->id();
            $table->string('account_type', 16);
            $table->unsignedBigInteger('account_id');
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('cashbook_id')->constrained()->restrictOnDelete();
            $table->foreignId('cashbook_transaction_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->char('currency_code', 3);
            $table->decimal('amount', 18, 2);
            $table->date('business_date');
            $table->string('idempotency_key', 100)->unique();
            $table->string('state', 16)->default('confirmed');
            $table->text('reversal_reason')->nullable();
            $table->foreignId('created_by_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['account_type', 'account_id', 'branch_id'], 'account_settlement_lookup');
        });
        Schema::create('account_settlement_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_settlement_id')->constrained()->restrictOnDelete();
            $table->string('target_type', 16);
            $table->unsignedBigInteger('target_id')->nullable();
            $table->decimal('amount', 18, 2);
            $table->timestamps();
            $table->index(['target_type', 'target_id'], 'account_allocation_target');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_settlement_allocations');
        Schema::dropIfExists('account_settlements');
    }
};
