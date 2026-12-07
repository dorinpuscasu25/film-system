<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every call to CyberSource, redacted (no card data, no personal data, no JWTs): the evidence
        // Victoriabank asks for per test case (request, response, bank ids), exported by payments:evidence.
        Schema::create('cybersource_api_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_id', 32)->unique();
            $table->foreignId('payment_top_up_id')->nullable()->constrained()->nullOnDelete();
            // api | api-error | api-unknown | verified-uc-result | 3ds-challenge-return
            $table->string('operation', 32);
            $table->string('http_method', 8)->nullable();
            $table->string('path', 255)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            // clientReferenceInformation.code of the request, or of the answer.
            $table->string('reference', 64)->nullable()->index();
            // The CyberSource id this event is about (the new id in a 201, or the id in the path).
            $table->string('request_id', 64)->nullable()->index();
            $table->string('environment', 16)->nullable();
            $table->string('correlation_method', 32)->nullable();
            $table->json('request')->nullable();
            $table->json('response')->nullable();
            $table->timestamp('recorded_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cybersource_api_events');
    }
};
