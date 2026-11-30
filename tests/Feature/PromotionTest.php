<?php

use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config()->set('hirfaty.promotion', [
        'enabled' => true,
        'id' => 'year-end-2026',
        'percent' => 30,
        'starts_at' => '2026-12-01 00:00:00',
        'ends_at' => '2026-12-31 23:59:59',
    ]);

    // Mid-campaign, in Casablanca.
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'Africa/Casablanca'));

    $seller = User::factory()->create(['role' => 'seller']);
    $this->store = Store::create([
        'user_id' => $seller->id,
        'store_name' => 'Atelier Salé',
        'slug' => 'atelier-sale',
    ]);
});

function promoPiece(array $attributes = []): Product
{
    static $n = 0;
    $n++;

    return Product::create(array_merge([
        'store_id' => test()->store->id,
        'name' => "Pouf {$n}",
        'slug' => "pouf-{$n}-".Str::random(5),
        'base_price' => 1000,
        'stock' => 3,
        'status' => 'published',
        'visibility' => 'both',
    ], $attributes));
}

// ── The campaign is announced only within its dates ──────────────────

test('the running campaign is shared with every storefront page', function () {
    promoPiece(['sale_price' => 700]);

    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('promotion.id', 'year-end-2026')
            ->where('promotion.percent', 30)
            ->where('promotion.has_offers', true)
            ->where('promotion.ends_at', fn ($endsAt) => str_starts_with($endsAt, '2026-12-31T23:59:59'))
        );
});

test('nothing is announced before the campaign starts or after it ends', function (string $moment) {
    $this->travelTo(CarbonImmutable::parse($moment, 'Africa/Casablanca'));

    $this->get(route('home'))
        ->assertInertia(fn (Assert $page) => $page->where('promotion', null));
})->with([
    'the day before' => '2026-11-30 23:59:00',
    'a minute after the end' => '2027-01-01 00:00:30',
]);

test('the dates are read in Moroccan time, not UTC', function () {
    // 23:30 UTC on the 31st is already 00:30 on 1 January in Casablanca.
    $this->travelTo(CarbonImmutable::parse('2026-12-31 23:30:00', 'UTC'));

    $this->get(route('home'))
        ->assertInertia(fn (Assert $page) => $page->where('promotion', null));
});

test('a campaign switched off is not announced, whatever its dates', function () {
    config()->set('hirfaty.promotion.enabled', false);

    $this->get(route('home'))
        ->assertInertia(fn (Assert $page) => $page->where('promotion', null));
});

test('the call to action falls back to the whole catalogue when nothing is discounted', function () {
    promoPiece();
    // A "sale" price that is not below the list price is no discount.
    promoPiece(['sale_price' => 1000]);

    $this->get(route('home'))
        ->assertInertia(fn (Assert $page) => $page->where('promotion.has_offers', false));
});

// ── The catalogue's "Promotions" filter ──────────────────────────────

test('the promotions filter lists only the pieces sold below their list price', function () {
    promoPiece(['name' => 'Discounted', 'sale_price' => 700]);
    promoPiece(['name' => 'Full price']);
    promoPiece(['name' => 'Sale price at list', 'sale_price' => 1000]);

    $this->get(route('products.index', ['promo' => 1]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('buyer/products/index')
            ->has('products', 1)
            ->where('products.0.name', 'Discounted')
            ->where('filters.promo', true)
            ->where('hasOffers', true)
        );
});

test('without the filter the whole catalogue is listed', function () {
    promoPiece(['sale_price' => 700]);
    promoPiece();

    $this->get(route('products.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('products', 2)
            ->where('filters.promo', false)
        );
});

test('the filter keeps unpublished pieces out', function () {
    promoPiece(['name' => 'Draft on sale', 'sale_price' => 500, 'status' => 'draft']);

    $this->get(route('products.index', ['promo' => 1]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('products', 0)
            ->where('hasOffers', false)
        );
});

test('on the trade list a discounted trade price counts as a promotion too', function () {
    promoPiece([
        'name' => 'Trade discount',
        'professional_price' => 800,
        'professional_sale_price' => 600,
    ]);

    // A retail visitor is not shown trade discounts.
    $this->get(route('products.index', ['promo' => 1]))
        ->assertInertia(fn (Assert $page) => $page->has('products', 0));

    $this->actingAs(proBuyer())
        ->get(route('products.index', ['promo' => 1]))
        ->assertInertia(fn (Assert $page) => $page
            ->has('products', 1)
            ->where('products.0.name', 'Trade discount')
        );
});
