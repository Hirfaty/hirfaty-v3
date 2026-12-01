<?php

namespace App\Services\Translation;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Messages\Batches\MessageBatchIndividualResponse;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Log;
use Psr\Http\Client\ClientInterface;

/**
 * ProductTranslator on Claude, through the official SDK.
 *
 * One request per product carries every language asked for, and comes back
 * as JSON held to a schema (structured outputs), so nothing has to be fished
 * out of prose. The prompt is fixed: the same rules for the admin's button,
 * `--sync` and the batches.
 */
class ClaudeProductTranslator implements ProductTranslator
{
    /**
     * Room for a long description in two languages, Arabic being the
     * costlier one in tokens. A listing that does not fit comes back as a
     * failure rather than cut short.
     */
    private const MAX_TOKENS = 16000;

    /**
     * Under the queue's retry_after of 90 s (config/queue.php) — a call that
     * outlived it would be run again by a second worker. The job retries
     * (TranslateProduct), so the SDK does not.
     */
    private const TIMEOUT_SECONDS = 80;

    /** Language names as the prompt states them. */
    private const LANGUAGES = [
        'en' => 'English',
        'ar' => 'Arabic',
    ];

    private const SYSTEM = <<<'PROMPT'
        You translate product listings for Hirfaty, a marketplace for Moroccan artisans' work (rugs, pottery, zellige, leather, metalwork, woodwork, basketry, textiles). Buyers in Morocco and abroad read these listings; the French is the original, written by Hirfaty's team.

        Translate the listing you are given from French into each requested language:
        - English: natural, warm e-commerce English, as a quality craft shop would write it. Not a word-for-word rendering.
        - Arabic: Modern Standard Arabic (الفصحى), never Darija. Use the terms Arabic-speaking buyers search for. Arabic text is never italicised, so do not add emphasis that relies on it.

        Rules:
        - Say what the French says, no more and no less: do not add claims, materials, sizes, origins or praise, and do not drop any.
        - Keep the names of places, regions, tribes, workshops and people as they are, transliterated in Arabic (Beni Ouarain → بني وراين). Keep the established names of Moroccan crafts and objects recognisable: tajine/طاجين, zellige/زليج, tadelakt/تادلاكت, babouches/بلغة, kilim, boucherouite, fouta, pouf, moucharabieh/مشربية, dinanderie (copper and brass metalwork / النحاسيات).
        - Numbers, measurements and units stay exactly as written (e.g. "40 x 60 cm" stays "40 x 60 cm"; in Arabic write the unit as سم).
        - The description is HTML. Keep every tag and attribute exactly as it is, in the same order, and translate only the text between tags. Return "" when the description is empty.
        - Variant options are short labels a shopper picks from (colours, sizes, materials, finishes, patterns, or the name of an option group). Translate each as a short label in the same style; a size code or a measurement ("M", "XL", "Ø 30 cm") stays as it is. Return every option, with its French text unchanged in "source".
        PROMPT;

    private ?Client $client = null;

    /**
     * @param  ClientInterface|null  $http  The HTTP client the SDK sends
     *                                      through — the tests' stand-in for
     *                                      Anthropic. Null: Guzzle.
     */
    public function __construct(private readonly ?ClientInterface $http = null) {}

    public function isConfigured(): bool
    {
        return filled(config('services.anthropic.key'));
    }

    public function translate(array $source, array $locales): array
    {
        $params = $this->params($source, $locales);

        try {
            $message = $this->client()->beta->messages->create(
                maxTokens: $params['maxTokens'],
                messages: $params['messages'],
                model: $params['model'],
                system: $params['system'],
                outputConfig: $params['outputConfig'],
                // Should Claude decline the listing (it should not: this is
                // catalogue copy), the API retries on its default substitute
                // instead of failing the button.
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
                requestOptions: [
                    'maxRetries' => 0,
                    'transporter' => $this->http ?? new Guzzle([
                        'timeout' => self::TIMEOUT_SECONDS,
                        'connect_timeout' => 10,
                    ]),
                ],
            );
        } catch (APIException $e) {
            Log::warning('Claude translation failed: '.$e->getMessage());

            throw new TranslationFailed('Claude n’a pas pu traduire ce produit pour le moment.', previous: $e);
        } catch (GuzzleException $e) {
            Log::warning('Claude translation timed out or could not connect: '.$e->getMessage());

            throw new TranslationFailed('Claude a mis trop de temps à répondre.', previous: $e);
        }

        return $this->parse($message->stopReason, $this->text($message->content), $locales);
    }

    public function submitBatch(array $requests): string
    {
        $batchRequests = [];

        foreach ($requests as $id => $request) {
            $batchRequests[] = [
                'customID' => (string) $id,
                // No fallback here: the Batches API refuses the parameter. A
                // refused listing comes back as a failure and stays
                // untranslated for the next run.
                'params' => $this->params($request['source'], $request['locales']),
            ];
        }

        try {
            return $this->client()->messages->batches->create(requests: $batchRequests)->id;
        } catch (APIException $e) {
            throw new TranslationFailed('Claude a refusé le lot de traductions : '.$e->getMessage(), previous: $e);
        }
    }

    public function batchEnded(string $batchId): bool
    {
        try {
            return $this->client()->messages->batches->retrieve($batchId)->processingStatus === 'ended';
        } catch (APIException $e) {
            throw new TranslationFailed("Impossible de lire le lot {$batchId} : ".$e->getMessage(), previous: $e);
        }
    }

