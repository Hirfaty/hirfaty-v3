<?php

use Carbon\CarbonImmutable;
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
});

test('the running campaign is shared with every storefront page', function (string $route) {
    $this->get(route($route))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('promotion.id', 'year-end-2026')
            ->where('promotion.percent', 30)
            ->where('promotion.ends_at', fn ($endsAt) => str_starts_with($endsAt, '2026-12-31T23:59:59'))
        );
})->with(['home', 'products.index']);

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

test('an open-ended campaign runs with no end date to show', function () {
    config()->set('hirfaty.promotion.ends_at', null);
    $this->travelTo(CarbonImmutable::parse('2027-06-01 12:00:00', 'Africa/Casablanca'));

    $this->get(route('home'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('promotion.percent', 30)
            ->where('promotion.ends_at', null)
        );
});

test('a campaign switched off is not announced, whatever its dates', function () {
    config()->set('hirfaty.promotion.enabled', false);

    $this->get(route('home'))
        ->assertInertia(fn (Assert $page) => $page->where('promotion', null));
});
