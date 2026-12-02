<?php

use App\Jobs\TranslateText;
use App\Models\Blog;
use App\Models\Category;
use App\Models\City;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\TextTranslationService;
use App\Services\Translation\ClaudeTextTranslator;
use App\Services\Translation\TextTranslator;
use App\Services\Translation\TranslationFailed;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\Fakes\FakeTextTranslator;

/*
 * Journal articles and shop presentations in French, English and Arabic
 * (TextTranslationService). The queue is sync here: a save has translated by
 * the time it returns.
 */

beforeEach(function () {
    Storage::fake('public');
    $this->translator = new FakeTextTranslator;
    app()->instance(TextTranslator::class, $this->translator);
    $this->admin = User::factory()->create(['role' => 'super_admin']);
});

function article(array $attributes = []): Blog
{
    return Blog::create([
        'user_id' => test()->admin->id,
        'title' => 'Le zellige',
        'slug' => 'le-zellige-'.uniqid(),
        'excerpt' => 'Un art de Fès.',
        'content' => '<p>Un art ancien.</p>',
        'status' => Blog::STATUS_PUBLISHED,
        'published_at' => now(),
        ...$attributes,
    ]);
}

function shop(array $attributes = []): Store
{
    $category = Category::firstOrCreate(
        ['slug' => 'poterie'],
        ['name' => ['fr' => 'Poterie', 'ar' => 'فخار', 'en' => 'Pottery']],
    );

    return Store::create([
        'user_id' => User::factory()->create(['role' => 'seller'])->id,
        'store_name' => 'Atelier Safi',
        'slug' => 'atelier-safi-'.uniqid(),
        'category_id' => $category->id,
        'city_id' => City::firstOrCreate(['name' => 'Safi'])->id,
        'status' => 'active',
        'verification_status' => Store::VERIFICATION_APPROVED,
        'description' => 'Trois générations de potiers.',
        ...$attributes,
    ]);
}

// ── Articles ─────────────────────────────────────────────────────────

test('saving an article queues its translation without waiting for it', function () {
    Queue::fake();

    $this->actingAs($this->admin)->post(route('admin.blogs.store'), [
        'title' => 'Le zellige',
        'content' => '<p>Un art ancien.</p>',
        'status' => 'published',
    ])->assertSessionHasNoErrors();

    Queue::assertPushed(TranslateText::class);
    expect($this->translator->calls)->toBe([])
        ->and(Blog::sole()->is_translating)->toBeTrue();
});

test('an article is read in the language of its URL, title, body and page head', function () {
    $blog = article();

    expect($blog->refresh()->is_translating)->toBeFalse();

    $this->get("/en/blog/{$blog->slug}")
        ->assertSee('<title>[en] Le zellige — Hirfaty</title>', false)
        ->assertInertia(fn (Assert $page) => $page
            ->where('blog.title', '[en] Le zellige')
            ->where('blog.excerpt', '[en] Un art de Fès.')
            ->where('blog.content', '<p>[en]</p><p>Un art ancien.</p>')
            ->missing('blog.translations'));

    $this->get("/ar/blog/{$blog->slug}")
        ->assertInertia(fn (Assert $page) => $page->where('blog.title', '[ar] Le zellige'));

    // Already in French: the original, untouched.
    $this->get("/fr/blog/{$blog->slug}")
        ->assertInertia(fn (Assert $page) => $page
            ->where('blog.title', 'Le zellige')
            ->where('blog.content', '<p>Un art ancien.</p>'));
});

test('the admin always edits the original, whatever language they browse in', function () {
    $blog = article();

    $this->actingAs($this->admin)->withSession(['locale' => 'en', 'locale_choice' => 'en'])
        ->get(route('admin.blogs.edit', $blog))
        ->assertInertia(fn (Assert $page) => $page
            ->where('blog.title', 'Le zellige')
            ->where('blog.content', '<p>Un art ancien.</p>')
            ->where('blog.is_translated', true));

    $this->actingAs($this->admin)->withSession(['locale' => 'en', 'locale_choice' => 'en'])
        ->get(route('admin.blogs.index'))
        ->assertInertia(fn (Assert $page) => $page->where('blogs.data.0.title', 'Le zellige'));
});

