<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Some titles carry texts in languages beyond the site's ro/ru/en (e.g. a documentary
     * with a German description). The list says which extra languages a title has; the texts
     * live in the existing translatable JSON columns under those language codes.
     */
    public function up(): void
    {
        Schema::table('contents', function (Blueprint $table): void {
            $table->json('extra_locales')->nullable()->after('default_locale');
        });
    }

    public function down(): void
    {
        Schema::table('contents', function (Blueprint $table): void {
            $table->dropColumn('extra_locales');
        });
    }
};
