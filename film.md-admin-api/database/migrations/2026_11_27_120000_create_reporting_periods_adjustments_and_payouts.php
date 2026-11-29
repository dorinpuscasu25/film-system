<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Closed months, regularisations and payouts to titulari (spec §14.5, §16.15, §16.17):
 *  - a closed month is frozen: its sales are never recalculated again;
 *  - a later change to one of its sales (a return, Apple's final settlement) is booked as a
 *    regularisation in the month it happens;
 *  - payouts record what was actually transferred, so balances carry over between months.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reporting_periods', function (Blueprint $table): void {
            $table->id();
            $table->string('month', 7)->unique();                // YYYY-MM
            $table->string('status', 16)->default('open');        // open | closed
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('statements')->nullable();               // per-titular statement at closing
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('reporting_adjustments', function (Blueprint $table): void {
            $table->id();
            $table->string('month', 7);                            // the month the regularisation is reported in
            $table->string('kind', 32);                            // purchase_return | apple_settlement | apple_refund | manual
            $table->foreignId('reporting_sale_id')->nullable()->constrained('reporting_sales')->nullOnDelete();
            $table->foreignId('content_creator_id')->nullable()->constrained('content_creators')->nullOnDelete();
            $table->foreignId('content_id')->nullable()->constrained('contents')->nullOnDelete();
            $table->string('content_title')->nullable();
            $table->string('original_month', 7)->nullable();        // month of the sale it corrects
            // sale-level deltas (on the first row of a sale only)
            foreach (['price', 'bonus', 'refund', 'monetary_net', 'deductions', 'vat_collected'] as $column) {
                $table->decimal("{$column}_amount", 14, 4)->default(0);
            }
            // holder-level deltas
            foreach (['vat_excluded', 'distribution_base', 'remuneration', 'invoice_vat', 'vat_deductible', 'withholding', 'net', 'aggregator_share'] as $column) {
                $table->decimal("{$column}_amount", 14, 4)->default(0);
            }
            $table->string('reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['month', 'content_creator_id']);
        });

        Schema::create('holder_payouts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('content_creator_id')->constrained('content_creators')->cascadeOnDelete();
            $table->string('month', 7);                            // the report month the payout settles
            $table->decimal('amount', 14, 2);
            $table->string('currency', 3)->default('MDL');
            $table->date('paid_at');
            $table->string('reference')->nullable();               // bank transfer reference
            $table->boolean('fiscal_document_received')->default(false); // invoice / act of the titular
            $table->string('fiscal_document_reference')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['content_creator_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('holder_payouts');
        Schema::dropIfExists('reporting_adjustments');
        Schema::dropIfExists('reporting_periods');
    }
};
