<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_entitlements', function (Blueprint $table): void {
            // Null on historical purchases: their original expiry remains unchanged.
            $table->timestamp('activation_deadline_at')->nullable()->index();
            $table->timestamp('activated_at')->nullable()->index();
            $table->unsignedInteger('rental_duration_seconds')->nullable();
            $table->timestamp('activation_reminder_sent_at')->nullable();
        });
        Schema::table('playback_sessions', function (Blueprint $table): void {
            $table->foreignId('content_entitlement_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('first_played_at')->nullable()->index();
            $table->timestamp('last_heartbeat_at')->nullable()->index();
            $table->unsignedInteger('play_count')->default(0);
            $table->index(['user_id', 'status', 'last_heartbeat_at'], 'playback_account_lease');
        });
    }

    public function down(): void
    {
        Schema::table('playback_sessions', function (Blueprint $table): void {
            $table->dropIndex('playback_account_lease');
            $table->dropConstrainedForeignId('content_entitlement_id');
            $table->dropColumn(['first_played_at', 'last_heartbeat_at', 'play_count']);
        });
        Schema::table('content_entitlements', function (Blueprint $table): void {
            $table->dropColumn(['activation_deadline_at', 'activated_at', 'rental_duration_seconds', 'activation_reminder_sent_at']);
        });
    }
};
