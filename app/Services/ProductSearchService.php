<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ProductSearchService
{
    /** Shortest term worth querying — one letter matches most of the catalogue. */
    public const MIN_TERM_LENGTH = 2;

    /**
     * What each accented letter is searched as. The last row is the same
     * accents stored as a separate combining mark, as text pasted from a Mac
     * can be.
     */
    private const FOLDS = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'ae',
        'ç' => 'c',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
        'ñ' => 'n',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'œ' => 'oe',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
        'ý' => 'y', 'ÿ' => 'y',
        "\u{0300}" => '', "\u{0301}" => '', "\u{0302}" => '', "\u{0303}" => '', "\u{0308}" => '', "\u{0327}" => '',
    ];

    /**
     * The Arabic spellings searched as one: the alef forms with a hamza or
     * madda as a bare alef, tā' marbūṭa as hā', alef maqṣūra as yā', and no
     * tatweel or short-vowel marks — so "طاجين" finds "طَاجِين" and "أواني"
     * finds "اواني". Applied to the term and to the Arabic translations.
     */
    private const ARABIC_FOLDS = [
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي',
        'ـ' => '', "\u{064B}" => '', "\u{064C}" => '', "\u{064D}" => '', "\u{064E}" => '',
        "\u{064F}" => '', "\u{0650}" => '', "\u{0651}" => '', "\u{0652}" => '',
    ];

    /**
     * Narrow a product query to rows matching a free-text term.
     *
     * Shared by the listing and the header's live suggestions so the two can
     * never disagree about what a search means.
     *
     * Every language is searched whatever the visitor reads in: an English
     * visitor typing "tagine" and an Arabic one typing "طاجين" both find the
     * tajines, as does anyone typing the French.
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public function applyTerm(Builder $query, string $term): Builder
    {
        $needle = $this->needle($term);

        return $query->where(function (Builder $q) use ($needle) {
            $q->whereRaw($this->foldedLike('products.name'), [$needle])
                ->orWhereRaw($this->foldedLike('products.description'), [$needle]);

            foreach (Product::TRANSLATED_LOCALES as $locale) {
                foreach (['name', 'description'] as $field) {
                    $q->orWhereRaw($this->foldedLike($this->translation($locale, $field), $locale === 'ar'), [$needle]);
                }
            }

            $q->orWhereHas(
                'store',
                fn ($s) => $s->whereRaw($this->foldedLike('stores.store_name'), [$needle])
            );
        });
    }

    /**
     * One translated field (of a product by default) as an SQL expression (NULL while it
     * is untranslated). The arguments go into the SQL as written:
     * only ever pass the constants.
     */
    public function translation(string $locale, string $field, string $table = 'products'): string
    {
        return DB::getDriverName() === 'pgsql'
            ? "({$table}.translations->'{$locale}'->>'{$field}')"
            : "json_extract({$table}.translations, '$.{$locale}.{$field}')";
    }

    /**
     * The LIKE pattern for a term, to bind to foldedLike(): lower case and
     * without accents, so "EMAILLE" and "émaillé" search for the same thing.
     */
    public function needle(string $term): string
    {
        return '%'.strtr(strtr(mb_strtolower($term), self::FOLDS), self::ARABIC_FOLDS).'%';
    }

    /**
     * A `column LIKE ?` that ignores case and accents in the column.
     *
     * Folded on both sides rather than a bare LIKE: Postgres — which this app
     * runs — treats LIKE as case- and accent-sensitive, so a shopper typing
     * "tajine emaille" matched nothing against "Tajine émaillé".
     *
     * Postgres uses its unaccent extension: the REPLACE() chain below took six
     * times as long over 5,000 products, too slow for suggestions fired as the
     * shopper types. The chain is for the SQLite used locally and in tests,
     * whose LOWER() leaves non-ASCII letters alone — hence the capitals.
     *
     * An Arabic column is folded the Arabic way instead (ARABIC_FOLDS);
     * unaccent knows nothing of Arabic.
     *
     * `$column` goes into the SQL as written: never pass it user input.
     */
    public function foldedLike(string $column, bool $arabic = false): string
    {
        if ($arabic) {
            return $this->arabicFolded($column).' LIKE ?';
        }

        $pattern = DB::getDriverName() === 'pgsql' ? 'unaccent(?)' : '?';

        return $this->folded($column)." LIKE {$pattern}";
    }

    /**
     * An Arabic column folded as ARABIC_FOLDS folds the term. Postgres's
     * translate() maps each letter of the first list onto the second and
     * drops the ones past its end — the marks; SQLite has to REPLACE().
     */
    private function arabicFolded(string $column): string
    {
        $from = '';
        $to = '';
        $drop = '';

        foreach (self::ARABIC_FOLDS as $letter => $plain) {
            if ($plain === '') {
                $drop .= $letter;
            } else {
                $from .= $letter;
                $to .= $plain;
            }
        }

        if (DB::getDriverName() === 'pgsql') {
            return "translate(LOWER({$column}), '{$from}{$drop}', '{$to}')";
        }

        $sql = "LOWER({$column})";

        foreach (self::ARABIC_FOLDS as $letter => $plain) {
            $sql = "REPLACE({$sql}, '{$letter}', '{$plain}')";
        }

        return $sql;
    }

    /**
     * A column in lower case and without accents: what foldedLike() matches
     * on, and what an alphabetical sort orders by, so "Éventail" files among
     * the E rather than after the Z.
     *
     * `$column` goes into the SQL as written: never pass it user input.
     */
    public function folded(string $column): string
    {
        if (DB::getDriverName() === 'pgsql') {
            return "unaccent(LOWER({$column}))";
        }

        $sql = "LOWER({$column})";

        foreach (self::FOLDS as $accented => $plain) {
            $sql = "REPLACE({$sql}, '{$accented}', '{$plain}')";

            if (($capital = mb_strtoupper($accented)) !== $accented) {
                $sql = "REPLACE({$sql}, '{$capital}', '{$plain}')";
            }
        }

        return $sql;
    }

    /**
     * The handful of pieces shown under the header's search field as the
     * shopper types.
     *
     * Deliberately not the listing's paginated payload: this is a preview, so
     * it carries only what a suggestion row draws, and it applies the same
     * storefront + audience gates the listing does, for the price list the
     * visitor is browsing in (PriceModeService) — the box never offers a piece
     * the listing it hands off to would not show.
     *
     * @return array<int, array<string, mixed>>
     */
    public function suggest(string $audience, string $term, int $limit = 6): array
    {
        $term = trim($term);

        if (mb_strlen($term) < self::MIN_TERM_LENGTH) {
            return [];
        }

        $query = Product::query()
            ->storefront()
            ->whereIn('visibility', ['both', $audience])
            ->with(['store', 'category', 'images']);

        $needle = $this->needle($term);
        $locale = app()->getLocale();
        $nameHit = $this->foldedLike('products.name');
        $bindings = [$needle];

        // The name in the visitor's language counts as a name hit too.
        if (in_array($locale, Product::TRANSLATED_LOCALES, true)) {
            $nameHit .= ' OR '.$this->foldedLike($this->translation($locale, 'name'), $locale === 'ar');
            $bindings[] = $needle;
        }

        $products = $this->applyTerm($query, $term)
            /*
             * A name hit outranks a description or shop-name hit: someone
             * typing "tajine" wants the tajines, not every product whose blurb
             * mentions one. `id` breaks ties so the list is stable between
             * keystrokes rather than reshuffling under the cursor.
             */
            ->orderByRaw("CASE WHEN {$nameHit} THEN 0 ELSE 1 END", $bindings)
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return $products->map(fn (Product $product) => [
            'id' => $product->id,
            'name' => $product->nameFor(),
            'slug' => $product->slug,
            'price' => $product->priceFor($audience),
            'image' => $product->images->first()?->url,
            'store_name' => $product->store?->store_name,
            // `name` is a per-locale map on the model; only ever ship the
            // resolved string.
            'category_name' => $product->category?->translated_name,
        ])->all();
    }

    /**
     * How many pieces the term matches in total, so the panel can offer
     * "see all N results" rather than implying the preview is the whole set.
     */
    public function countFor(string $audience, string $term): int
    {
        $term = trim($term);

        if (mb_strlen($term) < self::MIN_TERM_LENGTH) {
            return 0;
        }

        return $this->applyTerm(
            Product::query()
                ->storefront()
                ->whereIn('visibility', ['both', $audience]),
            $term
        )->count();
    }
}
