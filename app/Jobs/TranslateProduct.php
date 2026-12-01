<?php

namespace App\Jobs;

use App\Models\Product;
use App\Services\ProductTranslationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Translate one product into English and Arabic, after the admin saved it —
 * see ProductTranslationService::queue(). The admin is never kept waiting on
 * Claude; the product shows "traduction en cours" until this finishes.
 *
 * Idempotent: it translates only what is missing or outdated *now*, so a
 * second job for the same product (a quick second save) finds nothing to do.
 */
class TranslateProduct implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * Under the queue's retry_after (90 s, config/queue.php): a job that
     * outlived it would be handed to a second worker while still running.
     */
    public int $timeout = 85;

    public function __construct(public int $productId) {}

    /** @return list<int> seconds before the second and third attempt */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(ProductTranslationService $translations): void
    {
        $product = Product::find($this->productId);

        if ($product === null) {
            return;
        }

        // A TranslationFailed is retried (backoff above); failed() clears the
        // marker if it stays down. False: the French changed while Claude
        // worked and its answer was refused — go again on the new text.
        if (! $translations->run($product)) {
            $this->release(5);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $product = Product::find($this->productId);

        if ($product !== null) {
            app(ProductTranslationService::class)->finish($product);
        }
    }
}
