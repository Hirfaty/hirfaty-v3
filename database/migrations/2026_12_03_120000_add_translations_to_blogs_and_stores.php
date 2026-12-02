<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Journal articles and shop presentations in the other languages — see
 * HasTranslatedText. Same idea as `products.translations`, except that the
 * original may be in any language: sellers write their own presentation.
 */
return new class extends Migration
{
    private const TABLES = ['blogs', 'stores'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->json('translations')->nullable();
                $table->timestamp('translation_queued_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['translations', 'translation_queued_at']);
            });
        }
    }
};
