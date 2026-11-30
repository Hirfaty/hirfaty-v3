<?php

namespace App\Services;

use App\Models\Product;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * The storefront campaign ("Spécial fin d'année — jusqu'à −30 %") and the
 * pieces it points at.
 *
 * The campaign is configuration (`hirfaty.promotion`), not data: it announces
 * discounts, it does not apply any. The prices themselves are each product's
 * `sale_price` / `professional_sale_price`, filed by the desk on the product
 * form — so the catalogue's "promotions" filter below is simply "pieces whose
 * sale price undercuts their list price", and it means the same thing whether
 * a campaign is running or not.
 */
class PromotionService
{
    /** The dates in the config are written in Moroccan time. */
    private const TIMEZONE = 'Africa/Casablanca';

    /** How long "is anything on sale?" is cached, per price list. */
    private const OFFERS_TTL_MINUTES = 10;

    private const OFFERS_CACHE_KEY = 'promotion.has_offers.';

    public function __construct(private PriceModeService $priceMode) {}

    /**
     * What the storefront needs to announce the running campaign, or null
     * when there is none — which is what every component checks first.
     *
     * `has_offers` decides where "Discover the selection" goes: to the
     * discounted pieces, or — if the desk has not priced any yet — to the
     * whole catalogue rather than an empty grid.
     *
     * @return array{id: string, percent: int, ends_at: string|null, has_offers: bool}|null
     */
    public function payload(Request $request): ?array
    {
        $campaign = $this->active();

        if ($campaign === null) {
            return null;
        }

        return [
            'id' => $campaign['id'],
            'percent' => $campaign['percent'],
            'ends_at' => $campaign['ends_at']?->toIso8601String(),
            'has_offers' => $this->hasOffers($this->priceMode->audience($request)),
        ];
    }

    /**
     * The configured campaign if it is switched on and running at `$now`.
     *
     * @return array{id: string, percent: int, starts_at: CarbonImmutable|null, ends_at: CarbonImmutable|null}|null
     */
    public function active(?CarbonInterface $now = null): ?array
    {
        $config = config('hirfaty.promotion', []);

        if (! ($config['enabled'] ?? false) || ($config['percent'] ?? 0) <= 0) {
            return null;
        }

        $now = CarbonImmutable::instance($now ?? now());
        $startsAt = $this->date($config['starts_at'] ?? null);
        $endsAt = $this->date($config['ends_at'] ?? null);

        if (($startsAt && $now->lt($startsAt)) || ($endsAt && $now->gt($endsAt))) {
            return null;
        }

        return [
            'id' => (string) ($config['id'] ?? 'promotion'),
            'percent' => (int) $config['percent'],
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ];
    }

    /**
     * Narrow a storefront query to the pieces on sale for this price list.
     *
     * The retail sale counts for everyone — it is the struck-through price
     * every card shows, the trade list included. The trade list adds pieces
     * whose own trade price is discounted.
     */
    public function applyOnSale(Builder $query, string $audience): Builder
    {
        return $query->where(function (Builder $sale) use ($audience) {
            $sale->where(fn (Builder $retail) => $retail
                ->whereNotNull('sale_price')
                ->whereColumn('sale_price', '<', 'base_price'));

            if ($audience === Product::AUDIENCE_PROFESSIONAL) {
                $sale->orWhere(fn (Builder $pro) => $pro
                    ->whereNotNull('professional_sale_price')
                    ->whereNotNull('professional_price')
                    ->whereColumn('professional_sale_price', '<', 'professional_price'));
            }
        });
    }

    /**
     * Whether this price list has at least one discounted piece on show.
     *
     * Cached briefly: it runs on every storefront response while a campaign
     * is live, and a sale price filed a few minutes ago can wait that long.
     */
    public function hasOffers(string $audience): bool
    {
        return Cache::remember(
            self::OFFERS_CACHE_KEY.$audience,
            now()->addMinutes(self::OFFERS_TTL_MINUTES),
            fn () => $this->applyOnSale(
                Product::query()
                    ->storefront()
                    ->whereIn('visibility', ['both', $audience]),
                $audience,
            )->exists(),
        );
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse((string) $value, self::TIMEZONE);
    }
}
