<?php

namespace App\Http\Resources;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ProductVariantOption;
use App\Services\PriceModeService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One purchasable variant, shaped for the storefront selector.
 *
 * @mixin ProductVariant
 */
class ProductVariantResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // The price list the visitor is browsing in, as BuyerProductResource
        // reads it. For a verified trade account that is also the billed list;
        // anyone else in pro mode is shown it and offered the way to qualify.
        $audience = app(PriceModeService::class)->audience($request);
        $isProfessional = $audience === Product::AUDIENCE_PROFESSIONAL;

        return [
            'id' => $this->id,
            'sku' => $this->sku,

            'stock' => (int) $this->stock,
            'in_stock' => (int) $this->stock > 0,

            // What this variant costs on the price list being shown.
            'price' => $this->priceFor($audience),
            'original_price' => $this->originalPriceFor($audience),

            // In pro mode, the public figure to compare the trade price with.
            'retail_price' => $this->when(
                $isProfessional,
                fn () => $this->priceFor(Product::AUDIENCE_INDIVIDUAL),
            ),

            // "Rouge / M" in the visitor's language — for the cart line and
            // the selected-variant summary.
            'label' => $this->labelFor(),

            /*
             * This variant's own packed weight and dimensions, in the
             * product's units. Null where it inherits the product's figure
             * (BuyerProductResource `measurements`).
             */
            'measurements' => [
                'weight' => $this->figure($this->weight),
                'length' => $this->figure($this->length),
                'width' => $this->figure($this->width),
                'height' => $this->figure($this->height),
            ],

            /*
             * `name` and `value` stay the French — the page matches them
             * against BuyerProductResource's option groups. `label` is the
             * value in the visitor's language.
             */
            'options' => $this->whenLoaded('options', fn () => $this->options->map(fn ($option) => [
                'type' => $option->type,
                'name' => $option->name,
                'value' => $option->value,
                'label' => $this->product?->optionFor($option->value) ?? $option->value,
            ])->values()),

            /*
             * Variant photography, when the seller uploaded any. Drives the
             * gallery swap on selection; the page falls back to the product's
             * own images when a variant has none, so this may be empty.
             */
            'images' => $this->whenLoaded('media', fn () => $this->media
                ->where('type', 'image')
                ->map(fn ($m) => ['id' => $m->id, 'url' => $m->url])
                ->values()
            ),
        ];
    }

    /**
     * An axis ("Couleur") in the visitor's language: the canonical ones from
     * the interface's own strings, one the desk named through the product's
     * translations.
     */
    public static function axisLabel(?Product $product, ProductVariantOption $option): string
    {
        if ($option->type !== 'other' && ProductVariantOption::axisFor($option->type) !== null) {
            return __("buyer.detail.axis_{$option->type}");
        }

        return $product?->optionFor($option->name) ?? $option->name;
    }

    /** A decimal override as a number, or null when blank or zero. */
    private function figure(mixed $value): ?float
    {
        return $value !== null && (float) $value > 0 ? (float) $value : null;
    }

    /**
     * The struck-through "was" price, or null when there is nothing to strike.
     *
     * Only meaningful when this variant sets no override of its own: an
     * override replaces the product's whole price list, and a variant has no
     * separate sale price, so there is no before/after pair to show. When it
     * does inherit, a discount exists only if the product's sale price is
     * genuinely below its list price.
     */
    private function originalPriceFor(string $audience): ?float
    {
        $override = $audience === Product::AUDIENCE_PROFESSIONAL
            ? $this->professional_price_override
            : $this->price_override;

        if ($override !== null) {
            return null;
        }

        $product = $this->product;

        if (! $product) {
            return null;
        }

        [$list, $sale] = $audience === Product::AUDIENCE_PROFESSIONAL
            ? [$product->professional_price, $product->professional_sale_price]
            : [$product->base_price, $product->sale_price];

        if ($list === null || $sale === null) {
            return null;
        }

        return (float) $sale < (float) $list ? (float) $list : null;
    }
}
