<?php

namespace App\Console\Commands;

use App\Services\PriceCampaignService;
use Illuminate\Console\Command;

/**
 * Undo `prices:discount`: put back every price it replaced — see
 * PriceCampaignService::restore().
 */
class RestorePrices extends Command
{
    protected $signature = 'prices:restore
        {--campaign= : The campaign to undo (defaults to the promotion id in config/hirfaty.php)}
        {--dry-run : Show what would be restored without writing anything}
        {--force : Do not ask for confirmation}';

    protected $description = 'Restore the prices a prices:discount campaign replaced';

    public function handle(PriceCampaignService $prices): int
    {
        $campaign = (string) ($this->option('campaign') ?: config('hirfaty.promotion.id'));

        if (! $prices->isApplied($campaign)) {
            $this->warn("Nothing to restore for \"{$campaign}\".");

            return self::SUCCESS;
        }

        $report = $prices->restore($campaign, dryRun: true);

        $this->info("Campaign \"{$campaign}\": {$report['products']} product(s) and {$report['variants']} variant(s) go back to their prices from before the discount.");

        if ($this->option('dry-run')) {
            $this->info('[DRY RUN] Nothing was written.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Restore these prices now?')) {
            $this->info('Cancelled, nothing was written.');

            return self::SUCCESS;
        }

        $prices->restore($campaign);

        $this->info('Prices restored.');

        return self::SUCCESS;
    }
}
