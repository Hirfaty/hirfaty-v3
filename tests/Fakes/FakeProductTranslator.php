<?php

namespace Tests\Fakes;

use App\Services\Translation\ProductTranslator;
use App\Services\Translation\TranslationFailed;

/**
 * Stands in for Claude: "translates" by tagging the French with the locale —
 * "[en] Vase bleu" — and records what it was asked, so the tests can check
 * what was sent and what got stored without any network.
 */
class FakeProductTranslator implements ProductTranslator
{
    /** @var list<array{source: array, locales: list<string>}> */
    public array $calls = [];

    /** @var array<string, array<string, array{source: array, locales: list<string>}>> */
    public array $batches = [];

    public bool $configured = true;

    public bool $ended = true;

    public ?string $failWith = null;

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function translate(array $source, array $locales): array
    {
        if ($this->failWith !== null) {
            throw new TranslationFailed($this->failWith);
        }

        $this->calls[] = ['source' => $source, 'locales' => $locales];

        return $this->answer($source, $locales);
    }

    public function submitBatch(array $requests): string
    {
        $id = 'msgbatch_'.(count($this->batches) + 1);
        $this->batches[$id] = $requests;

        return $id;
    }

    public function batchEnded(string $batchId): bool
    {
        return $this->ended;
    }

    public function batchResults(string $batchId): iterable
    {
        foreach ($this->batches[$batchId] ?? [] as $id => $request) {
            yield $id => $this->answer($request['source'], $request['locales']);
        }
    }

    /**
     * @param  array{name: string, description: ?string, options: list<string>}  $source
     * @param  list<string>  $locales
     */
    private function answer(array $source, array $locales): array
    {
        $answer = [];

        foreach ($locales as $locale) {
            $answer[$locale] = [
                'name' => "[{$locale}] {$source['name']}",
                'description' => $source['description'] ? "<p>[{$locale}]</p>{$source['description']}" : null,
                'options' => collect($source['options'])
                    ->mapWithKeys(fn (string $french) => [$french => "[{$locale}] {$french}"])
                    ->all(),
            ];
        }

        return $answer;
    }
}
