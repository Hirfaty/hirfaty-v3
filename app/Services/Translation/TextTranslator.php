<?php

namespace App\Services\Translation;

/**
 * Turns an article or a presentation into another language. An interface so
 * the tests can stand in for Claude (ClaudeTextTranslator).
 */
interface TextTranslator
{
    /** Whether a key is configured — without one every call would fail. */
    public function isConfigured(): bool;

    /**
     * @param  array<string, string>  $fields  text or HTML, by field name
     * @param  string  $subject  what the text is, in English
     * @param  int  $timeout  seconds to wait
     * @return array<string, string>|null by field name; null when the text is
     *                                    already in that language
     *
     * @throws TranslationFailed
     */
    public function translate(array $fields, string $locale, string $subject, int $timeout): ?array;
}