test('only a change of text translates again', function () {
    $blog = article();
    expect($this->translator->calls)->toHaveCount(3);

    $blog->update(['status' => Blog::STATUS_ARCHIVED]);
    expect($this->translator->calls)->toHaveCount(3);

    $blog->update(['title' => 'Le zellige de Fès']);
    expect($this->translator->calls)->toHaveCount(6)
        ->and($blog->refresh()->textFor('title', 'en'))->toBe('[en] Le zellige de Fès');
});

test('a translation is dropped, not stamped current, when the article changed meanwhile', function () {
    $blog = Blog::withoutEvents(fn () => article());
    $this->translator->meanwhile = fn () => Blog::whereKey($blog->id)->toBase()->update(['title' => 'Autre titre']);

    $service = app(TextTranslationService::class);
    $service->translate($blog, 'en', 10);

    expect($blog->refresh()->translations)->toBeNull()
        ->and($service->status($blog)['en'])->toBe('missing');
});

test('a translation that alters an image or a link is refused', function () {
    $blog = Blog::withoutEvents(fn () => article(['content' => '<p>Voir <a href="https://hirfaty.com/a">ici</a></p>']));
    $this->translator->answer = fn (array $fields) => [
        ...$fields,
        'content' => '<p>See <a href="https://evil.example">here</a></p>',
    ];

    expect(fn () => app(TextTranslationService::class)->translate($blog, 'en', 10))->toThrow(TranslationFailed::class);
    expect($blog->refresh()->translations)->toBeNull();
});

test('translated HTML goes through the same allowlist as the article', function () {
    $blog = Blog::withoutEvents(fn () => article());
    $this->translator->answer = fn (array $fields) => [...$fields, 'content' => '<p>Old art.</p><script>alert(1)</script>'];

    app(TextTranslationService::class)->translate($blog, 'en', 10);

    expect($blog->refresh()->textFor('content', 'en'))->toContain('Old art.')->not->toContain('script');
});

test('the journal search finds an article in any language', function () {
    $blog = Blog::withoutEvents(fn () => article());
    $this->translator->answer = fn (array $fields, string $locale) => [...$fields, 'title' => $locale === 'ar' ? 'فن الزليج' : 'Moroccan mosaic'];

    foreach (['en', 'ar'] as $locale) {
        app(TextTranslationService::class)->translate($blog, $locale, 10);
    }

    Blog::withoutEvents(fn () => article(['title' => 'Le cuir', 'excerpt' => null]));

    foreach (['MOSAIC', 'زليج', 'zellige'] as $term) {
        $this->get('/en/blog?search='.urlencode($term))
            ->assertInertia(fn (Assert $page) => $page->where('blogs.total', 1));
    }
});

test('a failure leaves the original on the page and clears the marker', function () {
    Queue::fake();
    $blog = article();
    $this->translator->failWith = 'panne';
    $job = new TranslateText(Blog::class, $blog->id);

    expect(fn () => $job->handle(app(TextTranslationService::class)))->toThrow(TranslationFailed::class);
    $job->failed(null);

    expect($blog->refresh()->is_translating)->toBeFalse()
        ->and($blog->textFor('title', 'en'))->toBe('Le zellige');
});

// ── Shops ────────────────────────────────────────────────────────────

test('a shop presentation written in Arabic gets its French and English', function () {
    $this->translator->original = 'ar';
    $store = shop(['description' => 'ثلاثة أجيال من الخزافين']);

    foreach (['fr' => '[fr] ثلاثة أجيال من الخزافين', 'en' => '[en] ثلاثة أجيال من الخزافين', 'ar' => 'ثلاثة أجيال من الخزافين'] as $locale => $text) {
        $this->get("/{$locale}/stores/{$store->slug}")
            ->assertInertia(fn (Assert $page) => $page
                ->where('store.description', $text)
                ->missing('store.translations'));
    }
});

test('the product page shows its shop\'s presentation in the visitor\'s language', function () {
    $store = shop();
    $product = Product::create([
        'store_id' => $store->id,
        'category_id' => $store->category_id,
        'name' => 'Vase',
        'slug' => 'vase-1',
        'base_price' => 100,
        'stock' => 1,
        'status' => 'published',
        'visibility' => 'both',
    ]);

    $this->get("/en/products/{$product->slug}")
        ->assertInertia(fn (Assert $page) => $page
            ->where('product.store.description', '[en] Trois générations de potiers.'));
});

