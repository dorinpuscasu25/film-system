<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An invitation sent for a titular remembers it, so accepting links the new account to that
 * titular directly (not only by matching the email, which may change meanwhile).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('invitations', 'content_creator_id')) {
            Schema::table('invitations', function (Blueprint $table): void {
                $table->foreignId('content_creator_id')->nullable()->after('invited_by')->constrained('content_creators')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::table('invitations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('content_creator_id');
        });
    }
};
