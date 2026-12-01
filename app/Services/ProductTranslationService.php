<?php

namespace App\Services;

use App\Jobs\TranslateProduct;
use App\Models\Product;
use App\Models\ProductVariantOption;
use App\Services\Translation\ProductTranslator;
use App\Services\Translation\TranslationFailed;
use Illuminate\Support\Collection;

/**
 * A product's English and Arabic text: what it is translated from, whether a
 * translation is still current, and writing translations — the desk's own
 * from the product form, and Claude's (ProductTranslator).
 *
 * Stored in `products.translations` (see the migration and Product::nameFor()):
 * per locale a name, a description, the variant options keyed by their French
 * text, and `source` — the fingerprint of the French the translation was made
 * from. When the French changes, the fingerprint no longer matches and the
 * translation reads as outdated until it is redone or confirmed.
 *
 * @phpstan-type Source array{name: string, description: ?string, options: list<string>}
 */
class ProductTranslationService
{
    public const MISSING = 'missing';

    public const OUTDATED = 'outdated';

    public const CURRENT = 'current';

    public function __construct(
        private readonly ProductTranslator $translator,
        private readonly HtmlSanitizer $sanitizer,
    ) {}

    /**
     * The French a saved product is translated from: its name, description,
     * and every distinct variant value and desk-named axis, in the order the
     * shopper meets them.
     *
     * @return Source
     */
    public function source(Product $product): array
    {
        $product->loadMissing('variants.options');

        $options = $product->variants
            ->sortBy('position')
            ->flatMap(fn ($variant) => $variant->options->flatMap(fn (ProductVariantOption $option) => [
                // The canonical axes ("Couleur") are translated with the rest
                // of the interface; only an axis the desk named itself is
                // this product's to translate.
                ...($option->type === 'other' ? [$option->name] : []),
                $option->value,
            ]));

        return [
            'name' => (string) $product->name,
            'description' => $product->description,
            'options' => $this->distinct($options),
        ];
    }

