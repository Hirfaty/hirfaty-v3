<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The prices a storewide discount replaced, so it can be undone — see
 * PriceCampaignService.
 *
 * One row per product or variant per campaign, written the first time the
 * campaign touches it and never overwritten: re-running the discount keeps
 * the true pre-campaign prices, and `prices:restore` puts exactly those back.
 *
 * `retail` / `professional` hold, for a product, its old `sale_price` /
 * `professional_sale_price`; for a variant, its old `price_override` /
 * `professional_price_override`. Null is a real value here ("there was none").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_campaign_backups', function (Blueprint $table) {
            $table->id();
            $table->string('campaign', 64);
            // 'product' or 'variant'. A plain string, not an enum — see the
            // Postgres note in add_price_mode_to_orders.
            $table->string('target', 16);
            $table->unsignedBigInteger('target_id');
            $table->decimal('retail', 10, 2)->nullable();
            $table->decimal('professional', 10, 2)->nullable();
            $table->timestamps();

            $table->unique(['campaign', 'target', 'target_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_campaign_backups');
    }
};
