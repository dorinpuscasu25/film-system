<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Menu items now link to a taxonomy term (genre, collection, tag, badge) or a content type as
 * well as a CMS page or a film, and take their label from that target. The `title` and `url`
 * columns stay so older rows (custom URLs, own titles) keep rendering until edited; the admin
 * no longer writes them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_items', function (Blueprint $table): void {
            $table->foreignId('taxonomy_id')->nullable()->after('content_id')->constrained('taxonomies')->nullOnDelete();
            $table->string('content_type', 32)->nullable()->after('taxonomy_id');
        });
    }

    public function down(): void
    {
        Schema::table('menu_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('taxonomy_id');
            $table->dropColumn('content_type');
        });
    }
};
