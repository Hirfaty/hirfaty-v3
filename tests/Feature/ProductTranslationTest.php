<?php

use App\Jobs\TranslateProduct;
use App\Models\Category;
use App\Models\City;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductTranslationBatch;
use App\Models\ProductVariant;
use App\Models\ProductVariantOption;
use App\Models\Store;
use App\Models\User;
use App\Services\ProductTranslationService;
use App\Services\Translation\ProductTranslator;
use App\Services\Translation\TranslationFailed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Fakes\FakeProductTranslator;

beforeEach(function () {
    Cache::flush();

    $this->translator = new FakeProductTranslator;
    app()->instance(ProductTranslator::class, $this->translator);

    $this->category = Category::create([
        'slug' => 'poterie',
        'name' => ['fr' => 'Poterie', 'ar' => 'فخار', 'en' => 'Pottery'],
    ]);

    $this->store = Store::create([
        'user_id' => User::factory()->create(['role' => 'seller'])->id,
        'store_name' => 'Atelier Safi',
        'slug' => 'atelier-safi',
        'category_id' => $this->category->id,
        'city_id' => City::create(['name' => 'Safi'])->id,
        'status' => 'active',
    ]);

    $this->admin = User::factory()->create(['role' => 'super_admin']);
});

function translatable(array $attributes = []): Product
{
    return Product::create(array_merge([
        'store_id' => test()->store->id,
        'category_id' => test()->category->id,
        'name' => 'Vase bleu',
        'slug' => 'vase-bleu-'.Str::random(5),
        'description' => '<p>Un vase tourné à la main.</p>',
        'base_price' => 300,
        'stock' => 3,
        'status' => 'published',
        'visibility' => 'both',
    ], $attributes));
}

/** @param  array<string, string>  $options  type => value */
function translatableVariant(Product $product, array $options, array $attributes = []): ProductVariant
{
    $product->update(['has_variants' => true, 'stock' => 0]);

    $variant = ProductVariant::create(array_merge([
        'product_id' => $product->id,
        'stock' => 2,
        'is_active' => true,
    ], $attributes));

    foreach ($options as $type => $value) {
        ProductVariantOption::create([
            'product_variant_id' => $variant->id,
            'type' => $type,
            'name' => ProductVariantOption::axisFor($type) ?? 'Gravure',
            'value' => $value,
        ]);
    }

    return $variant;
}

/** Translations as stored, stamped as made from the product's French as it is now. */
function translateNow(Product $product, array $translations): Product
{
    $service = app(ProductTranslationService::class);
    $service->store($product, $translations, $service->fingerprint($service->source($product)));

    return $product->refresh();
}

/** A product form submission — French only. */
function translationForm(array $overrides = []): array
{
    return array_replace_recursive([
        'name' => 'Vase bleu',
        'description' => '<p>Un vase tourné à la main.</p>',
        'store_id' => test()->store->id,
        'category_id' => test()->category->id,
        'base_price' => 300,
        'stock' => 3,
        'status' => 'published',
    ], $overrides);
}

// ── What the buyer reads ─────────────────────────────────────────────

test('the product page reads in the language of its URL', function () {
    $product = translateNow(translatable(), [
        'en' => ['name' => 'Blue vase', 'description' => '<p>A hand-thrown vase.</p>', 'options' => []],
        'ar' => ['name' => 'مزهرية زرقاء', 'description' => '<p>مزهرية مصنوعة يدويا.</p>', 'options' => []],
    ]);

    $this->get("/en/products/{$product->slug}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('product.name', 'Blue vase')
            ->where('product.description', '<p>A hand-thrown vase.</p>')
            ->where('product.description_text', 'A hand-thrown vase.')
            ->missing('product.translations'));

    $this->get("/ar/products/{$product->slug}")
        ->assertInertia(fn (Assert $page) => $page->where('product.name', 'مزهرية زرقاء'));

    $this->get("/fr/products/{$product->slug}")
        ->assertInertia(fn (Assert $page) => $page
            ->where('product.name', 'Vase bleu')
            ->where('product.description', '<p>Un vase tourné à la main.</p>'));
});

