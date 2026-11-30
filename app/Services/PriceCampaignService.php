<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A storewide discount: every product sold a fixed percentage below its list
 * price, on both price lists, and undone afterwards.
 *
 * - A product's discount is written as its sale prices: `sale_price` from
 *   `base_price`, `professional_sale_price` from `professional_price`. Every
 *   price display already strikes through the list price when a sale price
 *   is below it, so nothing else has to change. Whatever sale price the desk
 *   had filed is overridden — the campaign is the promotion.
 * - A variant with its own price has no sale field (an override replaces the
 *   whole price list), so its override itself is lowered. It shows the new
 *   price without a struck-through one.
 * - New prices are rounded to the whole dirham (375 → 263).
 *
 * Before touching a row, its old values are kept in `price_campaign_backups`
 * — once per campaign, never overwritten. So applying twice is harmless (a
 * variant is always discounted from its *original* override, never
 * compounded), and restore() puts back exactly what was there before.
 *
 * Every product is included, whatever its status, so a draft published
 * during the campaign is already discounted. A product filed *after* the
 * discount ran is not: run apply() again to catch it.
 */
class PriceCampaignService
{
    private const CHUNK = 200;

    /**
     * Discount everything by `$percent`. With `$dryRun`, computes and
     * reports without writing.
     *
     * @return array{products: int, pro_prices: int, variants: int, skipped: int, samples: list<array{string, string, string, string}>}
     */
    public function apply(string $campaign, int $percent, bool $dryRun = false): array
    {
        $report = ['products' => 0, 'pro_prices' => 0, 'variants' => 0, 'skipped' => 0, 'samples' => []];

        $run = function () use ($campaign, $percent, $dryRun, &$report) {
            Product::query()->orderBy('id')->chunkById(self::CHUNK, function ($products) use ($campaign, $percent, $dryRun, &$report) {
                $backups = $this->backups($campaign, 'product', $products->pluck('id')->all());

                foreach ($products as $product) {
                    if ($product->base_price === null) {
                        $report['skipped']++;

                        continue;
                    }

                    $sale = $this->discounted($product->base_price, $percent);
                    $proSale = $product->professional_price !== null
                        ? $this->discounted($product->professional_price, $percent)
                        : null;

                    if (count($report['samples']) < 8) {
                        $report['samples'][] = [
                            $product->name,
                            $this->pair($product->base_price, $sale),
                            $product->professional_price !== null ? $this->pair($product->professional_price, $proSale) : '—',
                            $product->sale_price !== null ? $this->money($product->sale_price) : '—',
                        ];
                    }

                    $report['products']++;
                    $report['pro_prices'] += $proSale !== null ? 1 : 0;

                    if ($dryRun) {
                        continue;
                    }

                    if (! isset($backups[$product->id])) {
                        $this->backup($campaign, 'product', $product->id, $product->sale_price, $product->professional_sale_price);
                    }

                    // Query builder rather than save(): only these two
                    // columns move, and `updated_at` keeps meaning "last
                    // edited by the desk".
                    DB::table('products')->where('id', $product->id)->update([
                        'sale_price' => $sale,
                        'professional_sale_price' => $proSale,
                    ]);
                }
            });

            ProductVariant::query()
                ->where(fn ($q) => $q->whereNotNull('price_override')->orWhereNotNull('professional_price_override'))
                ->orderBy('id')
                ->chunkById(self::CHUNK, function ($variants) use ($campaign, $percent, $dryRun, &$report) {
                    $backups = $this->backups($campaign, 'variant', $variants->pluck('id')->all());

                    foreach ($variants as $variant) {
                        // The original override: from the backup if this
                        // campaign already lowered it, so a second run does
                        // not take 30% off the discounted price.
                        $original = $backups[$variant->id] ?? [
                            'retail' => $variant->price_override,
                            'professional' => $variant->professional_price_override,
                        ];

                        $report['variants']++;

                        if ($dryRun) {
                            continue;
                        }

                        if (! isset($backups[$variant->id])) {
                            $this->backup($campaign, 'variant', $variant->id, $variant->price_override, $variant->professional_price_override);
                        }

                        DB::table('product_variants')->where('id', $variant->id)->update([
                            'price_override' => $original['retail'] !== null ? $this->discounted($original['retail'], $percent) : null,
                            'professional_price_override' => $original['professional'] !== null ? $this->discounted($original['professional'], $percent) : null,
                        ]);
                    }
                });
        };

        if ($dryRun) {
            $run();
        } else {
            DB::transaction($run);
            $this->forgetFeed();
        }

        return $report;
    }