    public function batchResults(string $batchId): iterable
    {
        try {
            /** @var MessageBatchIndividualResponse $response */
            foreach ($this->client()->messages->batches->resultsStream($batchId) as $response) {
                $result = $response->result;

                if ($result->type !== 'succeeded') {
                    yield $response->customID => null;

                    continue;
                }

                try {
                    // Which languages this request asked for is in its id —
                    // ProductTranslationBatchService::requestId().
                    $locales = $this->localesFromId($response->customID);

                    yield $response->customID => $this->parse(
                        $result->message->stopReason,
                        $this->text($result->message->content),
                        $locales,
                    );
                } catch (TranslationFailed $e) {
                    Log::warning("Claude batch {$batchId}, {$response->customID}: {$e->getMessage()}");

                    yield $response->customID => null;
                }
            }
        } catch (APIException $e) {
            throw new TranslationFailed("Impossible de lire les résultats du lot {$batchId} : ".$e->getMessage(), previous: $e);
        }
    }

    /**
     * The Messages API request for one product, in the SDK's camelCase shape
     * — the batch takes it as `params` as it is.
     *
     * @param  array{name: string, description: ?string, options: list<string>}  $source
     * @param  list<string>  $locales
     * @return array<string, mixed>
     */
    public function params(array $source, array $locales): array
    {
        $languages = collect($locales)
            ->map(fn (string $locale) => (self::LANGUAGES[$locale] ?? $locale)." ({$locale})")
            ->implode(', ');

        $listing = json_encode([
            'name' => $source['name'],
            'description' => (string) ($source['description'] ?? ''),
            'options' => array_values($source['options']),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        return [
            'model' => config('services.anthropic.translation_model', 'claude-sonnet-5-5'),
            'maxTokens' => self::MAX_TOKENS,
            'system' => self::SYSTEM,
            'messages' => [[
                'role' => 'user',
                'content' => "Translate this listing from French into: {$languages}.\n\n<listing>\n{$listing}\n</listing>",
            ]],
            'outputConfig' => [
                'effort' => config('services.anthropic.translation_effort', 'low'),
                'format' => ['type' => 'json_schema', 'schema' => $this->schema($locales)],
            ],
        ];
    }

    /**
     * The JSON the answer is held to: per language a name and a description,
     * and one entry per option carrying its French text and each language.
     * An array of entries rather than an object keyed by the French: a
     * strict schema cannot describe keys it does not know.
     *
     * @param  list<string>  $locales
     * @return array<string, mixed>
     */
    private function schema(array $locales): array
    {
        $text = ['type' => 'string'];

        $listing = [
            'type' => 'object',
            'properties' => ['name' => $text, 'description' => $text],
            'required' => ['name', 'description'],
            'additionalProperties' => false,
        ];

        $option = [
            'type' => 'object',
            'properties' => ['source' => $text] + array_fill_keys($locales, $text),
            'required' => ['source', ...$locales],
            'additionalProperties' => false,
        ];

        return [
            'type' => 'object',
            'properties' => array_fill_keys($locales, $listing) + [
                'options' => ['type' => 'array', 'items' => $option],
            ],
            'required' => [...$locales, 'options'],
            'additionalProperties' => false,
        ];
    }

    /**
     * Read the JSON answer into translations by locale.
     *
     * @param  list<string>  $locales
     * @return array<string, array{name: string, description: ?string, options: array<string, string>}>
     *
     * @throws TranslationFailed
     */
    public function parse(?string $stopReason, ?string $json, array $locales): array
    {
        if ($stopReason === 'refusal') {
            throw new TranslationFailed('Claude a refusé de traduire ce produit.');
        }

        if ($stopReason === 'max_tokens') {
            throw new TranslationFailed('La description est trop longue pour être traduite d’un seul tenant.');
        }

        $data = json_decode((string) $json, true);

        if (! is_array($data)) {
            throw new TranslationFailed('La réponse de Claude est illisible.');
        }

        $translations = [];

        foreach ($locales as $locale) {
            $name = trim((string) ($data[$locale]['name'] ?? ''));

            if ($name === '') {
                throw new TranslationFailed("La réponse de Claude n’a pas de nom en « {$locale} ».");
            }

            $description = trim((string) ($data[$locale]['description'] ?? ''));

            $translations[$locale] = [
                'name' => $name,
                'description' => $description === '' ? null : $description,
                'options' => [],
            ];
        }

        foreach ((array) ($data['options'] ?? []) as $option) {
            $french = is_array($option) ? trim((string) ($option['source'] ?? '')) : '';

            if ($french === '') {
                continue;
            }

            foreach ($locales as $locale) {
                $label = trim((string) ($option[$locale] ?? ''));

                if ($label !== '') {
                    $translations[$locale]['options'][$french] = $label;
                }
            }
        }

        return $translations;
    }

    /**
     * The locales a batch request id carries: `p12-en_ar-…`
     * (ProductTranslationBatchService::requestId()).
     *
     * @return list<string>
     */
    private function localesFromId(string $id): array
    {
        $parts = explode('-', $id);

        return array_values(array_filter(explode('_', $parts[1] ?? '')));
    }

    /** The first text block of an answer — the JSON. */
    private function text(array $content): ?string
    {
        foreach ($content as $block) {
            if (($block->type ?? null) === 'text') {
                return $block->text;
            }
        }

        return null;
    }

    private function client(): Client
    {
        if (! $this->isConfigured()) {
            throw new TranslationFailed('Aucune clé Claude n’est configurée (ANTHROPIC_API_KEY) : la traduction automatique est indisponible.');
        }

        return $this->client ??= new Client(
            apiKey: (string) config('services.anthropic.key'),
            requestOptions: $this->http ? ['transporter' => $this->http] : null,
        );
    }
}
