import type {
    Category,
    DimensionUnit,
    Media,
    Product,
    Store,
    WeightUnit,
} from './models';

/** Axis kinds, tuned for craft goods. Mirrors ProductVariantOption::TYPES. */
export type VariantOptionType =
    | 'color'
    | 'dimension'
    | 'material'
    | 'finish'
    | 'pattern'
    | 'other';

export type VariantOption = {
    type: VariantOptionType;
    /** The axis, e.g. "Couleur". */
    name: string;
    /** The chosen point on it, e.g. "Rouge". */
    value: string;
    /** `value` in the visitor's language, e.g. "Red" — what the page shows. */
    label: string;
};

/**
 * One selector row, collapsed server-side from all of a product's variants.
 * `name` and `value` are the French, the keys a choice is matched on;
 * `label` is what is shown, in the visitor's language.
 */
export type VariantOptionGroup = {
    name: string;
    label: string;
    type: VariantOptionType;
    values: { value: string; label: string }[];
};

export type ProductVariantResource = {
    id: number;
    sku: string | null;
    stock: number;
    in_stock: boolean;
    /** Effective price on the price list being shown (particulier or pro). */
    price: number | null;
    /** Struck-through "was" price, or null when nothing to strike. */
    original_price: number | null;
    /**
     * Pro mode only (PriceModeService): this variant's public price, to set
     * the trade figure in `price` against. Absent in individual mode.
     */
    retail_price?: number | null;
    /** "Rouge / M", in the visitor's language. */
    label: string;
    options: VariantOption[];
    /** Variant photography; empty when the seller uploaded none. */
    images: { id: number; url: string }[];
    /**
     * This variant's own packed figures, in the product's units; null where
     * it inherits the product's (`BuyerProductResource.measurements`).
     */
    measurements: {
        weight: number | null;
        length: number | null;
        width: number | null;
        height: number | null;
    };
};

/** Packed weight and dimensions as the admin entered them; null = not filled in. */
export type ProductMeasurements = {
    weight: number | null;
    weight_unit: WeightUnit;
    length: number | null;
    width: number | null;
    height: number | null;
    dimension_unit: DimensionUnit;
};

export type BuyerProductResource = Omit<
    Product,
    | 'created_at'
    | 'updated_at'
    | 'status'
    | 'rejection_reason'
    | 'reviewed_by'
    | 'reviewed_at'
    // Omitted, not merged: the Eloquent-shaped `ProductVariant` and the
    // storefront's `ProductVariantResource` are different shapes (the resource
    // resolves prices for the viewer and flattens media). Intersecting them
    // would produce a variant type satisfiable by neither.
    | 'variants'
> & {
    /** The description as plain text, one line per paragraph — for cards. */
    description_text: string | null;
    images: Media[];
    /**
     * Own images plus every variant's, deduplicated — present only when the
     * backend eager-loaded `variants.media` for this response. Falls back to
     * `images` where absent.
     */
    gallery_images?: Media[];
    videos: Media[];
    category: Category;
    /**
     * Whether anything is actually buyable. Prefer this over `stock > 0`: a
     * variant product's own `stock` column is always 0 because stock lives on
     * its variants.
     */
    in_stock: boolean;
    /** Detail page only — the listing does not load variants. */
    variants?: ProductVariantResource[];
    option_groups?: VariantOptionGroup[];
    /** Detail page only, like `variants`. */
    measurements?: ProductMeasurements;
    store: Pick<Store, 'id' | 'store_name' | 'slug' | 'description'> & {
        city_name: string;
        /** Public "Vérifié par Hirfaty" mark — see BuyerProductResource. */
        is_verified: boolean;
        /** Shop avatar; null when none was uploaded. */
        logo: string | null;
    };
};

// export interface BuyerCheckout {
//     cart: Cart;
// }