test('a language not translated yet shows the French', function () {
    $product = translatable();

    $this->get("/en/products/{$product->slug}")
        ->assertInertia(fn (Assert $page) => $page
            ->where('product.name', 'Vase bleu')
            ->where('product.description', '<p>Un vase tourné à la main.</p>'));
});

test('the page title and structured data are in the page language', function () {
    $product = translateNow(translatable(), [
        'en' => ['name' => 'Blue vase', 'description' => '<p>A hand-thrown vase.</p>', 'options' => []],
    ]);

    $this->get("/en/products/{$product->slug}")
        ->assertSee('<title>Blue vase — Hirfaty</title>', false)
        ->assertSee('<meta name="description" content="A hand-thrown vase.">', false)
        ->assertSee('"@type":"Product","name":"Blue vase"', false);
});

test('variant choices keep their French keys and show labels in the visitor\'s language', function () {
    $product = translatable();
    translatableVariant($product, ['color' => 'Rouge', 'other' => 'Initiales']);
    translatableVariant($product, ['color' => 'Bleu', 'other' => 'Initiales']);

    translateNow($product, [
        'en' => ['name' => 'Blue vase', 'description' => null, 'options' => [
            'Rouge' => 'Red', 'Bleu' => 'Blue', 'Gravure' => 'Engraving', 'Initiales' => 'Initials',
        ]],
    ]);

    $this->get("/en/products/{$product->slug}")
        ->assertInertia(fn (Assert $page) => $page
            // Canonical axis: the interface's own word for it.
            ->where('product.option_groups.0.name', 'Couleur')
            ->where('product.option_groups.0.label', 'Colour')
            ->where('product.option_groups.0.values.0.value', 'Rouge')
            ->where('product.option_groups.0.values.0.label', 'Red')
            // An axis the desk named: the product's translation.
            ->where('product.option_groups.1.name', 'Gravure')
            ->where('product.option_groups.1.label', 'Engraving')
            ->where('product.variants.0.label', 'Red / Initials')
            ->where('product.variants.0.options.0.value', 'Rouge')
            ->where('product.variants.0.options.0.label', 'Red'));
});

test('a stored French variant label reads in another language value by value', function () {
    $product = translatable();
    translatableVariant($product, ['color' => 'Rouge', 'dimension' => 'M']);

    translateNow($product, [
        'en' => ['name' => 'Blue vase', 'description' => null, 'options' => ['Rouge' => 'Red']],
    ]);

    // "M" has no translation of its own and stays as it is.
    expect($product->variantLabelFor('Rouge / M', 'en'))->toBe('Red / M')
        ->and($product->variantLabelFor('Rouge / M', 'fr'))->toBe('Rouge / M')
        ->and($product->variantLabelFor(null, 'en'))->toBeNull();
});

test('search finds a product by its name in any language', function () {
    translateNow(translatable(), [
        'en' => ['name' => 'Blue vase', 'description' => null, 'options' => []],
        'ar' => ['name' => 'مزهرية زرقاء', 'description' => null, 'options' => []],
    ]);
    translatable(['name' => 'Sans rapport']);

    $this->getJson(route('search.suggestions', ['q' => 'blue vase']))
        ->assertJsonPath('total', 1);

    // Typed with hā' for the tā' marbūṭa, as people often do.
    $this->getJson(route('search.suggestions', ['q' => 'مزهريه']))
        ->assertJsonPath('total', 1);

    $this->getJson(route('search.suggestions', ['q' => 'vase bleu']))
        ->assertJsonPath('total', 1);
});

test('search suggestions are named in the visitor\'s language', function () {
    translateNow(translatable(), [
        'en' => ['name' => 'Blue vase', 'description' => null, 'options' => []],
    ]);

    $this->get('/en/about');

    $this->getJson(route('search.suggestions', ['q' => 'vase']))
        ->assertJsonPath('products.0.name', 'Blue vase');
});

