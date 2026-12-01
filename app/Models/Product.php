<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    /**
     * The language `name`, `description` and the variant options are written
     * in. Parcels, customs, Arabic invoices (dompdf cannot shape Arabic) and
     * the back office read it as it is.
     */
    public const SOURCE_LOCALE = 'fr';

    /** The languages `translations` holds the text in. */
    public const TRANSLATED_LOCALES = ['en', 'ar'];

    /** Audience whose price list applies to a normal (retail) buyer. */
    public const AUDIENCE_INDIVIDUAL = 'individual';

    /** Audience whose price list applies to a bulk/professional buyer. */
    public const AUDIENCE_PROFESSIONAL = 'professional';

    protected $fillable = [
        'store_id', 'category_id', 'name', 'slug', 'sku',
        'description', 'base_price', 'sale_price',
        'professional_price', 'professional_sale_price',
        'stock', 'min_order_qty_professional',
        'visibility', 'has_variants',
        'status', 'average_rating',
        'rejection_reason', 'reviewed_by', 'reviewed_at',
        // Shipping profile — see ProductShippingService. `origin_country` is
        // deliberately absent: it is the column default (MA) until sellers
        // ship from their own countries.
        'weight', 'weight_unit', 'length', 'width', 'height', 'dimension_unit',
        'hs_code', 'customs_description', 'is_fragile', 'handling_days',
        // Written only through ProductTranslationService — see nameFor().
        'translations', 'translation_queued_at',
    ];

    /**
     * How long a queued translation is believed to be running. A worker that
     * died leaves the marker behind; past this the product stops showing the
     * spinner and can be translated again.
     */
    public const TRANSLATING_FOR_MINUTES = 15;

    /** Serialised with the product so the admin pages can show the spinner. */
    protected $appends = ['is_translating'];

    protected $casts = [
        'base_price' => 'decimal:2',
        'sale_price' => 'decimal:2',
        'professional_price' => 'decimal:2',
        'professional_sale_price' => 'decimal:2',
        'average_rating' => 'decimal:2',
        'has_variants' => 'boolean',
        'weight' => 'decimal:3',
        'length' => 'decimal:2',
        'width' => 'decimal:2',
        'height' => 'decimal:2',
        'is_fragile' => 'boolean',
        'handling_days' => 'integer',
        // `unicode`: Arabic is stored as Arabic, not as six-byte \u escapes.
        'translations' => 'json:unicode',
        'translation_queued_at' => 'datetime',
    ];

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * Buyers' ratings of this piece.
     *
     * Distinct from `reviewed_by`/`reviewed_at` in `$fillable` above, which is
     * the *admin* moderation stamp on the listing rather than any customer's
     * opinion of it.
     *
     * `average_rating` is derived from these and should only ever be written
     * by `ReviewService`. It sits in `$fillable` above for historical reasons
     * — nothing currently submits it — but it is mass-assignable, so a future
     * form that innocently includes it would let the cached figure drift from
     * the rows below.
     */
    public function reviews()
    {
        return $this->hasMany(ProductReview::class);
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function media()
    {
        return $this->morphMany(Media::class, 'mediable')->orderBy('order');
    }

    public function images()
    {
        return $this->morphMany(Media::class, 'mediable')
            ->where('type', 'image')
            ->orderBy('order');
    }

    public function videos()
    {
        return $this->morphMany(Media::class, 'mediable')
            ->where('type', 'video');
    }

    public function variants()
    {
        // chaperone() hands each loaded variant this product as its `product`.
        // A variant without its own price falls back to the parent's, and
        // without it every such variant re-queried the product it came from.
        return $this->hasMany(ProductVariant::class)->orderBy('position')->chaperone();
    }

    public function wishlists()
    {
        return $this->hasMany(Wishlist::class);
    }

    /**
     * Everything the storefront is allowed to show and sell.
     *
     * `published` alone is no longer enough by default: an admin can publish a
     * product before its price has been agreed (base_price NULL), and an
     * unpriced product has no figure to put on a card, sort by, or bill.
     *
     * Nor is a published product enough when its shop is not: a store an
     * admin switched off, or one whose seller was blocked, takes every piece
     * it holds off sale with it (Store::scopeSelling).
     *
     * Every public query goes through here rather than repeating the
     * conditions, so "priced" or "seller not blocked" can never be remembered
     * in one listing and forgotten in another.
     */
    public function scopeStorefront($query)
    {
        return $query->where('status', 'published')
            ->whereNotNull('base_price')
            ->whereHas('store', fn ($store) => $store->selling());
    }

    /**
     * Priced, and therefore quotable and billable. The row-level counterpart
     * of scopeStorefront() — used on a product already in hand (a cart line,
     * a checkout item) where re-querying would be wasteful.
     */
    public function isPriced(): bool
    {
        return $this->base_price !== null;
    }

    /**
     * Effective unit price for an audience, preferring an active sale price.
     *
     * Professional pricing is optional — a product sold only at retail falls
     * back to the normal price rather than returning null and breaking totals.
     */
    public function priceFor(string $audience = self::AUDIENCE_INDIVIDUAL): ?float
    {
        if ($audience === self::AUDIENCE_PROFESSIONAL) {
            $pro = $this->professional_sale_price ?? $this->professional_price;

            if ($pro !== null) {
                return (float) $pro;
            }
        }

        $retail = $this->sale_price ?? $this->base_price;

        return $retail === null ? null : (float) $retail;
    }

    /**
     * Minimum quantity this audience must order in one go.
     */
    public function minOrderQtyFor(string $audience = self::AUDIENCE_INDIVIDUAL): int
    {
        return $audience === self::AUDIENCE_PROFESSIONAL
            ? max(1, (int) $this->min_order_qty_professional)
            : 1;
    }

    /**
     * Whether this product may be shown to the given audience at all.
     */
    public function isVisibleTo(string $audience = self::AUDIENCE_INDIVIDUAL): bool
    {
        return $this->visibility === 'both' || $this->visibility === $audience;
    }

    public function views()
    {
        return $this->hasMany(ProductView::class);
    }

    public function orderItems()
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * Parked by the admin with incomplete details; never shown in the storefront.
     */
    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function isPendingReview(): bool
    {
        return $this->status === 'pending_review';
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }

    public function isRejected(): bool
    {
        return $this->status === 'rejected';
    }

    public function isArchived(): bool
    {
        return $this->status === 'archived';
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * Whether its translation is waiting in, or running from, the queue
     * (`is_translating`).
     */
    protected function isTranslating(): Attribute
    {
        return Attribute::get(fn (): bool => $this->translation_queued_at !== null
            && $this->translation_queued_at->gt(now()->subMinutes(self::TRANSLATING_FOR_MINUTES)));
    }

    /**
     * The product's name in a language (the visitor's by default), falling
     * back to the French one until that language has been translated — so a
     * page never shows a blank where the name goes.
     *
     * Only what a buyer sees reads this. Everything the desk, the carriers and
     * customs read keeps `name`, the French.
     */
    public function nameFor(?string $locale = null): string
    {
        return $this->translated('name', $locale) ?? (string) $this->name;
    }

    /** The description (sanitised HTML) in a language, falling back to the French. */
    public function descriptionFor(?string $locale = null): ?string
    {
        return $this->translated('description', $locale) ?? $this->description;
    }

    /**
     * A variant value ("Rouge") or a desk-named axis in a language, falling
     * back to the French text itself.
     */
    public function optionFor(string $french, ?string $locale = null): string
    {
        $locale ??= app()->getLocale();

        if ($locale === self::SOURCE_LOCALE) {
            return $french;
        }

        $translated = $this->translations[$locale]['options'][$french] ?? null;

        return is_string($translated) && trim($translated) !== '' ? $translated : $french;
    }

    /**
     * A variant label built or stored in French ("Rouge / M") in a language,
     * value by value — what a basket line or an order line shows.
     */
    public function variantLabelFor(?string $label, ?string $locale = null): ?string
    {
        if ($label === null || $label === '') {
            return $label;
        }

        return collect(explode(' / ', $label))
            ->map(fn (string $value) => $this->optionFor($value, $locale))
            ->implode(' / ');
    }

    /** One translated field, or null in French or while it is untranslated. */
    private function translated(string $field, ?string $locale): ?string
    {
        $locale ??= app()->getLocale();

        if ($locale === self::SOURCE_LOCALE) {
            return null;
        }

        $value = $this->translations[$locale][$field] ?? null;

        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
