<?php

use App\Services\Translation\ClaudeProductTranslator;
use App\Services\Translation\TranslationFailed;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/*
 * ClaudeProductTranslator through the real SDK, over an HTTP client that
 * answers from a script instead of Anthropic: what is sent, and how the
 * answer is read.
 */

class ScriptedHttpClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @param  list<ResponseInterface>  $responses */
    public function __construct(private array $responses) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        return array_shift($this->responses) ?? new Response(500);
    }

    /** @return array<string, mixed> */
    public function body(int $index = 0): array
    {
        return json_decode((string) $this->requests[$index]->getBody(), true);
    }
}

function claudeMessage(array $answer, string $stopReason = 'end_turn'): array
{
    return [
        'id' => 'msg_01',
        'type' => 'message',
        'role' => 'assistant',
        'model' => 'claude-sonnet-5-5',
        'content' => [['type' => 'text', 'text' => json_encode($answer, JSON_UNESCAPED_UNICODE)]],
        'stop_reason' => $stopReason,
        'stop_sequence' => null,
        'usage' => ['input_tokens' => 120, 'output_tokens' => 80],
    ];
}

function jsonResponse(array $body): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_UNESCAPED_UNICODE));
}

beforeEach(function () {
    config(['services.anthropic.key' => 'sk-ant-test']);
});

$source = [
    'name' => 'Vase bleu',
    'description' => '<p>Un vase <strong>émaillé</strong>.</p>',
    'options' => ['Rouge', 'M'],
];

test('one request carries the listing, both languages and the answer\'s schema', function () use ($source) {
    $http = new ScriptedHttpClient([jsonResponse(claudeMessage([
        'en' => ['name' => 'Blue vase', 'description' => '<p>A <strong>glazed</strong> vase.</p>'],
        'ar' => ['name' => 'مزهرية زرقاء', 'description' => '<p>مزهرية <strong>مزججة</strong>.</p>'],
        'options' => [
            ['source' => 'Rouge', 'en' => 'Red', 'ar' => 'أحمر'],
            ['source' => 'M', 'en' => 'M', 'ar' => 'M'],
        ],
    ]))]);

    $translations = (new ClaudeProductTranslator($http))->translate($source, ['en', 'ar']);

    expect($translations)->toBe([
        'en' => ['name' => 'Blue vase', 'description' => '<p>A <strong>glazed</strong> vase.</p>', 'options' => ['Rouge' => 'Red', 'M' => 'M']],
        'ar' => ['name' => 'مزهرية زرقاء', 'description' => '<p>مزهرية <strong>مزججة</strong>.</p>', 'options' => ['Rouge' => 'أحمر', 'M' => 'M']],
    ]);

    $request = $http->requests[0];
    $body = $http->body();

    expect((string) $request->getUri())->toEndWith('/v1/messages')
        // API version 2026-10-21 takes the key as a bearer token.
        ->and($request->getHeaderLine('Authorization'))->toBe('Bearer sk-ant-test')
        ->and($request->getHeaderLine('anthropic-beta'))->toContain('server-side-fallback-2026-07-01')
        ->and($body['model'])->toBe('claude-sonnet-5-5')
        ->and($body['fallbacks'])->toBe('default')
        ->and($body['output_config']['effort'])->toBe('low')
        ->and($body['output_config']['format']['type'])->toBe('json_schema')
        ->and($body['output_config']['format']['schema']['required'])->toBe(['en', 'ar', 'options'])
        ->and($body['messages'][0]['content'])->toContain('English (en), Arabic (ar)')
        ->and($body['messages'][0]['content'])->toContain('"name": "Vase bleu"')
        ->and($body['system'])->toContain('Modern Standard Arabic');
});

test('a description left empty in French comes back as none', function () {
    $http = new ScriptedHttpClient([jsonResponse(claudeMessage([
        'en' => ['name' => 'Blue vase', 'description' => ''],
        'options' => [],
    ]))]);

    $translations = (new ClaudeProductTranslator($http))
        ->translate(['name' => 'Vase bleu', 'description' => null, 'options' => []], ['en']);

    expect($translations['en']['description'])->toBeNull();
});

