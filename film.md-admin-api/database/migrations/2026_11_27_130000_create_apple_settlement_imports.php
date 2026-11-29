<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Apple's monthly financial report, imported to replace the estimated App Store commission (spec §8.2, Î4). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('apple_settlement_imports', function (Blueprint $table): void {
            $table->id();
            $table->string('month', 7);
            $table->string('file_name')->nullable();
            $table->string('partner_currency', 3)->nullable();
            $table->decimal('partner_share_total', 14, 4)->default(0);
            $table->decimal('received_mdl', 14, 2)->default(0);
            $table->decimal('effective_rate', 14, 6)->default(0);
            $table->json('products')->nullable();
            $table->unsignedInteger('matched_lots')->default(0);
            $table->unsignedInteger('revalued_sales')->default(0);
            $table->unsignedInteger('regularised_sales')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('apple_settlement_imports');
    }
};
