<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Cards a customer chose to keep for later top-ups (bank scenario B, CIT only, no MIT).
        // Only CyberSource TMS token ids and what PCI lets us show: never the card number.
        Schema::create('saved_payment_cards', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32)->default('cybersource');
            // pending (0.00 verification started) | active | failed | deleted
            $table->string('status', 16)->default('pending');
            // Our clientReferenceInformation.code of the 0.00 Account Verification.
            $table->string('provider_reference', 64)->unique();
            $table->string('verification_id', 64)->nullable();
            // TMS tokens: one customer per user, one payment instrument per card.
            $table->string('customer_id', 64)->nullable()->index();
            $table->string('payment_instrument_id', 64)->nullable();
            $table->string('instrument_identifier_id', 64)->nullable();
            $table->string('card_brand', 16)->nullable();
            $table->string('card_last4', 4)->nullable();
            $table->string('expiration_month', 2)->nullable();
            $table->string('expiration_year', 4)->nullable();
            // Default instrument of the TMS customer, as we last set it at CyberSource.
            $table->boolean('is_default')->default(false);
            $table->json('raw')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->unique(['customer_id', 'payment_instrument_id']);
        });

        Schema::table('payment_top_ups', function (Blueprint $table): void {
            $table->foreignId('saved_payment_card_id')->nullable()->after('billing_address_id')
                ->constrained('saved_payment_cards')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payment_top_ups', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('saved_payment_card_id');
        });

        Schema::dropIfExists('saved_payment_cards');
    }
};
