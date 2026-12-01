<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Products get their English and Arabic text.
 *
 * `name` and `description` stay the French source — what the desk writes, and
 * what parcels, customs and the back office keep reading. `translations`
 * holds the other languages, keyed by locale (see Product::nameFor()):
 *
 *     { "en": { "name": …, "description": …, "options": { "Rouge": "Red" }, "source": "<hash>" },
 *       "ar": { … } }
 *
 * `options` translates the variant values (and the axis names the desk typed
 * itself) once per product, keyed by their French text, because the option
 * rows are rewritten on every save. `source` fingerprints the French text the
 * translation was made from, so an edit to the French marks it outdated.
 *
 * `product_translation_batches` remembers the Message Batches sent to Claude
 * by `products:translate`, until `products:translate-collect` has written
 * their results back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('translations')->nullable();
        });

        Schema::create('product_translation_batches', function (Blueprint $table) {
            $table->id();
            $table->string('batch_id')->unique();
            // submitted → collected (results written) or failed (expired, cancelled).
            $table->string('status')->default('submitted');
            $table->unsignedInteger('requested');
            $table->unsignedInteger('applied')->default(0);
            // Errored, refused, or the French changed while the batch ran.
            $table->unsignedInteger('skipped')->default(0);
            $table->timestamp('collected_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_translation_batches');

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('translations');
        });
    }
};