test('a refusal or a cut-off answer is a failure, not a half translation', function (string $stopReason) {
    $http = new ScriptedHttpClient([jsonResponse(claudeMessage([], $stopReason))]);

    (new ClaudeProductTranslator($http))->translate(['name' => 'Vase', 'description' => null, 'options' => []], ['en']);
})->with(['refusal', 'max_tokens'])->throws(TranslationFailed::class);

test('an answer without a name is a failure', function () {
    $http = new ScriptedHttpClient([jsonResponse(claudeMessage(['en' => ['name' => ' ', 'description' => ''], 'options' => []]))]);

    (new ClaudeProductTranslator($http))->translate(['name' => 'Vase', 'description' => null, 'options' => []], ['en']);
})->throws(TranslationFailed::class);

test('an API error reaches the desk as a plain failure', function () {
    $http = new ScriptedHttpClient([new Response(400, ['Content-Type' => 'application/json'], json_encode([
        'type' => 'error',
        'error' => ['type' => 'invalid_request_error', 'message' => 'bad'],
    ]))]);

    (new ClaudeProductTranslator($http))->translate(['name' => 'Vase', 'description' => null, 'options' => []], ['en']);
})->throws(TranslationFailed::class);

test('without a key nothing is sent', function () {
    config(['services.anthropic.key' => null]);
    $http = new ScriptedHttpClient([]);
    $translator = new ClaudeProductTranslator($http);

    expect($translator->isConfigured())->toBeFalse();
    expect(fn () => $translator->translate(['name' => 'Vase', 'description' => null, 'options' => []], ['en']))
        ->toThrow(TranslationFailed::class);
    expect($http->requests)->toBe([]);
});

test('a batch sends one request per product under the caller\'s ids', function () use ($source) {
    $http = new ScriptedHttpClient([jsonResponse([
        'id' => 'msgbatch_01',
        'type' => 'message_batch',
        'processing_status' => 'in_progress',
        'request_counts' => ['processing' => 1, 'succeeded' => 0, 'errored' => 0, 'canceled' => 0, 'expired' => 0],
        'created_at' => '2026-12-01T10:00:00Z',
        'expires_at' => '2026-12-02T10:00:00Z',
        'ended_at' => null,
        'archived_at' => null,
        'cancel_initiated_at' => null,
        'results_url' => null,
    ])]);

    $id = (new ClaudeProductTranslator($http))->submitBatch([
        'p7-en_ar-0123456789abcdef' => ['source' => $source, 'locales' => ['en', 'ar']],
    ]);

    $body = $http->body();

    expect($id)->toBe('msgbatch_01')
        ->and((string) $http->requests[0]->getUri())->toEndWith('/v1/messages/batches')
        ->and($body['requests'][0]['custom_id'])->toBe('p7-en_ar-0123456789abcdef')
        ->and($body['requests'][0]['params']['model'])->toBe('claude-sonnet-5-5')
        ->and($body['requests'][0]['params']['output_config']['format']['type'])->toBe('json_schema')
        // The Batches API refuses fallbacks.
        ->and($body['requests'][0]['params'])->not->toHaveKey('fallbacks');
});

test('a finished batch\'s results are read by id, failures as null', function () {
    $succeeded = [
        'custom_id' => 'p7-en-0123456789abcdef',
        'result' => ['type' => 'succeeded', 'message' => claudeMessage([
            'en' => ['name' => 'Blue vase', 'description' => ''],
            'options' => [],
        ])],
    ];
    $errored = [
        'custom_id' => 'p8-en-0123456789abcdef',
        'result' => ['type' => 'errored', 'error' => ['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'x']]],
    ];

    $http = new ScriptedHttpClient([new Response(
        200,
        ['Content-Type' => 'application/x-jsonl'],
        json_encode($succeeded)."\n".json_encode($errored)."\n",
    )]);

    $results = iterator_to_array((new ClaudeProductTranslator($http))->batchResults('msgbatch_01'));

    expect($results['p7-en-0123456789abcdef']['en']['name'])->toBe('Blue vase')
        ->and($results['p8-en-0123456789abcdef'])->toBeNull();
});