    /**
     * Put back every price the campaign replaced, and forget its backups.
     *
     * @return array{products: int, variants: int}
     */
    public function restore(string $campaign, bool $dryRun = false): array
    {
        $rows = DB::table('price_campaign_backups')->where('campaign', $campaign);

        $report = [
            'products' => (clone $rows)->where('target', 'product')->count(),
            'variants' => (clone $rows)->where('target', 'variant')->count(),
        ];

        if ($dryRun) {
            return $report;
        }

        DB::transaction(function () use ($campaign) {
            DB::table('price_campaign_backups')
                ->where('campaign', $campaign)
                ->orderBy('id')
                ->chunkById(self::CHUNK, function ($backups) {
                    foreach ($backups as $backup) {
                        if ($backup->target === 'product') {
                            DB::table('products')->where('id', $backup->target_id)->update([
                                'sale_price' => $backup->retail,
                                'professional_sale_price' => $backup->professional,
                            ]);
                        } else {
                            DB::table('product_variants')->where('id', $backup->target_id)->update([
                                'price_override' => $backup->retail,
                                'professional_price_override' => $backup->professional,
                            ]);
                        }
                    }
                });

            DB::table('price_campaign_backups')->where('campaign', $campaign)->delete();
        });

        $this->forgetFeed();

        return $report;
    }

    /** Whether this campaign has been applied (and not yet restored). */
    public function isApplied(string $campaign): bool
    {
        return DB::table('price_campaign_backups')->where('campaign', $campaign)->exists();
    }

    /** `$price` less `$percent`, to the whole dirham. */
    public function discounted(string|float $price, int $percent): string
    {
        return number_format(round((float) $price * (100 - $percent) / 100), 2, '.', '');
    }

    /**
     * This campaign's existing backups for these rows, keyed by row id.
     *
     * @param  list<int>  $ids
     * @return array<int, array{retail: string|null, professional: string|null}>
     */
    private function backups(string $campaign, string $target, array $ids): array
    {
        return DB::table('price_campaign_backups')
            ->where('campaign', $campaign)
            ->where('target', $target)
            ->whereIn('target_id', $ids)
            ->get()
            ->mapWithKeys(fn ($row) => [(int) $row->target_id => [
                'retail' => $row->retail,
                'professional' => $row->professional,
            ]])
            ->all();
    }

    private function backup(string $campaign, string $target, int $id, mixed $retail, mixed $professional): void
    {
        DB::table('price_campaign_backups')->insert([
            'campaign' => $campaign,
            'target' => $target,
            'target_id' => $id,
            'retail' => $retail,
            'professional' => $professional,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Drop the cached Google Merchant feed (an hour, per language), so Google
     * reads the new prices on its next fetch rather than the old ones.
     */
    private function forgetFeed(): void
    {
        foreach (['fr', 'ar', 'en'] as $language) {
            Cache::forget(GoogleMerchantFeedService::CACHE_KEY.$language);
        }
    }

    private function pair(string|float $from, ?string $to): string
    {
        return $this->money($from).' -> '.($to === null ? '—' : $this->money($to));
    }

    private function money(string|float $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ' '), '0'), '.').' DH';
    }
}
