<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `name` stays the internal admin name ("Plus Moldova", "Plus România"); `display_name` is what
 * the website and apps show ("Plus"), and `color` tints the plan's price cards there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('price_plans', function (Blueprint $table): void {
            $table->string('display_name')->nullable()->after('name');
            $table->string('color', 7)->nullable()->after('display_name');
        });

        DB::table('price_plans')->whereNull('display_name')->update(['display_name' => DB::raw('name')]);
    }

    public function down(): void
    {
        Schema::table('price_plans', function (Blueprint $table): void {
            $table->dropColumn(['display_name', 'color']);
        });
    }
};
