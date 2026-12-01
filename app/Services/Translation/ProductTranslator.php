<?php

namespace App\Services\Translation;

/**
 * Turns a product's French text into other languages.
 *
 * An interface so the tests can stand in for Claude: the real one is
 * ClaudeProductTranslator, bound in AppServiceProvider.
 *
 * A source is `['name' => string, 'description' => ?string (HTML),
 * 'options' => list<string>]` — the French variant values and desk-named
 * axes, each once. A translation, per locale, is the same shape with
 * `options` keyed by the French text: `['name', 'description', 'options' =>
 * ['Rouge' => 'Red']]`. The HTML that comes back is unsanitised:
 * ProductTranslationService cleans it before anything stores it.
 *
 * @phpstan-type Source array{name: string, description: ?string, options: list<string>}
 * @phpstan-type Translation array{name: string, description: ?string, options: array<string, string>}
 */
interface ProductTranslator
{
    /** Whether a key is configured — without one every call would fail. */
    public function isConfigured(): bool;

    /**
     * Translate now, for the admin form's button and `--sync`.
     *
     * @param  Source  $source
     * @param  list<string>  $locales
     * @return array<string, Translation> keyed by locale
     *
     * @throws TranslationFailed
     */
    public function translate(array $source, array $locales): array;

    /**
     * Send many at once as a Message Batch — half the price, back within the
     * hour as a rule, never later than a day.
     *
     * @param  array<string, array{source: Source, locales: list<string>}>  $requests  keyed by an id of the caller's
     * @return string the batch id
     *
     * @throws TranslationFailed
     */
    public function submitBatch(array $requests): string;

    /**
     * Whether a batch has finished: true once every request in it has a
     * result (or expired), false while Claude is still working through it.
     *
     * @throws TranslationFailed
     */
    public function batchEnded(string $batchId): bool;

    /**
     * A finished batch's results, by the ids given to submitBatch(). Null
     * for a request that errored, was refused or expired.
     *
     * @return iterable<string, array<string, Translation>|null>
     *
     * @throws TranslationFailed
     */
    public function batchResults(string $batchId): iterable;
}
