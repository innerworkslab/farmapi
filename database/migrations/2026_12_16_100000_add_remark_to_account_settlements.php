<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_settlements', function (Blueprint $table): void {
            $table->text('remark')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('account_settlements', function (Blueprint $table): void {
            $table->dropColumn('remark');
        });
    }
};
