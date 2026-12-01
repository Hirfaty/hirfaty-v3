<?php

namespace App\Console\Commands;

use App\Services\ProductTranslationBatchService;
use Illuminate\Console\Command;

/**
 * Write back the translation batches Claude has finished — see
 * ProductTranslationBatchService. Scheduled every five minutes; with no batch
 * waiting it makes no call at all.
 */
class CollectProductTranslations extends Command
{
    protected $signature = 'products:translate-collect';

    protected $description = 'Write back the product translation batches Claude has finished';

    public function handle(ProductTranslationBatchService $batches): int
    {
        $report = $batches->collect();

        if ($report['batches'] === 0 && $report['waiting'] === 0) {
            $this->info('No translation batch waiting.');

            return self::SUCCESS;
        }

        $this->info("{$report['batches']} batch(es) collected: {$report['applied']} product(s) translated, {$report['skipped']} skipped (failed, or their French changed meanwhile — run products:translate again for those).");

        if ($report['waiting'] > 0) {
            $this->line("{$report['waiting']} batch(es) still running.");
        }

        return self::SUCCESS;
    }
}
