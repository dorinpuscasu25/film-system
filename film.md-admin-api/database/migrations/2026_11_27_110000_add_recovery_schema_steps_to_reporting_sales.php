<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every step of the recovery schema is kept on the sale and on each holder's share (spec §6, §12),
 * so a report can be audited row by row against the "Calcul tranzacții" sheet of the Excel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reporting_sales', function (Blueprint $table): void {
            $table->decimal('monetary_net_amount', 14, 4)->default(0)->after('revenue_gross_amount');   // V
            $table->decimal('other_deductions_amount', 14, 4)->default(0)->after('fx_cost_amount');
            $table->decimal('vat_base_amount', 14, 4)->default(0)->after('vat_rate');                   // BF
            $table->string('fiscal_regime', 8)->nullable()->after('market');                             // RM | EXPORT | null = not classified
            $table->json('delivery_evidence')->nullable()->after('fiscal_regime');
            $table->string('settlement_status', 16)->default('settled')->after('valuation_status');      // settled | pending
            $table->json('validation_reasons')->nullable()->after('calculation_status');
            $table->decimal('holders_vat_deductible_amount', 14, 4)->default(0)->after('holders_vat_amount');
            $table->decimal('aggregator_result_amount', 14, 4)->default(0)->after('platform_vat_amount');
        });

        Schema::table('reporting_sale_allocations', function (Blueprint $table): void {
            $table->string('tax_residency', 2)->nullable()->after('person_type');
            $table->string('vat_status', 16)->nullable()->after('is_vat_registered');
            $table->boolean('vat_deductible')->nullable()->after('vat_status');
            $table->decimal('invoice_vat_rate', 6, 3)->default(0)->after('vat_deductible');
            $table->decimal('vat_excluded_amount', 14, 4)->default(0)->after('share_percent');            // TVA exclusă din BR
            $table->decimal('distribution_base_amount', 14, 4)->default(0)->after('vat_excluded_amount'); // BR
            $table->decimal('vat_deductible_amount', 14, 4)->default(0)->after('vat_amount');             // TVAd
            $table->decimal('aggregator_share_amount', 14, 4)->default(0)->after('net_payable_amount');   // RA
            $table->string('validation_status', 32)->default('ok')->after('aggregator_share_amount');
        });
    }

    public function down(): void
    {
        Schema::table('reporting_sale_allocations', fn (Blueprint $table) => $table->dropColumn([
            'tax_residency', 'vat_status', 'vat_deductible', 'invoice_vat_rate', 'vat_excluded_amount', 'distribution_base_amount',
            'vat_deductible_amount', 'aggregator_share_amount', 'validation_status',
        ]));
        Schema::table('reporting_sales', fn (Blueprint $table) => $table->dropColumn([
            'monetary_net_amount', 'other_deductions_amount', 'vat_base_amount', 'fiscal_regime', 'delivery_evidence', 'settlement_status',
            'validation_reasons', 'holders_vat_deductible_amount', 'aggregator_result_amount',
        ]));
    }
};
