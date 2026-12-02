<?php

namespace App\Jobs;

use App\Models\Blog;
use App\Models\Store;
use App\Services\TextTranslationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Translate one language of a journal article or a shop presentation, then
 * queue the next — see TextTranslationService. Idempotent: it does only what
 * is missing or outdated now, so a second job finds nothing to do.
 */
class TranslateText implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Under the queue's retry_after (config/queue.php). */
    public int $timeout = 300;

    /** @param  class-string<Blog|Store>  $class */
    public function __construct(public string $class, public int $id) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(TextTranslationService $translations): void
    {
        $model = $this->class::find($this->id);

        if ($model !== null && $translations->runNext($model)) {
            self::dispatch($this->class, $this->id);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $model = $this->class::find($this->id);

        if ($model !== null) {
            app(TextTranslationService::class)->finish($model);
        }
    }
}
