<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Promovat" / "În trend" are gone: titles show only the badges set in the taxonomy, and home
 * sections no longer filter on those flags. Drops both columns and the two keys from the home
 * sections' rule filters.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('home_page_sections')->whereNotNull('rule_filters')->orderBy('id')->each(function ($section): void {
            $filters = json_decode((string) $section->rule_filters, true);
            if (! is_array($filters) || ! array_intersect_key($filters, ['featured_only' => 1, 'trending_only' => 1])) {
                return;
            }
            unset($filters['featured_only'], $filters['trending_only']);
            DB::table('home_page_sections')->where('id', $section->id)->update(['rule_filters' => json_encode($filters)]);
        });

        Schema::table('contents', function (Blueprint $table): void {
            $table->dropIndex(['is_featured', 'status']);
        });
        Schema::table('contents', function (Blueprint $table): void {
            $table->dropColumn(['is_featured', 'is_trending']);
        });
    }

    public function down(): void
    {
        Schema::table('contents', function (Blueprint $table): void {
            $table->boolean('is_featured')->default(false);
            $table->boolean('is_trending')->default(false);
        });
    }
};