test('a shop is translated once approved, not at signup', function () {
    $store = shop(['verification_status' => Store::VERIFICATION_PENDING]);
    expect($this->translator->calls)->toBe([]);

    $store->update(['verification_status' => Store::VERIFICATION_APPROVED]);
    expect($this->translator->calls)->toHaveCount(3)
        ->and($store->refresh()->textFor('description', 'en'))->toBe('[en] Trois générations de potiers.');
});

test('a presentation emptied since shows nothing', function () {
    $store = shop();
    $store->update(['description' => null]);

    expect($store->refresh()->textFor('description', 'en'))->toBeNull();
});

test('the admin shop list says where the translation stands and can start it', function () {
    $store = Store::withoutEvents(fn () => shop());

    $this->actingAs($this->admin)->get(route('admin.stores.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('stores.data.0.is_translated', false)
            ->where('stores.data.0.is_translating', false));

    $this->actingAs($this->admin)->post(route('admin.stores.translate', $store))->assertSessionHas('success');

    expect($store->refresh()->textFor('description', 'ar'))->toBe('[ar] Trois générations de potiers.');
});

test('only the desk can start a translation', function () {
    $blog = article();
    $store = shop();
    $seller = User::factory()->create(['role' => 'seller']);

    $this->actingAs($seller)->post(route('admin.blogs.translate', $blog))->assertRoleDenied();
    $this->actingAs($seller)->post(route('admin.stores.translate', $store))->assertRoleDenied();
});

// ── content:translate ────────────────────────────────────────────────

test('the command translates what is missing, once', function () {
    [$blog, $store] = Blog::withoutEvents(fn () => Store::withoutEvents(fn () => [article(), shop()]));

    $this->artisan('content:translate --dry-run')->expectsOutputToContain('2 to translate')->assertSuccessful();
    expect($this->translator->calls)->toBe([]);

    $this->artisan('content:translate')->assertSuccessful();

    expect($blog->refresh()->textFor('title', 'en'))->toBe('[en] Le zellige')
        ->and($store->refresh()->textFor('description', 'en'))->toBe('[en] Trois générations de potiers.');

    $this->artisan('content:translate')->expectsOutputToContain('Nothing to translate');
});

test('the command can be limited to one shop, and refuses without a key', function () {
    [$one, $two] = Store::withoutEvents(fn () => [shop(), shop()]);

    $this->artisan('content:translate', ['type' => 'shops', '--id' => [$one->id]])->assertSuccessful();

    expect($one->refresh()->translations)->not->toBeNull()
        ->and($two->refresh()->translations)->toBeNull();

    $this->translator->configured = false;
    $this->artisan('content:translate')->assertFailed();
});

test('nothing is queued without a key', function () {
    Queue::fake();
    $this->translator->configured = false;

    expect(article()->is_translating)->toBeFalse();
    Queue::assertNothingPushed();
});

// ── The real translator, over a scripted HTTP client ─────────────────

function textTranslatorAnswering(array $answer, ?array &$sent = null): ClaudeTextTranslator
{
    config(['services.anthropic.key' => 'sk-ant-test']);

    return new ClaudeTextTranslator(new class($answer, $sent) implements ClientInterface
    {
        public function __construct(private array $answer, private ?array &$sent) {}

        public function sendRequest(RequestInterface $request): ResponseInterface
        {
            $this->sent = json_decode((string) $request->getBody(), true);

            return new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
                'content' => [['type' => 'text', 'text' => json_encode($this->answer)]],
                'stop_reason' => 'end_turn', 'stop_sequence' => null,
                'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            ]));
        }
    });
}

test('Claude is asked for one language, held to the fields sent', function () {
    $sent = null;
    $answer = textTranslatorAnswering(['already_in_language' => false, 'title' => 'Zellige'], $sent)
        ->translate(['title' => 'Le zellige'], 'en', 'journal article', 10);

    expect($answer)->toBe(['title' => 'Zellige'])
        ->and($sent['model'])->toBe('claude-opus-5-5')
        ->and($sent['messages'][0]['content'])->toContain('journal article into English (en)')->toContain('Le zellige')
        ->and($sent['output_config']['format']['schema']['required'])->toBe(['already_in_language', 'title']);
});

test('a text already in the language comes back as such', function () {
    expect(textTranslatorAnswering(['already_in_language' => true, 'title' => ''])
        ->translate(['title' => 'Le zellige'], 'fr', 'journal article', 10))->toBeNull();
});
