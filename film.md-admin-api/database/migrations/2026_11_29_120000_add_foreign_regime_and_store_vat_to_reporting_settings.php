<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two reporting rules made configurable (calculation engine v4), additive only — existing rows
 * keep today's behaviour through the defaults:
 *  - foreign_country_regime: how a sale delivered to a known foreign country is taxed
 *    (export = 0% VAT, as until now; domestic = VAT as in RM; unvalidated = not classified until checked).
 *    A viewer abroad is not presumed to be an export: online access may be taxed differently.
 *  - store_remits_vat: the App Store collects and remits the VAT of its sales itself, so that VAT
 *    is already inside the store's deduction and must not be deducted a second time (false = as until now).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reporting_settings_versions', function (Blueprint $table): void {
            if (! Schema::hasColumn('reporting_settings_versions', 'foreign_country_regime')) {
                $table->string('foreign_country_regime', 16)->default('export')->after('unknown_country_regime');
            }
            if (! Schema::hasColumn('reporting_settings_versions', 'store_remits_vat')) {
                $table->boolean('store_remits_vat')->default(false)->after('bonus_in_vat_base');
            }
        });
    }

    public function down(): void
    {
        Schema::table('reporting_settings_versions', function (Blueprint $table): void {
            $table->dropColumn(['foreign_country_regime', 'store_remits_vat']);
        });
    }
};