test('the English Merchant feed carries the English titles', function () {
    $product = translatable();
    Media::create([
        'mediable_type' => Product::class,
        'mediable_id' => $product->id,
        'type' => 'image',
        'path' => 'products/x.jpg',
        'url' => 'https://cdn.example/x.jpg',
        'order' => 0,
    ]);

    // Cached before the translation: saving one must drop the feed.
    $this->get('/feeds/google/en.xml')->assertOk();

    translateNow($product, [
        'en' => ['name' => 'Blue vase', 'description' => '<p>A hand-thrown vase.</p>', 'options' => []],
    ]);

    $feed = simplexml_load_string($this->get('/feeds/google/en.xml')->getContent());
    $item = $feed->channel->item[0]->children('http://base.google.com/ns/1.0');

    expect((string) $item->title)->toBe('Blue vase')
        ->and((string) $item->description)->toBe('A hand-thrown vase.');
});

// ── The desk's form: French only, translated in the background ──────

test('saving a product queues its translation and does not wait for it', function () {
    Queue::fake();

    $this->actingAs($this->admin)
        ->post(route('admin.products.store'), translationForm())
        ->assertSessionHasNoErrors();

    $product = Product::firstOrFail();

    Queue::assertPushed(TranslateProduct::class, fn ($job) => $job->productId === $product->id);

    // Claude has not been called, and the product reads as translating.
    expect($this->translator->calls)->toBe([])
        ->and($product->is_translating)->toBeTrue()
        ->and($product->translations)->toBeNull();
});

test('the queued job translates the product, variants included, and clears the marker', function () {
    $this->actingAs($this->admin)
        ->post(route('admin.products.store'), translationForm([
            'stock' => null,
            'variants' => [
                ['stock' => 2, 'options' => [['type' => 'color', 'value' => 'Rouge']]],
                ['stock' => 2, 'options' => [['type' => 'color', 'value' => 'Bleu']]],
            ],
        ]))
        ->assertSessionHasNoErrors();

    // The queue is sync in tests: the job has already run.
    $product = Product::firstOrFail();

    expect($product->nameFor('en'))->toBe('[en] Vase bleu')
        ->and($product->nameFor('ar'))->toBe('[ar] Vase bleu')
        ->and($product->optionFor('Rouge', 'en'))->toBe('[en] Rouge')
        ->and($product->optionFor('Bleu', 'ar'))->toBe('[ar] Bleu')
        ->and($product->is_translating)->toBeFalse()
        ->and(app(ProductTranslationService::class)->status($product))->toBe(['en' => 'current', 'ar' => 'current']);
});

test('editing the French translates again; an untouched save does not', function () {
    $this->actingAs($this->admin)->post(route('admin.products.store'), translationForm());
    $product = Product::firstOrFail();
    expect($this->translator->calls)->toHaveCount(1);

    $this->actingAs($this->admin)
        ->post(route('admin.products.update', $product), translationForm())
        ->assertSessionHasNoErrors();
    expect($this->translator->calls)->toHaveCount(1);

    $this->actingAs($this->admin)
        ->post(route('admin.products.update', $product), translationForm(['name' => 'Vase bleu de Safi']))
        ->assertSessionHasNoErrors();

    expect($this->translator->calls)->toHaveCount(2)
        ->and($product->refresh()->nameFor('en'))->toBe('[en] Vase bleu de Safi');
});

test('nothing is queued without a Claude key', function () {
    Queue::fake();
    $this->translator->configured = false;

    $this->actingAs($this->admin)->post(route('admin.products.store'), translationForm());

    Queue::assertNothingPushed();
    expect(Product::firstOrFail()->is_translating)->toBeFalse();
});

