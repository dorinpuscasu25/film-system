<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Price plans become a real link between a plan and a title (content_price_plan), instead of a
 * price copied onto whatever offer happened to match. A title can carry several plans; while
 * it has any active plan offer its manual offers are hidden (offers.is_hidden_by_plan) but kept,
 * so detaching the last plan brings them back exactly as they were.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_price_plan', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('content_id')->constrained('contents')->cascadeOnDelete();
            $table->foreignId('price_plan_id')->constrained('price_plans')->cascadeOnDelete();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['content_id', 'price_plan_id']);
        });

        Schema::table('offers', function (Blueprint $table): void {
            $table->boolean('is_hidden_by_plan')->default(false)->after('is_active');
        });

        // Every title that already has offers priced by a plan is linked to that plan.
        $links = DB::table('offers')
            ->whereNotNull('price_plan_id')
            ->select('content_id', 'price_plan_id')
            ->distinct()
            ->get();
        $now = now();
        foreach ($links as $link) {
            DB::table('content_price_plan')->insertOrIgnore([
                'content_id' => $link->content_id,
                'price_plan_id' => $link->price_plan_id,
                'sort_order' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // The plan wins: manual offers on those titles are hidden (not deleted).
        $planContentIds = DB::table('offers')
            ->whereNotNull('price_plan_id')
            ->where('is_active', true)
            ->distinct()
            ->pluck('content_id');
        if ($planContentIds->isNotEmpty()) {
            DB::table('offers')
                ->whereNull('price_plan_id')
                ->whereIn('content_id', $planContentIds)
                ->update(['is_hidden_by_plan' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('offers', function (Blueprint $table): void {
            $table->dropColumn('is_hidden_by_plan');
        });

        Schema::dropIfExists('content_price_plan');
    }
};
