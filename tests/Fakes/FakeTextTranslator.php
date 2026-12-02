<?php

namespace Tests\Fakes;

use App\Services\Translation\TextTranslator;
use App\Services\Translation\TranslationFailed;
use Closure;

/**
 * Stands in for Claude: tags each field with the locale — "[en] Titre" — and
 * says a text is already in `$original`'s language.
 */
class FakeTextTranslator implements TextTranslator
{
    /** @var list<array{fields: array<string, string>, locale: string, subject: string}> */
    public array $calls = [];

    public bool $configured = true;

    public string $original = 'fr';

    public ?string $failWith = null;

    /** Runs while "Claude" works. */
    public ?Closure $meanwhile = null;

    /** Replaces the answer. */
    public ?Closure $answer = null;

    public function isConfigured(): bool
    {
        return $this->configured;
    }

    public function translate(array $fields, string $locale, string $subject, int $timeout): ?array
    {
        $this->calls[] = compact('fields', 'locale', 'subject');

        if ($this->failWith !== null) {
            throw new TranslationFailed($this->failWith);
        }

        if ($this->meanwhile !== null) {
            $meanwhile = $this->meanwhile;
            $this->meanwhile = null;
            $meanwhile();
        }

        if ($locale === $this->original) {
            return null;
        }

        return $this->answer !== null
            ? ($this->answer)($fields, $locale)
            : array_map(fn (string $text) => str_starts_with($text, '<')
                ? "<p>[{$locale}]</p>{$text}"
                : "[{$locale}] {$text}", $fields);
    }
}
