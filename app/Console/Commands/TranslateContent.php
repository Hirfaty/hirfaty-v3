<?php

namespace App\Console\Commands;

use App\Models\Blog;
use App\Models\Store;
use App\Services\TextTranslationService;
use App\Services\Translation\TextTranslator;
use App\Services\Translation\TranslationFailed;
use Illuminate\Console\Command;

/**
 * Translate the journal articles and shop presentations already on file — see
 * TextTranslationService. New ones translate themselves when saved.
 *
 *   php artisan content:translate --dry-run     what would be translated, no call made
 *   php artisan content:translate shops --id=3  one shop, to try it out
 *   php artisan content:translate               everything, one after another
 */
class TranslateContent extends Command
{
    private const TYPES = ['blogs' => Blog::class, 'shops' => Store::class];

    /** Nothing waits on the command, so a very long article may take its time. */
    private const TIMEOUT = 600;

    protected $signature = 'content:translate
        {type? : blogs or shops; both by default}
        {--id=* : Only these ids (needs a type)}
        {--outdated : Also redo translations whose original changed since}
        {--force : Redo every translation of what is selected}
        {--dry-run : List what would be translated, without calling Claude}';

    protected $description = 'Translate journal articles and shop presentations into French, English and Arabic with Claude';

    public function handle(TextTranslationService $translations, TextTranslator $translator): int
    {
        $type = $this->argument('type');
        $ids = array_map('intval', $this->option('id'));

        if ($type !== null && ! isset(self::TYPES[$type])) {
            $this->error('Unknown type. Use: '.implode(' or ', array_keys(self::TYPES)).'.');

            return self::FAILURE;
        }

        if ($ids !== [] && $type === null) {
            $this->error('--id needs a type: blogs or shops.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun && ! $translator->isConfigured()) {
            $this->error('ANTHROPIC_API_KEY is not set: nothing can be translated.');

            return self::FAILURE;
        }

        $pending = collect($type === null ? self::TYPES : [$type => self::TYPES[$type]])
            ->flatMap(fn (string $class) => $translations->pending(
                $class,
                outdated: (bool) $this->option('outdated'),
                force: (bool) $this->option('force'),
                ids: $ids,
            ));

        if ($pending->isEmpty()) {
            $this->info('Nothing to translate.');

            return self::SUCCESS;
        }

        $this->table(['Type', 'Id', 'Name', 'Languages'], $pending->map(fn (array $item) => [
            array_search($item['model']::class, self::TYPES, true),
            $item['model']->id,
            mb_strimwidth((string) ($item['model']->title ?? $item['model']->store_name), 0, 60, '…'),
            implode(', ', $item['locales']),
        ]));

        if ($dryRun) {
            $this->info($pending->count().' to translate. Nothing was sent.');

            return self::SUCCESS;
        }

        $failed = 0;

        $this->withProgressBar($pending, function (array $item) use ($translations, &$failed) {
            $ok = true;

            foreach ($item['locales'] as $locale) {
                try {
                    $translations->translate($item['model'], $locale, self::TIMEOUT);
                } catch (TranslationFailed $e) {
                    $ok = false;
                    $this->newLine();
                    $this->warn("#{$item['model']->id} ({$locale}): {$e->getMessage()}");
                }
            }

            $failed += $ok ? 0 : 1;
        });

        $this->newLine();
        $this->info(($pending->count() - $failed).' translated'.($failed ? ", {$failed} incomplete — run the command again to retry." : '.'));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
