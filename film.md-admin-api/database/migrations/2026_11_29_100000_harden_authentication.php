<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Security incident response (2026-11-27): the production admin still used the
 * seeded password, which let an attacker into the admin panel.
 *
 * - every account must pick a new password on its next login;
 * - every existing API token and web session is revoked, so a token the
 *   attacker obtained stops working the moment this migration runs;
 * - one-time codes get an attempt counter so a 6-digit code cannot be brute
 *   forced within its lifetime.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('must_change_password')->default(false)->after('password');
            $table->timestamp('password_changed_at')->nullable()->after('must_change_password');
        });

        Schema::table('email_verification_codes', function (Blueprint $table): void {
            $table->unsignedSmallInteger('attempts')->default(0)->after('consumed_at');
            $table->index(['purpose', 'token_hash']);
        });

        DB::table('users')
            ->where('status', '!=', 'deleted')
            ->update(['must_change_password' => true]);

        DB::table('personal_access_tokens')->delete();

        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->delete();
        }

        if (Schema::hasTable('password_reset_tokens')) {
            DB::table('password_reset_tokens')->delete();
        }

        // Codes issued before the attempt counter existed could be guessed indefinitely.
        DB::table('email_verification_codes')
            ->whereNull('consumed_at')
            ->delete();
    }

    public function down(): void
    {
        Schema::table('email_verification_codes', function (Blueprint $table): void {
            $table->dropIndex(['purpose', 'token_hash']);
            $table->dropColumn('attempts');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['must_change_password', 'password_changed_at']);
        });
    }
};
