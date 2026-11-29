<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Where the money of a top-up came from, as the customer chose it: card, Apple Pay,
        // Google Pay, MIA, legacy MAIB card. Brand + last 4 digits only (PCI-safe).
        Schema::table('payment_top_ups', function (Blueprint $table): void {
            $table->string('channel', 32)->nullable()->after('payment_method');
            $table->string('card_brand', 16)->nullable()->after('channel');
            $table->string('card_last4', 4)->nullable()->after('card_brand');
            $table->index(['channel', 'status']);
        });

        // refund = sent through the provider's API; manual_refund = done outside the system
        // (e.g. pay.filmoteca.md, which no longer answers); chargeback = the customer's bank took it back.
        Schema::table('payment_refunds', function (Blueprint $table): void {
            $table->string('kind', 32)->default('refund')->after('provider');
            $table->string('external_reference')->nullable()->after('kind');
        });

        DB::table('payment_top_ups')->where('provider', 'pay_filmoteca')->update(['channel' => 'card_legacy']);
        DB::table('payment_top_ups')->where('provider', 'mia')->update(['channel' => 'mia']);
        DB::table('payment_top_ups')->where('provider', 'cybersource')->update(['channel' => 'card']);

        DB::table('payment_top_ups')
            ->where('provider', 'cybersource')
            ->whereNotNull('raw_details')
            ->orderBy('id')
            ->each(function (object $row): void {
                $details = json_decode((string) $row->raw_details, true) ?: [];
                $channel = match ($details['wallet'] ?? null) {
                    'apple_pay' => 'apple_pay',
                    'google_pay' => 'google_pay',
                    default => 'card',
                };
                $brand = match ($details['brand'] ?? null) {
                    'visa' => 'visa',
                    'mastercard' => 'mastercard',
                    default => null,
                };

                DB::table('payment_top_ups')->where('id', $row->id)->update(['channel' => $channel, 'card_brand' => $brand]);
            });
    }

    public function down(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table): void {
            $table->dropColumn(['kind', 'external_reference']);
        });

        Schema::table('payment_top_ups', function (Blueprint $table): void {
            $table->dropIndex(['channel', 'status']);
            $table->dropColumn(['channel', 'card_brand', 'card_last4']);
        });
    }
};
