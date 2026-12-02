<?php

namespace App\Services\Translation;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Log;
use Psr\Http\Client\ClientInterface;

/** What the Claude translators share: the client, one call, and reading its answer. */
abstract class ClaudeTranslator
{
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

    /**
     * Send one request (the SDK's camelCase params) and decode its JSON answer.
     *
     * @param  array<string, mixed>  $params
     * @return array{0: ?string, 1: ?string} stop reason, text
     *
     * @throws TranslationFailed
     */
    protected function send(array $params, int $timeout): array
    {
        try {
            $message = $this->client()->beta->messages->create(
                maxTokens: $params['maxTokens'],
                messages: $params['messages'],
                model: $params['model'],
                system: $params['system'],
                outputConfig: $params['outputConfig'],
                // Should Claude decline the text (it should not: this is shop
                // copy), the API retries on its default substitute.
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
                requestOptions: [
                    // The job retries, so the SDK does not.
                    'maxRetries' => 0,
                    'transporter' => $this->http ?? new Guzzle([
                        'timeout' => $timeout,
                        'connect_timeout' => 10,
                    ]),
                ],
            );
        } catch (APIException $e) {
            Log::warning('Claude translation failed: '.$e->getMessage());

            throw new TranslationFailed('Claude n’a pas pu faire la traduction pour le moment.', previous: $e);
        } catch (GuzzleException $e) {
            Log::warning('Claude translation timed out or could not connect: '.$e->getMessage());

            throw new TranslationFailed('Claude a mis trop de temps à répondre.', previous: $e);
        }

        return [$message->stopReason, $this->text($message->content)];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws TranslationFailed
     */
    protected function decode(?string $stopReason, ?string $json): array
    {
        if ($stopReason === 'refusal') {
            throw new TranslationFailed('Claude a refusé de faire la traduction.');
        }

        if ($stopReason === 'max_tokens') {
            throw new TranslationFailed('Le texte est trop long pour être traduit d’un seul tenant.');
        }

        $data = json_decode((string) $json, true);

        if (! is_array($data)) {
            throw new TranslationFailed('La réponse de Claude est illisible.');
        }

        return $data;
    }

    /** The first text block of an answer — the JSON. */
    protected function text(array $content): ?string
    {
        foreach ($content as $block) {
            if (($block->type ?? null) === 'text') {
                return $block->text;
            }
        }

        return null;
    }

    protected function client(): Client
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
