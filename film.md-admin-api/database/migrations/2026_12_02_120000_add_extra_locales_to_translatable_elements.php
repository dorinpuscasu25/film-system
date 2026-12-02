<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Genres/collections/tags (taxonomies), menus (their items follow the menu), CMS pages and home
 * sections (their hero slides follow the section) can get texts in extra languages, element by
 * element, as titles already can. The list says which; the texts stay in the translatable fields.
 */
return new class extends Migration
{
    private const TABLES = ['taxonomies', 'menus', 'cms_pages', 'home_page_sections'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasColumn($table, 'extra_locales')) {
                Schema::table($table, fn (Blueprint $t) => $t->json('extra_locales')->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('extra_locales'));
        }
    }
};
