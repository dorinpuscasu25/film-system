<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fiscal status as the recovery schema needs it (spec §4): a VAT status with three values plus
 * "not filled in", whether the titular's invoice VAT is deductible for Filmoteca, a payout
 * threshold per titular, a readable titular code, the exploitation models of a contract and the
 * reporting parameters that still await the client's decision (bonus in the VAT base, sales with
 * an unknown delivery country).
 *
 * Existing data is not presumed: a company recorded as "not a VAT payer" only because the old
 * yes/no field defaulted to no becomes "not filled in", and a VAT payer's deductibility is left
 * blank, so the admin confirms both.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('creator_fiscal_profiles', function (Blueprint $table): void {
            $table->string('vat_status', 16)->nullable()->after('tax_residency'); // payer | non_payer | not_applicable | null = not filled in
            $table->boolean('vat_deductible')->nullable()->after('vat_rate');      // the titular's invoice VAT is deductible for Filmoteca
            $table->decimal('min_payout_amount', 14, 2)->nullable()->after('payment_currency');
        });

        Schema::table('content_creators', function (Blueprint $table): void {
            $table->string('code', 16)->nullable()->unique()->after('id');
            $table->string('tax_residency', 2)->default('MD')->after('person_type');
            $table->string('vat_status', 16)->nullable()->after('is_vat_payer');
            $table->boolean('vat_deductible')->nullable()->after('vat_status');
            $table->decimal('invoice_vat_rate', 6, 3)->nullable()->after('vat_deductible');
        });

        Schema::table('creator_contract_versions', function (Blueprint $table): void {
            $table->json('exploitation_models')->nullable()->after('territories');
        });

        Schema::table('reporting_settings_versions', function (Blueprint $table): void {
            $table->decimal('min_payout_amount', 14, 2)->default(1000)->after('domestic_vat_rate');
            $table->boolean('bonus_in_vat_base')->default(false)->after('min_payout_amount');
            $table->string('unknown_country_regime', 16)->default('export')->after('bonus_in_vat_base'); // export | domestic | unvalidated
        });

        DB::table('creator_fiscal_profiles')->where('is_vat_registered', true)->update(['vat_status' => 'payer']);
        DB::table('creator_fiscal_profiles')->where('is_vat_registered', false)->where('person_type', 'PF')->update(['vat_status' => 'not_applicable']);

        DB::table('content_creators')->orderBy('id')->get(['id', 'person_type', 'is_vat_payer'])->each(function (object $holder): void {
            DB::table('content_creators')->where('id', $holder->id)->update([
                'code' => sprintf('T%04d', $holder->id),
                'vat_status' => $holder->is_vat_payer ? 'payer' : ($holder->person_type === 'PF' ? 'not_applicable' : null),
            ]);
        });
        // The holder mirrors its profile in force; copy rate and residency from it.
        DB::table('creator_fiscal_profiles')->where('status', 'active')->whereNull('effective_until')->orderBy('id')->get()
            ->each(function (object $profile): void {
                DB::table('content_creators')->where('id', $profile->content_creator_id)->update([
                    'tax_residency' => $profile->tax_residency ?: 'MD',
                    'vat_status' => $profile->vat_status,
                    'invoice_vat_rate' => $profile->vat_status === 'payer' ? $profile->vat_rate : null,
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('reporting_settings_versions', fn (Blueprint $table) => $table->dropColumn(['min_payout_amount', 'bonus_in_vat_base', 'unknown_country_regime']));
        Schema::table('creator_contract_versions', fn (Blueprint $table) => $table->dropColumn('exploitation_models'));
        Schema::table('content_creators', function (Blueprint $table): void {
            $table->dropUnique(['code']);
            $table->dropColumn(['code', 'tax_residency', 'vat_status', 'vat_deductible', 'invoice_vat_rate']);
        });
        Schema::table('creator_fiscal_profiles', fn (Blueprint $table) => $table->dropColumn(['vat_status', 'vat_deductible', 'min_payout_amount']));
    }
};
