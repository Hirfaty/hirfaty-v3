<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a product's translation was handed to the queue — set on save, cleared
 * when the job finishes or gives up. While it is set (and recent) the admin
 * sees "traduction en cours" on the product (Product::isTranslating()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->timestamp('translation_queued_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('translation_queued_at');
        });
    }
};
