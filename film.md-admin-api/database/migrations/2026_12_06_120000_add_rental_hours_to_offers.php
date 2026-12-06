<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A rental can last a number of hours instead of days ("12 ore"). A rental sets exactly one of
 * `rental_days` / `rental_hours`; sales keep the hours they were bought with.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offers', function (Blueprint $table): void {
            $table->unsignedInteger('rental_hours')->nullable()->after('rental_days');
        });

        Schema::table('reporting_sales', function (Blueprint $table): void {
            $table->unsignedInteger('rental_hours')->nullable()->after('rental_days');
        });
    }

    public function down(): void
    {
        Schema::table('offers', function (Blueprint $table): void {
            $table->dropColumn('rental_hours');
        });

        Schema::table('reporting_sales', function (Blueprint $table): void {
            $table->dropColumn('rental_hours');
        });
    }
};
