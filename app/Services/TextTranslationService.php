<?php

namespace App\Services;

use App\Jobs\TranslateText;
use App\Models\Blog;
use App\Models\Store;
use App\Services\Translation\TextTranslator;
use App\Services\Translation\TranslationFailed;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Journal articles (Blog) and shop presentations (Store) in French, English
 * and Arabic — the models that use HasTranslatedText.
 *
 * Unlike a product, whose original is always French, the original may be in
 * any of the three: sellers write their own presentation. Every language is
 * asked for; Claude says when the text is already in it, and the original is
 * shown there.
 *
 * One language per call, and per queued job: an article is long, and a job
 * per language lets an order email through between two of them.
 */
class TextTranslationService
{
    public const LOCALES = ['fr', 'en', 'ar'];

    public const MISSING = 'missing';

    public const OUTDATED = 'outdated';

    public const CURRENT = 'current';

    /** How long a queued translation is believed to be running (a dead worker leaves its marker). */
    public const TRANSLATING_FOR_MINUTES = 15;

    /** Seconds to wait on Claude from the queue, under TranslateText::$timeout. */
    public const QUEUE_TIMEOUT = 240;

    public function __construct(
        private readonly TextTranslator $translator,
        private readonly HtmlSanitizer $sanitizer,
    ) {}

    /**
     * The original: every translatable field that is filled in.
     *
     * @return array<string, string>
     */
    public function source(Blog|Store $model): array
    {
        $source = [];

        foreach (array_keys($model->translatableFields()) as $field) {
            if (filled($model->{$field})) {
                $source[$field] = trim((string) $model->{$field});
            }
        }

        return $source;
    }