    /**
     * A short hash of the French — what a translation records as `source`.
     * Options are sorted first, so moving a variant up the list does not mark
     * every translation outdated.
     *
     * @param  Source  $source
     */
    public function fingerprint(array $source): string
    {
        $options = $source['options'];
        sort($options);

        return substr(sha1(json_encode([
            trim($source['name']),
            trim((string) $source['description']),
            $options,
        ], JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /**
     * Where each language stands: missing (never translated), outdated (the
     * French changed since), current. While the queue is on it the pages
     * show Product::$is_translating instead.
     *
     * @return array<string, string>
     */
    public function status(Product $product): array
    {
        $fingerprint = $this->fingerprint($this->source($product));

        return collect(Product::TRANSLATED_LOCALES)
            ->mapWithKeys(fn (string $locale) => [$locale => $this->statusOf($product, $locale, $fingerprint)])
            ->all();
    }

    private function statusOf(Product $product, string $locale, string $fingerprint): string
    {
        $entry = $product->translations[$locale] ?? null;

        if (! is_array($entry) || trim((string) ($entry['name'] ?? '')) === '') {
            return self::MISSING;
        }

        return ($entry['source'] ?? null) === $fingerprint ? self::CURRENT : self::OUTDATED;
    }

    /**
     * Translate a saved product now and store it — `products:translate --sync`.
     *
     * @param  list<string>  $locales
     *
     * @throws TranslationFailed
     */
    public function translateAndStore(Product $product, array $locales): void
    {
        $source = $this->source($product);

        $this->store($product, $this->translator->translate($source, $locales), $this->fingerprint($source));
    }

    /**
     * Store machine translations, made from the French that `$fingerprint`
     * names. Refused (false) when the French has changed since — a batch
     * answering hours later must not stamp an old translation as current.
     *
     * @param  array<string, array{name: string, description: ?string, options: array<string, string>}>  $translations
     */
    public function store(Product $product, array $translations, string $fingerprint): bool
    {
        // Read again: Claude took seconds to hours, and the French in memory
        // may be the old one.
        $product->refresh();

        $source = $this->source($product);

        if ($this->fingerprint($source) !== $fingerprint) {
            return false;
        }

        $all = $product->translations ?? [];

        foreach ($translations as $locale => $translation) {
            if (! in_array($locale, Product::TRANSLATED_LOCALES, true)) {
                continue;
            }

            $all[$locale] = [...$this->clean($translation, $source), 'source' => $fingerprint];
        }

        $this->write($product, $all);

        return true;
    }

    /**
     * Hand a saved product's translation to the queue, so the admin's save
     * returns at once. Nothing is queued when every language is current, or
     * when no Claude key is set (the storefront then keeps the French).
     *
     * The marker is what the admin pages turn into "traduction en cours";
     * run() clears it.
     */
    public function queue(Product $product): bool
    {
        if (! $this->translator->isConfigured() || $this->pendingLocales($product) === []) {
            return false;
        }

        $product->forceFill(['translation_queued_at' => now()])->saveQuietly();

        TranslateProduct::dispatch($product->id);

        return true;
    }

    /**
     * The queued work: translate what is missing or outdated, from the French
     * as it is now, and clear the marker — also when it fails (the job's
     * failed() calls finish()), so the spinner never outlives the work.
     *
     * @return bool false when the French changed while Claude was working: the
     *              result was refused and the job should run again on the new text
     *
     * @throws TranslationFailed
     */
    public function run(Product $product): bool
    {
        $locales = $this->pendingLocales($product);

        if ($locales === []) {
            $this->finish($product);

            return true;
        }

        $source = $this->source($product);
        $stored = $this->store(
            $product,
            $this->translator->translate($source, $locales),
            $this->fingerprint($source),
        );

        if ($stored) {
            $this->finish($product);
        }

        return $stored;
    }

    /** Clear the "translating" marker. */
    public function finish(Product $product): void
    {
        $product->forceFill(['translation_queued_at' => null])->saveQuietly();
    }

    /**
     * The languages still to translate: never done, or the French changed since.
     *
     * @return list<string>
     */
    private function pendingLocales(Product $product): array
    {
        $product->unsetRelation('variants');

        return array_keys(array_filter(
            $this->status($product),
            fn (string $state) => $state !== self::CURRENT,
        ));
    }

    /**
     * Products with a language to translate, and which languages — for
     * `products:translate`.
     *
     * @param  list<string>  $locales
     * @param  list<int>  $ids  only these products; every product when empty
     * @return Collection<int, array{product: Product, locales: list<string>}>
     */
    public function pending(array $locales, bool $outdated = false, bool $force = false, array $ids = []): Collection
    {
        return Product::query()
            ->when($ids !== [], fn ($query) => $query->whereKey($ids))
            ->with('variants.options')
            ->orderBy('id')
            ->get()
            ->map(function (Product $product) use ($locales, $outdated, $force) {
                $status = $this->status($product);

                $todo = array_values(array_filter($locales, fn (string $locale) => $force
                    || $status[$locale] === self::MISSING
                    || ($outdated && $status[$locale] === self::OUTDATED)));

                return ['product' => $product, 'locales' => $todo];
            })
            ->filter(fn (array $item) => $item['locales'] !== [])
            ->values();
    }

    /**
     * A translation made safe to store: the description through the same
     * allowlist as the French (it came from a model, or a form), and only the
     * options the product actually has.
     *
     * @param  array{name: string, description: ?string, options: array<string, string>}  $translation
     * @param  Source  $source
     * @return array{name: string, description: ?string, options: array<string, string>}
     */
    private function clean(array $translation, array $source): array
    {
        $options = [];

        foreach ($source['options'] as $french) {
            $label = trim((string) ($translation['options'][$french] ?? ''));

            if ($label !== '') {
                $options[$french] = mb_substr($label, 0, 100);
            }
        }

        return [
            'name' => mb_substr(trim($translation['name']), 0, 255),
            // No French description, nothing to show in its place.
            'description' => blank($source['description'])
                ? null
                : $this->sanitizer->cleanProse($translation['description'] ?? null),
            'options' => $options,
        ];
    }

    /**
     * @param  array<string, mixed>  $translations
     */
    private function write(Product $product, array $translations): void
    {
        $product->forceFill(['translations' => $translations === [] ? null : $translations])->save();

        // The Merchant feed is cached an hour per language; the English and
        // Arabic feeds carry these titles.
        GoogleMerchantFeedService::forget();
    }

    /**
     * @param  Collection<int, mixed>  $values
     * @return list<string>
     */
    private function distinct(Collection $values): array
    {
        return $values
            ->map(fn ($value) => trim((string) $value))
            ->filter(fn (string $value) => $value !== '')
            ->unique()
            ->values()
            ->all();
    }
}
