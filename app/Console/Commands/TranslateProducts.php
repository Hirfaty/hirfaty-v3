<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\ProductTranslationBatchService;
use App\Services\ProductTranslationService;
use App\Services\Translation\ProductTranslator;
use App\Services\Translation\TranslationFailed;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Translate the catalogue's names, descriptions and variant values from
 * French into English and Arabic with Claude — see ProductTranslationService.
 *
 * By default only what was never translated; a translation the desk wrote or
 * corrected by hand is left alone unless its French has since changed and
 * `--outdated` is given, or `--force`.
 *
 *   php artisan products:translate --dry-run            what would be translated, no call made
 *   php artisan products:translate --product=12 --sync  one product, now — to try it out
 *   php artisan products:translate                      the whole catalogue, as one batch
 *   php artisan products:translate-collect              write a finished batch back (the scheduler does it every 5 min)
 */
class TranslateProducts extends Command
{
    protected $signature = 'products:translate
        {--product=* : Only these product ids}
        {--locale=* : Only these languages (en, ar); both by default}
        {--outdated : Also redo translations whose French changed since}
        {--force : Redo every translation of the products selected, hand-written ones included}
        {--sync : Translate now, one product after another, instead of sending a batch}
        {--dry-run : List what would be translated, without calling Claude}';

    protected $description = 'Translate products (name, description, variant values) from French into English and Arabic with Claude';

    public function handle(
        ProductTranslationService $translations,
        ProductTranslationBatchService $batches,
        ProductTranslator $translator,
    ): int {
        $locales = $this->option('locale') ?: Product::TRANSLATED_LOCALES;
        $unknown = array_diff($locales, Product::TRANSLATED_LOCALES);

        if ($unknown !== []) {
            $this->error('Unknown language(s): '.implode(', ', $unknown).'. Use: '.implode(', ', Product::TRANSLATED_LOCALES).'.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && ! $translator->isConfigured()) {
            $this->error('ANTHROPIC_API_KEY is not set: nothing can be translated.');

            return self::FAILURE;
        }

        $pending = $translations->pending(
            array_values($locales),
            outdated: (bool) $this->option('outdated'),
            force: (bool) $this->option('force'),
            ids: array_map('intval', $this->option('product')),
        );

        if ($pending->isEmpty()) {
            $this->info('Nothing to translate.');

            return self::SUCCESS;
        }

        $this->info(($dryRun ? '[DRY RUN] ' : '').$pending->count().' product(s) to translate, '
            .$pending->sum(fn (array $item) => count($item['locales'])).' translation(s) in all.');

        $this->table(['Id', 'Product', 'Languages'], $pending->take(15)->map(fn (array $item) => [
            $item['product']->id,
            mb_strimwidth((string) $item['product']->name, 0, 60, '…'),
            implode(', ', $item['locales']),
        ]));

        if ($pending->count() > 15) {
            $this->line('  … and '.($pending->count() - 15).' more.');
        }

        if ($dryRun) {
            $this->info('Nothing was sent.');

            return self::SUCCESS;
        }

        return $this->option('sync')
            ? $this->translateNow($pending, $translations)
            : $this->sendBatch($pending, $batches);
    }

    /**
     * @param  Collection<int, array{product: Product, locales: list<string>}>  $pending
     */
    private function translateNow($pending, ProductTranslationService $translations): int
    {
        $failed = 0;

        $this->withProgressBar($pending, function (array $item) use ($translations, &$failed) {
            try {
                $translations->translateAndStore($item['product'], $item['locales']);
            } catch (TranslationFailed $e) {
                $failed++;
                $this->newLine();
                $this->warn("#{$item['product']->id}: {$e->getMessage()}");
            }
        });

        $this->newLine();
        $this->info(($pending->count() - $failed).' product(s) translated'.($failed ? ", {$failed} failed — run the command again to retry them." : '.'));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  Collection<int, array{product: Product, locales: list<string>}>  $pending
     */
    private function sendBatch($pending, ProductTranslationBatchService $batches): int
    {
        try {
            $batch = $batches->submit($pending);
        } catch (TranslationFailed $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Batch {$batch->batch_id} sent ({$batch->requested} product(s)).");
        $this->line('Claude usually finishes within the hour (a day at most). The scheduler writes the results back every 5 minutes;');
        $this->line('to do it by hand once the batch has ended: php artisan products:translate-collect');

        return self::SUCCESS;
    }
}