    /** @param  array<string, string>  $source */
    public function fingerprint(array $source): string
    {
        return substr(sha1(json_encode($source, JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /**
     * Where each language stands: missing, outdated (the original changed
     * since), or current.
     *
     * @return array<string, string>
     */
    public function status(Blog|Store $model): array
    {
        $fingerprint = $this->fingerprint($this->source($model));

        return collect(self::LOCALES)->mapWithKeys(function (string $locale) use ($model, $fingerprint) {
            $made = $model->translations[$locale]['source'] ?? null;

            return [$locale => match (true) {
                $made === null => self::MISSING,
                $made === $fingerprint => self::CURRENT,
                default => self::OUTDATED,
            }];
        })->all();
    }

    /** Whether every language is done — what the admin pages show as "À jour". */
    public function isCurrent(Blog|Store $model): bool
    {
        return $this->pendingLocales($model) === [];
    }

    /**
     * Hand the translation to the queue, so saving never waits on Claude.
     * Nothing is queued without a Claude key, or when there is nothing to do.
     */
    public function queue(Blog|Store $model): bool
    {
        if (! $this->translator->isConfigured()
            || ! $model->wantsTranslation()
            || $this->pendingLocales($model) === []) {
            return false;
        }

        $this->mark($model, now());

        // Saved inside a transaction, the row is not there for the worker yet.
        TranslateText::dispatch($model::class, $model->id)->afterCommit();

        return true;
    }

    /**
     * The queued work, one language at a time, from the original as it is now.
     *
     * @return bool whether another language is still to do (or this one again,
     *              the original having changed while Claude worked)
     *
     * @throws TranslationFailed
     */
    public function runNext(Blog|Store $model): bool
    {
        $locales = $model->wantsTranslation() ? $this->pendingLocales($model) : [];

        if ($locales !== []) {
            $this->translate($model, $locales[0], self::QUEUE_TIMEOUT);
            $model->refresh();
            $locales = $this->pendingLocales($model);
        }

        if ($locales === []) {
            $this->finish($model);
        }

        return $locales !== [];
    }

    /**
     * Translate one language now and store it. The answer is dropped when the
     * original changed meanwhile: it must not be stamped as current.
     *
     * @throws TranslationFailed
     */
    public function translate(Blog|Store $model, string $locale, int $timeout): void
    {
        $source = $this->source($model);
        $answer = $this->translator->translate($source, $locale, $model->translationSubject(), $timeout);
        $entry = $answer === null ? [] : $this->clean($model, $source, $answer);

        DB::transaction(function () use ($model, $source, $locale, $entry) {
            $fresh = $model->newQuery()->lockForUpdate()->find($model->id);

            if ($fresh === null || $this->source($fresh) !== $source) {
                return;
            }

            $translations = $fresh->translations ?? [];
            $translations[$locale] = [...$entry, 'source' => $this->fingerprint($source)];

            $this->write($model, 'translations', json_encode($translations, JSON_UNESCAPED_UNICODE));
        });
    }

    /** Clear the "translating" marker. */
    public function finish(Blog|Store $model): void
    {
        $this->mark($model, null);
    }

    /**
     * What `content:translate` has to do.
     *
     * @param  class-string<Blog|Store>  $class
     * @param  list<int>  $ids  only these; all when empty
     * @return Collection<int, array{model: Blog|Store, locales: list<string>}>
     */
    public function pending(string $class, bool $outdated = false, bool $force = false, array $ids = []): Collection
    {
        return $class::query()
            ->when($ids !== [], fn ($query) => $query->whereKey($ids))
            ->orderBy('id')
            ->get()
            ->filter(fn (Blog|Store $model) => $model->wantsTranslation())
            ->map(fn (Blog|Store $model) => [
                'model' => $model,
                'locales' => array_keys(array_filter($this->status($model), fn (string $state) => $force
                    || $state === self::MISSING
                    || ($outdated && $state === self::OUTDATED))),
            ])
            ->filter(fn (array $item) => $item['locales'] !== [])
            ->values();
    }

    /** @return list<string> */
    private function pendingLocales(Blog|Store $model): array
    {
        return array_keys(array_filter($this->status($model), fn (string $state) => $state !== self::CURRENT));
    }

    /**
     * Claude's answer made safe to store: HTML through the allowlist the
     * original went through, plain text as plain text.
     *
     * @param  array<string, string>  $source
     * @param  array<string, string>  $answer
     * @return array<string, string>
     *
     * @throws TranslationFailed
     */
    private function clean(Blog|Store $model, array $source, array $answer): array
    {
        $entry = [];

        foreach ($model->translatableFields() as $field => $type) {
            if (! isset($source[$field])) {
                continue;
            }

            $text = trim($answer[$field] ?? '');
            $text = $type === 'html' ? (string) $this->sanitizer->clean($text) : $text;

            if ($text === '') {
                throw new TranslationFailed("La traduction est incomplète ({$field}).");
            }

            // A mistyped address would be a broken photo or a wrong link.
            if ($type === 'html' && $this->addresses($text) !== $this->addresses((string) $this->sanitizer->clean($source[$field]))) {
                throw new TranslationFailed('La traduction a modifié une image ou un lien.');
            }

            $entry[$field] = $text;
        }

        return $entry;
    }

    /** @return list<string> every src and href, in a comparable order */
    private function addresses(string $html): array
    {
        preg_match_all('/\b(?:src|href)\s*=\s*["\']([^"\']*)["\']/i', $html, $found);

        $addresses = array_map('html_entity_decode', $found[1]);
        sort($addresses);

        return $addresses;
    }

    private function mark(Blog|Store $model, mixed $at): void
    {
        $this->write($model, 'translation_queued_at', $at);
    }

    /**
     * One column, past the model: no events (a save queues a translation) and
     * no new `updated_at` (the article itself did not change).
     */
    private function write(Blog|Store $model, string $column, mixed $value): void
    {
        $model->newQuery()->whereKey($model->id)->toBase()->update([$column => $value]);

        $model->setRawAttributes([
            ...$model->getAttributes(),
            $column => $value instanceof \DateTimeInterface ? $model->fromDateTime($value) : $value,
        ]);
        $model->syncOriginalAttribute($column);
    }
}