test('a job that fails for good clears the translating marker', function () {
    $this->translator->failWith = 'Claude est en panne.';
    $product = translatable(['translation_queued_at' => now()]);

    $job = new TranslateProduct($product->id);

    expect(fn () => $job->handle(app(ProductTranslationService::class)))->toThrow(TranslationFailed::class);

    $job->failed(new TranslationFailed('x'));

    expect($product->refresh()->is_translating)->toBeFalse()
        ->and($product->translations)->toBeNull();
});

test('a marker left by a dead worker stops showing after a while', function () {
    $product = translatable(['translation_queued_at' => now()->subMinutes(Product::TRANSLATING_FOR_MINUTES + 1)]);

    expect($product->is_translating)->toBeFalse();
});

test('French edited while Claude was working: the stale answer is refused', function () {
    $product = translatable();
    $service = app(ProductTranslationService::class);
    $fingerprint = $service->fingerprint($service->source($product));

    Product::whereKey($product->id)->update(['name' => 'Vase bleu nuit']);

    expect($service->store($product, [
        'en' => ['name' => 'Blue vase', 'description' => null, 'options' => []],
    ], $fingerprint))->toBeFalse();
});

test('the product page and the list expose is_translating', function () {
    $product = translatable(['translation_queued_at' => now()]);

    $this->actingAs($this->admin)
        ->get(route('admin.products.show', $product))
        ->assertInertia(fn (Assert $page) => $page->where('product.is_translating', true));

    $this->actingAs($this->admin)
        ->get(route('admin.products.index'))
        ->assertInertia(fn (Assert $page) => $page->where('products.data.0.is_translating', true));
});

