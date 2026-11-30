<?php

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Services\GoogleMerchantFeedService;
use App\Services\PriceCampaignService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

beforeEach(function () {
    $seller = User::factory()->create(['role' => 'seller']);
    $this->store = Store::create([
        'user_id' => $seller->id,
        'store_name' => 'Atelier Safi',
        'slug' => 'atelier-safi',
    ]);
});

function campaignPiece(array $attributes = []): Product
{
    static $n = 0;
    $n++;

    return Product::create(array_merge([
        'store_id' => test()->store->id,
        'name' => "Jarre {$n}",
        'slug' => "jarre-{$n}-".Str::random(5),
        'base_price' => 1000,
        'professional_price' => 800,
        'stock' => 4,
        'status' => 'published',
        'visibility' => 'both',
    ], $attributes));
}

function campaignVariant(Product $product, array $attributes = []): ProductVariant
{
    return ProductVariant::create(array_merge([
        'product_id' => $product->id,
        'sku' => 'SKU-'.Str::random(6),
        'stock' => 2,
        'position' => 0,
        'is_active' => true,
    ], $attributes));
}

test('every product is sold 30% below its list price on both price lists', function () {
    $product = campaignPiece();

    app(PriceCampaignService::class)->apply('test', 30);

    $product->refresh();
    // The CEO's example: 1000 normal, 800 pro → 700 and 560.
    expect($product->sale_price)->toBe('700.00')
        ->and($product->professional_sale_price)->toBe('560.00')
        ->and($product->base_price)->toBe('1000.00')
        ->and($product->professional_price)->toBe('800.00')
        ->and($product->priceFor(Product::AUDIENCE_INDIVIDUAL))->toBe(700.0)
        ->and($product->priceFor(Product::AUDIENCE_PROFESSIONAL))->toBe(560.0);
});

test('an existing promo price is replaced by the campaign price', function () {
    $product = campaignPiece(['sale_price' => 900, 'professional_sale_price' => 500]);

    app(PriceCampaignService::class)->apply('test', 30);

    $product->refresh();
    expect($product->sale_price)->toBe('700.00')
        ->and($product->professional_sale_price)->toBe('560.00');
});

test('new prices are rounded to the whole dirham', function () {
    $product = campaignPiece(['base_price' => 375, 'professional_price' => 999]);

    app(PriceCampaignService::class)->apply('test', 30);

    $product->refresh();
    expect($product->sale_price)->toBe('263.00')
        ->and($product->professional_sale_price)->toBe('699.00');
});

test('a product with no pro price gets no pro sale price, and pro buyers get the retail discount', function () {
    $product = campaignPiece(['professional_price' => null, 'professional_sale_price' => null]);

    app(PriceCampaignService::class)->apply('test', 30);

    $product->refresh();
    expect($product->professional_sale_price)->toBeNull()
        ->and($product->priceFor(Product::AUDIENCE_PROFESSIONAL))->toBe(700.0);
});

test('drafts and unpublished products are discounted too, unpriced ones are left alone', function () {
    $draft = campaignPiece(['status' => 'draft']);
    $unpriced = campaignPiece(['base_price' => null, 'professional_price' => null, 'status' => 'draft']);

    $report = app(PriceCampaignService::class)->apply('test', 30);

    expect($draft->refresh()->sale_price)->toBe('700.00')
        ->and($unpriced->refresh()->sale_price)->toBeNull()
        ->and($report['skipped'])->toBe(1);
});

test('a variant with its own price has that price lowered by 30%', function () {
    $product = campaignPiece(['has_variants' => true]);
    $own = campaignVariant($product, ['price_override' => 1200, 'professional_price_override' => 900]);
    $inherits = campaignVariant($product);

    app(PriceCampaignService::class)->apply('test', 30);

    expect($own->refresh()->price_override)->toBe('840.00')
        ->and($own->professional_price_override)->toBe('630.00')
        ->and($own->priceFor('individual'))->toBe(840.0)
        // A variant without its own price follows the product's discount.
        ->and($inherits->refresh()->price_override)->toBeNull()
        ->and($inherits->priceFor('individual'))->toBe(700.0);
});

test('running the discount twice does not discount twice', function () {
    $product = campaignPiece(['has_variants' => true]);
    $variant = campaignVariant($product, ['price_override' => 1000]);

    $service = app(PriceCampaignService::class);
    $service->apply('test', 30);
    $service->apply('test', 30);

    expect($product->refresh()->sale_price)->toBe('700.00')
        ->and($variant->refresh()->price_override)->toBe('700.00');
});

test('a dry run writes nothing', function () {
    $product = campaignPiece(['sale_price' => 900]);

    $report = app(PriceCampaignService::class)->apply('test', 30, dryRun: true);

    expect($report['products'])->toBe(1)
        ->and($product->refresh()->sale_price)->toBe('900.00')
        ->and(app(PriceCampaignService::class)->isApplied('test'))->toBeFalse();
});

test('restore puts back exactly the prices from before the campaign, even after two runs', function () {
    $promo = campaignPiece(['sale_price' => 900, 'professional_sale_price' => 750]);
    $plain = campaignPiece();
    $variant = campaignVariant($plain, ['price_override' => 1200, 'professional_price_override' => null]);

    $service = app(PriceCampaignService::class);
    $service->apply('test', 30);
    $service->apply('test', 30);
    $service->restore('test');

    expect($promo->refresh()->sale_price)->toBe('900.00')
        ->and($promo->professional_sale_price)->toBe('750.00')
        ->and($plain->refresh()->sale_price)->toBeNull()
        ->and($plain->professional_sale_price)->toBeNull()
        ->and($variant->refresh()->price_override)->toBe('1200.00')
        ->and($variant->professional_price_override)->toBeNull()
        ->and($service->isApplied('test'))->toBeFalse();
});

test('the commands apply and restore without asking when forced', function () {
    $product = campaignPiece();

    $this->artisan('prices:discount', ['--campaign' => 'cli', '--force' => true])->assertSuccessful();
    expect($product->refresh()->sale_price)->toBe('700.00');

    $this->artisan('prices:restore', ['--campaign' => 'cli', '--force' => true])->assertSuccessful();
    expect($product->refresh()->sale_price)->toBeNull();
});

test('declining the confirmation writes nothing', function () {
    $product = campaignPiece();

    $this->artisan('prices:discount', ['--campaign' => 'cli'])
        ->expectsConfirmation('Apply these prices now?', 'no')
        ->assertSuccessful();

    expect($product->refresh()->sale_price)->toBeNull();
});

test('the cached Google feed is dropped so it carries the new prices', function () {
    campaignPiece();
    Cache::put(GoogleMerchantFeedService::CACHE_KEY.'fr', 'old feed', 3600);

    app(PriceCampaignService::class)->apply('test', 30);
    expect(Cache::has(GoogleMerchantFeedService::CACHE_KEY.'fr'))->toBeFalse();

    Cache::put(GoogleMerchantFeedService::CACHE_KEY.'fr', 'old feed', 3600);
    app(PriceCampaignService::class)->restore('test');
    expect(Cache::has(GoogleMerchantFeedService::CACHE_KEY.'fr'))->toBeFalse();
});
