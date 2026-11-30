<?php

namespace App\Console\Commands;

use App\Services\PriceCampaignService;
use Illuminate\Console\Command;

/**
 * Take a percentage off every product, on both price lists — see
 * PriceCampaignService. Undo with `prices:restore`.
 *
 *   php artisan prices:discount --dry-run     what would change, nothing written
 *   php artisan prices:discount               asks, then applies
 */
class ApplyPriceDiscount extends Command
{
    protected $signature = 'prices:discount
        {--percent=30 : How much to take off, in percent}
        {--campaign= : Name the backup is kept under (defaults to the promotion id in config/hirfaty.php)}
        {--dry-run : Show what would change without writing anything}
        {--force : Do not ask for confirmation}';

    protected $description = 'Discount every product (retail, pro and variant prices) by a percentage, keeping the old prices to restore later';

    public function handle(PriceCampaignService $prices): int
    {
        $percent = (int) $this->option('percent');
        $campaign = (string) ($this->option('campaign') ?: config('hirfaty.promotion.id'));
        $dryRun = (bool) $this->option('dry-run');

        if ($percent < 1 || $percent > 90) {
            $this->error('--percent must be between 1 and 90.');

            return self::FAILURE;
        }

        $report = $prices->apply($campaign, $percent, dryRun: true);

        $this->info(($dryRun ? '[DRY RUN] ' : '')."-{$percent}% for campaign \"{$campaign}\", rounded to the whole dirham:");
        $this->line("  {$report['products']} product(s): sale price set to list price -{$percent}% (existing promo prices replaced)");
        $this->line("  {$report['pro_prices']} of them also get a pro sale price (-{$percent}% of the pro price)");
        $this->line("  {$report['variants']} variant(s) with their own price: that price lowered by {$percent}%");

        if ($report['skipped'] > 0) {
            $this->line("  {$report['skipped']} product(s) without a price, left alone");
        }

        $this->table(['Product', 'Normal price', 'Pro price', 'Old promo price'], $report['samples']);

        if ($prices->isApplied($campaign)) {
            $this->warn("Already applied once for \"{$campaign}\": the original prices are kept from that first run, so running again does not discount twice.");
        }

        if ($dryRun) {
            $this->info('Nothing was written.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Apply these prices now?')) {
            $this->info('Cancelled, nothing was written.');

            return self::SUCCESS;
        }

        $prices->apply($campaign, $percent);

        $this->info("Done. Undo with: php artisan prices:restore --campaign={$campaign}");

        return self::SUCCESS;
    }
}
