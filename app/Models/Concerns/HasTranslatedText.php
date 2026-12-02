<?php

namespace App\Models\Concerns;

use App\Services\TextTranslationService;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Support\Carbon;

/**
 * Free text shown to the public in French, English and Arabic, translated by
 * Claude in the background whenever the original changes
 * (TextTranslationService). The original stays in its own columns, in
 * whatever language it was written.
 *
 * `translations` holds, per locale, the translated fields and `source`, the
 * fingerprint of the original they were made from. The locale the original is
 * written in has only `source`: the original itself is shown there.
 *
 * @property array<string, array<string, string>>|null $translations
 * @property Carbon|null $translation_queued_at
 * @property-read bool $is_translating
 */
trait HasTranslatedText
{
    /**
     * The columns to translate, and whether each holds plain text or HTML.
     *
     * @return array<string, 'text'|'html'>
     */
    abstract public function translatableFields(): array;

    /** What the text is, in a few English words, for Claude. */
    abstract public function translationSubject(): string;

    /** Whether there is anything worth translating yet. */
    abstract public function wantsTranslation(): bool;

    /**
     * Columns whose change may call for a translation.
     *
     * @return list<string>
     */
    public function translationTriggers(): array
    {
        return array_keys($this->translatableFields());
    }

    public static function bootHasTranslatedText(): void
    {
        // Here rather than in each controller: a shop is written from the
        // signup, the seller's settings and three admin screens.
        static::saved(function (self $model) {
            if ($model->wasRecentlyCreated || $model->wasChanged($model->translationTriggers())) {
                app(TextTranslationService::class)->queue($model);
            }
        });
    }

    public function initializeHasTranslatedText(): void
    {
        $this->mergeCasts([
            'translations' => 'json:unicode',
            'translation_queued_at' => 'datetime',
        ]);

        // Raw models reach some seller and admin pages; the map is never theirs to read.
        $this->makeHidden(['translations', 'translation_queued_at']);
    }

    /**
     * A field in a language (the visitor's by default), falling back to the
     * original until it is translated — and to nothing when the original has
     * since been emptied.
     */
    public function textFor(string $field, ?string $locale = null): ?string
    {
        $original = $this->{$field};

        if (blank($original)) {
            return $original;
        }

        $translated = $this->translations[$locale ?? app()->getLocale()][$field] ?? null;

        return filled($translated) ? $translated : $original;
    }

    /** Whether a translation is waiting in, or running from, the queue. */
    protected function isTranslating(): Attribute
    {
        return Attribute::get(fn (): bool => $this->translation_queued_at !== null
            && $this->translation_queued_at->gt(now()->subMinutes(TextTranslationService::TRANSLATING_FOR_MINUTES)));
    }
}
