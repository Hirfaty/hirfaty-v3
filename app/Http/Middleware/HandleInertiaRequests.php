<?php

namespace App\Http\Middleware;

use App\Models\Cart;
use App\Models\Category;
use App\Services\AdminNotificationService;
use App\Services\CurrencyService;
use App\Services\PriceModeService;
use App\Services\PromotionService;
use App\Services\ReviewService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'auth' => [
                'user' => $request->user(),
            ],
            'flash' => [
                'success' => session('success'),
                'error' => session('error'),
                // Admin-generated password reset link, passed back to the page
                // so it can be displayed for copying rather than emailed.
                // Only ever set by Admin\UserController::resetLink; null on
                // every other response.
                'reset_link' => session('reset_link'),
            ],
            /*
             * Non-null only on the staging host (config/hirfaty.php), so admin
             * pages can warn against filing real data on the test site.
             */
            'staging' => fn () => $request->getHost() === config('hirfaty.staging_host')
                ? ['production_url' => rtrim(config('hirfaty.production_url'), '/')]
                : null,
            'locale' => app()->getLocale(),
            'direction' => app()->getLocale() === 'ar' ? 'rtl' : 'ltr',
            'translations' => $this->getTranslations(),
            /*
             * Display currency, resolved from the buyer's own choice or their
             * IP (CurrencyService). Carries the rate so the client can convert
             * the dozens of prices on a listing page without a round trip
             * each — everything in the database is MAD, and this is applied
             * on the way out only.
             *
             * Lazy: resolving can cost a geolocation lookup on a first visit,
             * and a response whose page never renders a price should not pay
             * for one.
             */
            'currency' => fn () => app(CurrencyService::class)->payload($request),
            'currencyOptions' => fn () => app(CurrencyService::class)->options(),
            /*
             * Which price list this visitor shops on ("particulier" or "pro")
             * and whether the first-visit chooser still has to ask — see
             * PriceModeService. Drives the header switch, the chooser and the
             * pro minimum-quantity hints.
             */
            'priceMode' => fn () => app(PriceModeService::class)->payload($request),
            /*
             * The storefront campaign (popup, homepage banner, catalogue
             * strip), or null outside its dates — see PromotionService.
             */
            'promotion' => fn () => app(PromotionService::class)->payload(),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'cart' => fn () => $this->getSharedCart($request),
            'navCategories' => fn () => $this->getNavCategories(),
            // Drives the seller status bar. Lazy, so the query only runs on
            // responses that actually read it.
            'sellerStore' => fn () => $this->getSellerStoreStatus($request),
            /*
             * How many delivered orders are still waiting to be rated. Drives
             * the prompt a buyer meets on arrival (ReviewPrompt), which is
             * mounted above the page tree and so has nowhere else to read it
             * from.
             *
             * One indexed count, and it short-circuits to null for anyone who
             * is not a signed-in buyer — which is every guest, seller and
             * admin response.
             */
            'pendingReviews' => fn () => $this->getPendingReviewCount($request),
            /*
             * The admin header bell: unread count plus the latest few rows.
             * Shared because AdminLayout renders the bell on every /admin
             * page, and polled on its own (`only: ['adminNotifications']`)
             * so a new order shows up without a reload. Null for everyone
             * who is not a super_admin.
             */
            'adminNotifications' => fn () => $request->user()?->isSuperAdmin()
                ? app(AdminNotificationService::class)->summary($request->user())
                : null,
        ];
    }

    /**
     * Deliveries this buyer still owes a rating on.
     *
     * 0 rather than null for a buyer with nothing pending, and null for
     * everyone who cannot rate anything at all — the prompt keys off the
     * number, and the distinction keeps a guest from ever being counted.
     */
    private function getPendingReviewCount(Request $request): ?int
    {
        $user = $request->user();

        if (! $user || $user->role !== 'buyer') {
            return null;
        }

        return app(ReviewService::class)->pendingOrderCount($user);
    }

    /**
     * The signed-in seller's shop, reduced to what the status bar needs.
     *
     * Shared globally rather than passed per page because SellerLayout renders
     * the bar on every /seller route, and threading the same four values
     * through eleven controllers is how one of them ends up forgetting.
     *
     * Null for everyone who is not a seller with a shop, which is what the
     * layout checks before rendering anything.
     */
    private function getSellerStoreStatus(Request $request): ?array
    {
        $user = $request->user();

        if (! $user || $user->role !== 'seller') {
            return null;
        }

        $store = $user->store;

        if (! $store) {
            return null;
        }

        return [
            'store_name' => $store->store_name,
            // Lets the sidebar link straight to the public shop page
            // (stores.show) without a round trip to look it up.
            'slug' => $store->slug,
            // Buyer\StoreController::show 404s a shop an admin has switched
            // off (status 'inactive') rather than rendering it empty — the
            // sidebar link needs this to know when *not* to offer itself.
            'is_public' => $store->status === 'active',
            'verification_status' => $store->verification_status,
            'rejection_reason' => $store->rejection_reason,
            'missing_fields' => $store->missingProfileFields(),
            'can_sell' => $store->canSell(),
        ];
    }

    /**
     * The crafts behind the header's "Categories" menu.
     *
     * Shared rather than passed per page because SiteHeader renders on every
     * public route, so the menu would otherwise be empty everywhere except
     * the listing. Top level only — the menu is a browse shortcut, not the
     * full taxonomy tree.
     *
     * Cached because this is now on the hot path of every response: the set
     * changes when an admin edits the taxonomy, which is rare enough that an
     * hour of staleness is cheaper than the query. `translated_name` is
     * resolved per locale, so the key has to be too — otherwise the first
     * visitor's language would be served to everyone.
     */
    private function getNavCategories(): array
    {
        $locale = app()->getLocale();

        return Cache::remember(
            Category::NAV_CACHE_KEY.$locale,
            now()->addHour(),
            // Every top-level craft is listed; a parent's `children` array is
            // simply empty when it has no subcategories, and the header
            // decides what to do with that (no flyout to show). A subcategory
            // filed under several crafts is listed under each of them, so the
            // same id can legitimately appear more than once here.
            fn () => Category::roots()
                ->ordered()
                ->with('children')
                ->get()
                ->map(fn (Category $category) => [
                    'id' => $category->id,
                    'slug' => $category->slug,
                    // `name` is a per-locale map on the model; never leak it raw.
                    'translated_name' => $category->translated_name,
                    // Shown on the homepage "explore by category" tiles.
                    'image_url' => $category->image_url,
                    'children' => $category->children
                        ->map(fn (Category $child) => [
                            'id' => $child->id,
                            'slug' => $child->slug,
                            'translated_name' => $child->translated_name,
                        ])
                        ->all(),
                ])
                ->all(),
        );
    }

    private function getTranslations(): array
    {
        $locale = app()->getLocale();
        $files = ['common', 'seller', 'buyer', 'admin', 'header', 'footer', 'welcome', 'about', 'pro', 'pages', 'titles'];
        $translations = [];

        foreach ($files as $file) {
            $path = lang_path("{$locale}/{$file}.php");
            if (file_exists($path)) {
                $translations[$file] = require $path;
            }
        }

        return $translations;
    }

    private function getSharedCart(Request $request): array
    {
        $user = $request->user();
        if (! $user) {
            return ['items' => [], 'count' => 0, 'subtotal' => 0];
        }

        $cart = Cart::firstOrCreate(['user_id' => $user->id]);
        $cart->load([
            'items.product.store',
            'items.product.images',
            'items.variant.options',
            'items.variant.media',
        ]);

        /*
         * Same price list the checkout will actually bill, resolved once.
         * This used to read `sale_price ?: base_price` directly, which
         * ignored both the trade price list and any variant override — the
         * header cart could therefore quote a total the checkout disagreed
         * with. Route through the line, like CheckoutService does.
         */
        $audience = app(PriceModeService::class)->audience($request);

        $items = $cart->items->map(function ($item) use ($audience) {
            /*
             * Null when the product has no agreed price yet. Shown as 0 in the
             * header rather than crashing the layout; checkout refuses the
             * line outright, so this is only ever a display placeholder for a
             * basket that cannot be paid for as it stands.
             */
            $unit = $item->unitPriceFor($audience) ?? 0.0;
            $qty = (int) $item->quantity;

            /*
             * The chosen variant's own photo wins when the seller uploaded
             * one — same precedence the product page's gallery uses — so a
             * "Rouge" line in the header shows red, not whatever colour
             * happens to be the product's first image. Falls back to the
             * product's own first image, then null (the header renders a
             * placeholder rather than an empty <img>).
             */
            $image = $item->variant?->media->first()?->url
                ?? $item->product?->images->first()?->url;

            return [
                'id' => $item->id,
                'name' => $item->product?->nameFor() ?? 'Produit',
                // e.g. "Rouge / M", in the visitor's language — null for a
                // product without variants, so the header can render it only
                // when there is one.
                'variant' => $item->product?->variantLabelFor($item->variantLabel()) ?? $item->variantLabel(),
                'image' => $image,
                'seller' => $item->product?->store?->store_name ?? '',
                'qty' => $qty,
                'price' => $unit,
                'line_total' => $unit * $qty,
            ];
        })->values()->all();

        return [
            'items' => $items,
            'count' => collect($items)->sum('qty'),
            'subtotal' => collect($items)->sum('line_total'),
        ];
    }
}
