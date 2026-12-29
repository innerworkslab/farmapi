<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('food_categories')) {
            Schema::create('food_categories', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 100);
                $table->string('normalized_name', 100)->unique();
                $table->string('status', 20)->default('active')->index();
                $table->unsignedInteger('version')->default(1);
                $table->timestamps();
                $table->softDeletes();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('food_categories');
    }
};
