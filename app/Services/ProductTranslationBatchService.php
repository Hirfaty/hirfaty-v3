<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductTranslationBatch;
use App\Services\Translation\ProductTranslator;
use App\Services\Translation\TranslationFailed;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * The catalogue's translations sent to Claude as Message Batches: half the
 * price of one call at a time, and nothing left running on the server while
 * Claude works — `products:translate` sends, the scheduler's
 * `products:translate-collect` writes the results back once the batch ends
 * (within the hour as a rule, a day at most).
 *
 * Each request's id carries the product, the languages asked for and the
 * fingerprint of the French it was made from, so a result is written only if
 * that French is still what the product says.
 */
class ProductTranslationBatchService
{
    public function __construct(
        private readonly ProductTranslator $translator,
        private readonly ProductTranslationService $translations,
    ) {}

    /**
     * Send one batch for these products.
     *
     * @param  Collection<int, array{product: Product, locales: list<string>}>  $pending
     *
     * @throws TranslationFailed
     */
    public function submit(Collection $pending): ProductTranslationBatch
    {
        $requests = [];

        foreach ($pending as $item) {
            $source = $this->translations->source($item['product']);
            $id = $this->requestId($item['product'], $item['locales'], $this->translations->fingerprint($source));

            $requests[$id] = ['source' => $source, 'locales' => $item['locales']];
        }

        $batchId = $this->translator->submitBatch($requests);

        return ProductTranslationBatch::create([
            'batch_id' => $batchId,
            'status' => ProductTranslationBatch::STATUS_SUBMITTED,
            'requested' => count($requests),
        ]);
    }

    /**
     * Write back every batch that has ended. A batch still running is left
     * for the next run.
     *
     * @return array{batches: int, applied: int, skipped: int, waiting: int}
     */
    public function collect(): array
    {
        $report = ['batches' => 0, 'applied' => 0, 'skipped' => 0, 'waiting' => 0];

        $open = ProductTranslationBatch::query()
            ->where('status', ProductTranslationBatch::STATUS_SUBMITTED)
            ->orderBy('id')
            ->get();

        foreach ($open as $batch) {
            try {
                if (! $this->translator->batchEnded($batch->batch_id)) {
                    $report['waiting']++;

                    continue;
                }

                [$applied, $skipped] = $this->apply($batch->batch_id);
            } catch (TranslationFailed $e) {
                // Claude unreachable for now: try again on the next run.
                Log::warning($e->getMessage());
                $report['waiting']++;

                continue;
            }

            $batch->update([
                'status' => ProductTranslationBatch::STATUS_COLLECTED,
                'applied' => $applied,
                'skipped' => $skipped,
                'collected_at' => now(),
            ]);

            $report['batches']++;
            $report['applied'] += $applied;
            $report['skipped'] += $skipped;
        }

        return $report;
    }

    /**
     * @return array{0: int, 1: int} applied, skipped
     */
    private function apply(string $batchId): array
    {
        $applied = 0;
        $skipped = 0;

        foreach ($this->translator->batchResults($batchId) as $id => $translations) {
            [$productId, $fingerprint] = $this->parseRequestId((string) $id);
            $product = $productId ? Product::find($productId) : null;

            if ($translations === null || $product === null || ! $this->translations->store($product, $translations, $fingerprint)) {
                $skipped++;

                continue;
            }

            $applied++;
        }

        return [$applied, $skipped];
    }

    /**
     * `p12-en_ar-3f2a…`: the product, its languages, the French's
     * fingerprint. Message Batches allow letters, digits, `_` and `-` only.
     *
     * @param  list<string>  $locales
     */
    public function requestId(Product $product, array $locales, string $fingerprint): string
    {
        return 'p'.$product->id.'-'.implode('_', $locales).'-'.$fingerprint;
    }

    /**
     * @return array{0: ?int, 1: string}
     */
    private function parseRequestId(string $id): array
    {
        if (! preg_match('/^p(\d+)-[a-z_]+-([0-9a-f]+)$/', $id, $match)) {
            return [null, ''];
        }

        return [(int) $match[1], $match[2]];
    }
}