test('the products table and the product page carry each translation and its state', function () {
    $product = translatable();
    translatableVariant($product, ['color' => 'Rouge']);
    translateNow($product->refresh(), [
        'en' => ['name' => 'Blue vase', 'description' => '<p>A vase.</p>', 'options' => ['Rouge' => 'Red']],
        'ar' => ['name' => 'مزهرية', 'description' => null, 'options' => []],
    ]);

    $this->actingAs($this->admin)
        ->get(route('admin.products.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('products.data.0.translations.en.name', 'Blue vase')
            ->where('products.data.0.translations.en.options.Rouge', 'Red')
            ->where('products.data.0.variants.0.options.0.value', 'Rouge')
            ->where('products.data.0.translation_status', ['en' => 'current', 'ar' => 'current']));

    $this->actingAs($this->admin)
        ->get(route('admin.products.show', $product))
        ->assertInertia(fn (Assert $page) => $page
            ->where('product.translations.ar.name', 'مزهرية')
            ->where('translationStatus.en', 'current'));

    // The French changed since: the dialog must say so.
    $product->refresh()->update(['name' => 'Vase vert']);

    $this->actingAs($this->admin)
        ->get(route('admin.products.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('products.data.0.translation_status', ['en' => 'outdated', 'ar' => 'outdated']));
});

test('Retraduire queues the translation again', function () {
    Queue::fake();
    $product = translatable();

    $this->actingAs($this->admin)
        ->post(route('admin.products.translate', $product))
        ->assertSessionHas('success');

    Queue::assertPushed(TranslateProduct::class);
    expect($product->refresh()->is_translating)->toBeTrue();
});

test('Retraduire says so when there is nothing to do', function () {
    $product = translateNow(translatable(), [
        'en' => ['name' => 'Blue vase', 'description' => null, 'options' => []],
        'ar' => ['name' => 'مزهرية', 'description' => null, 'options' => []],
    ]);

    $this->actingAs($this->admin)
        ->post(route('admin.products.translate', $product))
        ->assertSessionHas('error');
});

test('only the desk can use Retraduire', function () {
    $this->actingAs(User::factory()->create(['role' => 'buyer']))
        ->post(route('admin.products.translate', translatable()))
        ->assertRoleDenied();
});

test('the admin list can show only products missing a translation', function () {
    $done = translateNow(translatable(['name' => 'Traduit']), [
        'en' => ['name' => 'Translated', 'description' => null, 'options' => []],
        'ar' => ['name' => 'مترجم', 'description' => null, 'options' => []],
    ]);
    $half = translateNow(translatable(['name' => 'À moitié']), [
        'en' => ['name' => 'Half', 'description' => null, 'options' => []],
    ]);
    $none = translatable(['name' => 'Pas traduit']);

    $this->actingAs($this->admin)
        ->get(route('admin.products.index', ['translation' => 'missing']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('products.total', 2)
            ->where('products.data', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all() === [$half->id, $none->id]));
});

// ── products:translate ───────────────────────────────────────────────

test('--dry-run lists what would be translated and calls nothing', function () {
    translatable();

    $this->artisan('products:translate --dry-run')
        ->expectsOutputToContain('1 product(s) to translate, 2 translation(s)')
        ->assertSuccessful();

    expect($this->translator->calls)->toBe([])
        ->and($this->translator->batches)->toBe([]);
});

test('--sync translates what is missing and leaves a current translation alone', function () {
    $missing = translatable(['name' => 'Jarre']);
    $current = translateNow(translatable(['name' => 'Plat']), [
        'en' => ['name' => 'Dish, by hand', 'description' => null, 'options' => []],
        'ar' => ['name' => 'طبق', 'description' => null, 'options' => []],
    ]);

    $this->artisan('products:translate --sync')->assertSuccessful();

    expect($missing->refresh()->nameFor('en'))->toBe('[en] Jarre')
        ->and($missing->nameFor('ar'))->toBe('[ar] Jarre')
        ->and($current->refresh()->nameFor('en'))->toBe('Dish, by hand')
        ->and($this->translator->calls)->toHaveCount(1);
});

test('--outdated also redoes a translation whose French changed', function () {
    $product = translateNow(translatable(['name' => 'Plat']), [
        'en' => ['name' => 'Dish', 'description' => null, 'options' => []],
        'ar' => ['name' => 'طبق', 'description' => null, 'options' => []],
    ]);
    $product->update(['name' => 'Grand plat']);

    $this->artisan('products:translate --sync')->expectsOutputToContain('Nothing to translate');
    $this->artisan('products:translate --sync --outdated')->assertSuccessful();

    expect($product->refresh()->nameFor('en'))->toBe('[en] Grand plat');
});

test('a batch is written back once Claude has finished it', function () {
    $product = translatable();
    translatableVariant($product, ['color' => 'Rouge']);
    $this->translator->ended = false;

    $this->artisan('products:translate')->expectsOutputToContain('Batch msgbatch_1 sent')->assertSuccessful();

    // Still running: nothing written yet.
    $this->artisan('products:translate-collect')->expectsOutputToContain('1 batch(es) still running');
    expect($product->refresh()->translations)->toBeNull();

    $this->translator->ended = true;
    $this->artisan('products:translate-collect')->assertSuccessful();

    expect($product->refresh()->nameFor('en'))->toBe('[en] Vase bleu')
        ->and($product->optionFor('Rouge', 'ar'))->toBe('[ar] Rouge')
        ->and(app(ProductTranslationService::class)->status($product))->toBe(['en' => 'current', 'ar' => 'current'])
        ->and(ProductTranslationBatch::first())
        ->status->toBe('collected')
        ->applied->toBe(1);

    // Collected once only.
    $this->artisan('products:translate-collect')->expectsOutputToContain('No translation batch waiting');
});

test('a batch result is not written over French that changed while it ran', function () {
    $product = translatable();
    $this->translator->ended = false;
    $this->artisan('products:translate');

    $product->update(['name' => 'Vase bleu nuit']);

    $this->translator->ended = true;
    $this->artisan('products:translate-collect');

    expect($product->refresh()->translations)->toBeNull()
        ->and(ProductTranslationBatch::first()->skipped)->toBe(1);
});

test('without a key the command refuses rather than half-running', function () {
    translatable();
    $this->translator->configured = false;

    $this->artisan('products:translate')
        ->expectsOutputToContain('ANTHROPIC_API_KEY is not set')
        ->assertFailed();
});
