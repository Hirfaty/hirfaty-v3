import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    ArrowRight,
    Building2,
    BadgePercent,
    Check,
    CheckCircle2,
    Clock,
    Eye,
    Hand,
    Heart,
    Home,
    Leaf,
    LogIn,
    MapPin,
    Minus,
    Package,
    Play,
    Plus,
    Ruler,
    ShieldCheck,
    ShoppingBag,
    Store as StoreIcon,
    Truck,
    Weight,
    Zap,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import ImageLightbox, { ZOOM_CURSOR } from '@/components/buyer/ImageLightbox';
import ProductReviews, {
    RatingStars,
    reviewCountLabel,
} from '@/components/buyer/ProductReviews';
import type {
    MyReview,
    PublicReview,
    ReviewSummary,
    ReviewsPagination,
} from '@/components/buyer/ProductReviews';
import TaxIncluded from '@/components/buyer/TaxIncluded';
import VerifiedBadge from '@/components/buyer/VerifiedBadge';
import { ZellijStarIcon } from '@/components/home/CraftIcons';
import ProductDescription from '@/components/product-description';
import SiteFooter from '@/components/SiteFooter';
import SiteHeader from '@/components/SiteHeader';
import { useCartSheet } from '@/contexts/CartSheetContext';
import { useCurrency } from '@/hooks/use-currency';
import { useHoverGallery } from '@/hooks/use-hover-gallery';
import { switchPriceMode, usePriceMode } from '@/hooks/use-price-mode';
import { useTranslation } from '@/hooks/use-translation';
import type { Media } from '@/types';
import type {
    BuyerProductResource,
    ProductVariantResource,
} from '@/types/extended_models';

/** Museum-caption label, matching the listing page. */
const EYEBROW = 'text-[11px] tracking-[0.18em] uppercase';

type DetailProduct = BuyerProductResource & {
    wishlists_count?: number;
    /** Pro mode only — see BuyerProductResource. */
    professional_effective_price?: number | null;
    min_order_qty_professional?: number;
    /** Listed to the trade alone: no retail price to fall back on. */
    professional_only?: boolean;
    store: BuyerProductResource['store'] & { logo?: string | null };
};

type Selection = Record<string, string>;

/** ProductDetailService::proOffer() — a pro/public price pair. */
type PricePair = { price: number; retail: number };
type ProOffer = PricePair & {
    min_qty: number;
    /** Keyed by variant id; only variants with a trade rate. */
    variants: Record<number, PricePair>;
};

/**
 * Does this variant match every option named in `selection`?
 *
 * Keys absent from `selection` are ignored, which is what makes it usable for
 * partial matches while the shopper is still mid-choice.
 */
function matches(variant: ProductVariantResource, selection: Selection) {
    return Object.entries(selection).every(
        ([name, value]) =>
            variant.options.find((o) => o.name === name)?.value === value,
    );
}

/**
 * The variant the current selection identifies, or null while it is still
 * ambiguous (so the Add-to-Cart button stays disabled).
 *
 * Matched against each variant's *own* options rather than against the
 * product's full list of option groups. Those are not always the same thing:
 * nothing stops a seller giving one variant a "Couleur" and another a
 * "Taille", in which case no variant carries every group and requiring all of
 * them would leave the product permanently unbuyable. Comparing sizes as well
 * as values keeps a partial choice (Couleur only, on a Couleur+Taille product)
 * correctly unresolved.
 */
function resolveVariant(
    variants: ProductVariantResource[],
    selection: Selection,
): ProductVariantResource | null {
    const chosen = Object.keys(selection).length;

    return (
        variants.find(
            (v) => v.options.length === chosen && matches(v, selection),
        ) ?? null
    );
}

/**
 * Availability-aware option chip.
 *
 * A value is "reachable" when some in-stock variant carries it *together with*
 * whatever is chosen in the other groups — so picking Rouge greys out the
 * sizes Rouge doesn't come in, rather than letting the shopper build a
 * combination that does not exist and only learn at the Add-to-Cart button.
 */
function OptionValue({
    label,
    selected,
    reachable,
    onSelect,
}: {
    label: string;
    selected: boolean;
    reachable: boolean;
    onSelect: () => void;
}) {
    return (
        <button
            type="button"
            onClick={onSelect}
            aria-pressed={selected}
            className={`rounded-xl border px-4 py-2.5 text-sm transition-all ${
                selected
                    ? 'border-souk-brown bg-souk-brown/5 text-souk-brown'
                    : 'border-souk-brown/20 text-souk-brown-deep hover:border-souk-brown/50'
            } ${reachable ? '' : 'text-souk-brown-deep/35 line-through'}`}
        >
            {label}
        </button>
    );
}

/**
 * The trade price on screen, set against the public one — or null when the
 * storefront is in individual mode, or this piece (or the chosen variant) has
 * no trade rate below its public price.
 *
 * In pro mode a selected variant carries both figures itself (`price` on the
 * trade list, `retail_price` public); before one is picked, the product's own
 * pair stands in.
 */
function tradeFigures(
    product: DetailProduct,
    variant: ProductVariantResource | null,
): { trade: number; public: number } | null {
    if (variant !== null) {
        if (variant.retail_price == null || variant.price == null) {
            return null;
        }

        const trade = Number(variant.price);
        const pub = Number(variant.retail_price);

        return trade < pub ? { trade, public: pub } : null;
    }

    const trade = product.professional_effective_price ?? null;

    if (trade === null || product.base_price === null) {
        return null;
    }

    const base = Number(product.base_price);
    const sale = product.sale_price ? Number(product.sale_price) : null;
    const pub = sale !== null && sale < base ? sale : base;

    return trade < pub ? { trade, public: pub } : null;
}

/**
 * Price block.
 *
 * In pro mode (the header switch, PriceModeService) the trade rate is *the*
 * price, with the public price struck through — it is exactly what
 * CheckoutService bills, so it is stated plainly. Anyone may shop in pro
 * mode; the one condition, the piece's minimum quantity, sits on the stepper
 * below where the buyer runs into it.
 *
 * `variant` wins when one is selected: its override is what gets billed.
 */
function PriceBlock({
    product,
    variant,
    isPro,
    money,
    t,
}: {
    product: DetailProduct;
    variant: ProductVariantResource | null;
    /** The visitor shops on the trade list (PriceModeService). */
    isPro: boolean;
    money: (v: number | string) => string;
    t: (k: string) => string;
}) {
    /*
     * Defensive only: `Product::scopeStorefront()` keeps an unpriced product
     * off this page entirely, so `product.base_price` is never actually null
     * here. A selected variant with no override inherits this same null from
     * the product, which is why the check reads the variant's own resolved
     * price rather than the product's directly.
     */
    const unpriced =
        variant !== null ? variant.price == null : product.base_price === null;

    if (unpriced) {
        return (
            <span className="text-lg text-souk-brown-deep/45 italic">
                {t('buyer.products.price_coming_soon')}
            </span>
        );
    }

    const base = Number(product.base_price);
    const sale = product.sale_price ? Number(product.sale_price) : null;
    const productRetail = sale !== null && sale < base ? sale : base;

    // The variant's resolved price already accounts for the viewer's price
    // list, so it replaces the product figure rather than adjusting it.
    const retail =
        variant?.price != null ? Number(variant.price) : productRetail;
    const strike =
        variant !== null
            ? variant.original_price != null
                ? Number(variant.original_price)
                : null
            : sale !== null && sale < base
              ? base
              : null;

    const figures = tradeFigures(product, variant);

    if (figures !== null) {
        const saving = Math.round((1 - figures.trade / figures.public) * 100);

        return (
            <div className="rounded-2xl border border-olive/25 bg-olive/5 p-5">
                <p className={`text-olive/80 ${EYEBROW}`}>
                    {t('buyer.detail.your_trade_price')}
                </p>
                <div className="mt-2 flex flex-wrap items-baseline gap-x-3 gap-y-1">
                    <span className="font-display text-4xl leading-none text-olive">
                        {money(figures.trade)}
                        <TaxIncluded />
                    </span>
                    <span className="text-sm text-souk-brown-deep/50 line-through">
                        {money(figures.public)}
                    </span>
                    {saving > 0 && (
                        <span className="rounded-full bg-olive px-2 py-0.5 text-[11px] font-medium text-white">
                            −{saving}%
                        </span>
                    )}
                </div>
                <p className="mt-3 flex items-start gap-2 text-xs leading-relaxed text-souk-brown-deep/70">
                    <BadgePercent
                        className="mt-0.5 h-3.5 w-3.5 shrink-0 text-olive"
                        strokeWidth={1.5}
                    />
                    {/*
                     * The bulk minimum is not repeated here. It sits on the
                     * quantity stepper instead — the one place where the
                     * buyer can actually run into it.
                     */}
                    {t('buyer.detail.trade_billed_note')}
                </p>
            </div>
        );
    }

    return (
        <div>
            <div className="flex flex-wrap items-baseline gap-x-3">
                <span
                    className={`font-display text-[2.6rem] leading-none ${strike ? 'text-terracotta' : 'text-souk-title'}`}
                >
                    {money(retail)}
                    <TaxIncluded />
                </span>
                {strike && (
                    <span className="text-base text-souk-brown-deep/45 line-through">
                        {money(strike)}
                    </span>
                )}
            </div>
            {/* Pro mode, but this workshop set no trade rate here. */}
            {isPro && (
                <p className="mt-2 text-xs text-souk-brown-deep/60">
                    {t('pro.price.no_pro_rate')}
                </p>
            )}
        </div>
    );
}

/**
 * What this piece would cost a business, for a visitor on personal prices
 * (`proOffer`, ProductDetailService): the two price lists side by side as a
 * pair of tiers — the one they are on, and the pro one with its minimum —
 * so the difference reads at a glance, with the switch right there.
 *
 * Follows the selected variant when it has a trade rate of its own.
 */
function ProOfferCard({
    offer,
    variant,
    money,
    t,
}: {
    offer: ProOffer;
    variant: ProductVariantResource | null;
    money: (v: number | string) => string;
    t: (k: string) => string;
}) {
    const pair =
        variant !== null ? (offer.variants[variant.id] ?? null) : offer;

    // A variant without a trade rate below its public price: nothing to sell.
    if (pair === null) {
        return null;
    }

    const saving = Math.round((1 - pair.price / pair.retail) * 100);
    const minQty = Math.max(1, offer.min_qty);
    const savedAtMinimum = (pair.retail - pair.price) * minQty;

    return (
        <section
            aria-label={t('pro.offer.eyebrow')}
            className="mt-6 overflow-hidden rounded-2xl border border-souk-brown/15 bg-souk-paper"
        >
            <div className="flex items-center gap-3 border-b border-souk-brown/10 bg-souk-peach/60 px-5 py-3">
                <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-t-full rounded-b-md bg-souk-brown/10 text-souk-brown">
                    <Building2 className="h-4 w-4" strokeWidth={1.6} />
                </span>
                <p className={`text-souk-brown ${EYEBROW}`}>
                    {t('pro.offer.eyebrow')}
                </p>
            </div>

            <div className="grid grid-cols-2">
                {/* The tier they are on now. */}
                <div className="px-4 py-5 sm:px-5">
                    <span className="inline-block rounded-full border border-souk-brown/20 px-2 py-0.5 text-[10px] tracking-[0.12em] text-souk-brown-deep/60 uppercase">
                        {t('pro.offer.current')}
                    </span>
                    <p className="mt-3 text-sm font-medium text-souk-title">
                        {t('pro.offer.personal')}
                    </p>
                    <p className="mt-0.5 text-xs text-souk-brown-deep/60">
                        {t('pro.offer.from_one')}
                    </p>
                    <p className="mt-4 font-display text-xl leading-none text-souk-brown-deep/70 sm:text-2xl">
                        {money(pair.retail)}
                    </p>
                    <p className="mt-1 text-[11px] text-souk-brown-deep/50">
                        {t('pro.offer.per_piece')}
                    </p>
                </div>

                {/* The pro tier, filled: the one on offer. */}
                <div className="relative overflow-hidden bg-souk-brown px-4 py-5 text-souk-cream sm:px-5">
                    <span
                        aria-hidden="true"
                        className="pointer-events-none absolute -end-8 -top-6 h-24 w-36 motif-arches opacity-60 [--pattern-color:rgba(240,228,201,0.16)]"
                    />
                    <span className="relative inline-block rounded-full bg-souk-cream px-2 py-0.5 text-[10px] font-semibold tracking-[0.06em] text-souk-brown">
                        {saving > 0 ? `−${saving}%` : t('pro.offer.pro')}
                    </span>
                    <p className="relative mt-3 text-sm font-medium">
                        {t('pro.offer.pro')}
                    </p>
                    <p className="relative mt-0.5 text-xs text-souk-cream/75">
                        {minQty > 1
                            ? t('pro.offer.from_qty').replace(
                                  ':count',
                                  String(minQty),
                              )
                            : t('pro.offer.from_one')}
                    </p>
                    <p className="relative mt-4 font-display text-xl leading-none text-white sm:text-2xl">
                        {money(pair.price)}
                    </p>
                    <p className="relative mt-1 text-[11px] text-souk-cream/70">
                        {t('pro.offer.per_piece')}
                    </p>
                </div>
            </div>

            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-3 border-t border-souk-brown/10 px-5 py-4">
                <p className="text-[13px] leading-snug text-souk-brown-deep/75">
                    {t('pro.offer.saving')
                        .replace(':amount', money(savedAtMinimum))
                        .replace(':count', String(minQty))}
                </p>
                <button
                    type="button"
                    onClick={() => switchPriceMode('professional')}
                    className="group inline-flex items-center gap-2 rounded-lg bg-souk-brown px-4 py-2.5 text-sm font-medium text-souk-cream transition-colors hover:bg-souk-brown-deep"
                >
                    {t('pro.offer.cta')}
                    <ArrowRight
                        className="h-4 w-4 transition-transform duration-200 group-hover:translate-x-0.5 rtl:rotate-180 rtl:group-hover:-translate-x-0.5"
                        strokeWidth={1.75}
                    />
                </button>
            </div>
        </section>
    );
}

/** The four reassurance columns under the buy buttons. */
function TrustRow({ t }: { t: (k: string) => string }) {
    const items = [
        { icon: Leaf, key: 'materials' },
        { icon: Hand, key: 'handmade' },
        { icon: ShieldCheck, key: 'durable' },
        { icon: Package, key: 'packaging' },
    ];

    return (
        <div className="mt-8 grid grid-cols-2 gap-x-4 gap-y-6 border-y border-souk-brown/12 py-7 sm:grid-cols-4">
            {items.map(({ icon: Icon, key }) => (
                <div key={key} className="px-1 text-center">
                    <Icon
                        className="mx-auto h-6 w-6 text-souk-brown"
                        strokeWidth={1.4}
                    />
                    <p className="mt-2.5 text-[13px] font-medium text-souk-title">
                        {t(`buyer.detail.trust_${key}_title`)}
                    </p>
                    <p className="mt-1 text-[11px] leading-relaxed text-souk-brown-deep/65">
                        {t(`buyer.detail.trust_${key}_body`)}
                    </p>
                </div>
            ))}
        </div>
    );
}

/**
 * Packed weight and dimensions, under the reassurance row. Only the figures
 * the admin filled in are listed, and the whole block is left out when there
 * are none. A selected variant's own figures win axis by axis; units are
 * always the product's (a variant has none of its own).
 */
function Measurements({
    product,
    variant,
    locale,
    t,
}: {
    product: DetailProduct;
    variant: ProductVariantResource | null;
    locale: string;
    t: (k: string) => string;
}) {
    const base = product.measurements;

    if (!base) {
        return null;
    }

    const own = variant?.measurements;
    const weight = own?.weight ?? base.weight;
    const axes = (['length', 'width', 'height'] as const).map((axis) => ({
        axis,
        value: own?.[axis] ?? base[axis],
    }));
    const filled = axes.filter((a) => a.value !== null);

    if (weight === null && filled.length === 0) {
        return null;
    }

    // Latin digits in every locale, matching the prices; up to three
    // decimals so 0.125 kg survives but 2.500 reads as 2.5.
    const number = new Intl.NumberFormat(`${locale}-u-nu-latn`, {
        maximumFractionDigits: 3,
    });
    const unit = base.dimension_unit;

    const rows: { label: string; value: string; icon: typeof Weight }[] = [];

    if (weight !== null) {
        rows.push({
            label: t('buyer.detail.specs_weight'),
            value: `${number.format(weight)} ${base.weight_unit}`,
            icon: Weight,
        });
    }

    if (filled.length === 3) {
        rows.push({
            label: t('buyer.detail.specs_dimensions'),
            value: `${filled.map((a) => number.format(a.value!)).join(' × ')} ${unit}`,
            icon: Ruler,
        });
    } else {
        // A partial set would read as nonsense in "L × l × H" form, so each
        // axis that is known gets its own row.
        filled.forEach((a) =>
            rows.push({
                label: t(`buyer.detail.specs_${a.axis}`),
                value: `${number.format(a.value!)} ${unit}`,
                icon: Ruler,
            }),
        );
    }

    return (
        <div className="mt-7">
            <p className={`text-souk-brown-deep/55 ${EYEBROW}`}>
                {t('buyer.detail.specs_heading')}
            </p>
            <dl className="mt-3 divide-y divide-souk-brown/10 rounded-2xl border border-souk-brown/12 px-5">
                {rows.map((row) => (
                    <div
                        key={row.label}
                        className="flex items-center justify-between gap-4 py-3 text-sm"
                    >
                        <dt className="flex items-center gap-2 text-souk-brown-deep/70">
                            <row.icon
                                className="h-4 w-4 text-souk-brown"
                                strokeWidth={1.5}
                            />
                            {row.label}
                        </dt>
                        <dd
                            dir="ltr"
                            className="font-medium text-souk-title tabular-nums"
                        >
                            {row.value}
                        </dd>
                    </div>
                ))}
            </dl>
        </div>
    );
}

/**
 * One tile in a "more from shop" / "you may also like" row.
 *
 * Split out from `ProductRow`'s `.map()` rather than left inline:
 * `useHoverGallery` is a hook, and hooks may only run at the top level of a
 * component — calling one from inside a loop callback would run it once per
 * item rather than tying it to one, tripping the Rules of Hooks. Same reason
 * `ProductShowcase`'s `ShowcaseCard` and `CollectionCard` are their own
 * components.
 */
function RelatedProductCard({
    product: p,
    money,
    t,
}: {
    product: DetailProduct;
    money: (v: number | string) => string;
    t: (k: string) => string;
}) {
    const gallery = p.gallery_images ?? p.images;
    const { index, previous, hoverProps } = useHoverGallery(gallery.length);

    // Demo-only state: see DetailProduct's base_price note further down.
    // Nothing else in this card means anything without a retail figure to
    // compare against.
    const pUnpriced = p.base_price === null;
    const pSale =
        !pUnpriced &&
        p.sale_price &&
        Number(p.sale_price) < Number(p.base_price);
    const pTrade = pUnpriced ? null : (p.professional_effective_price ?? null);

    return (
        <Link
            {...hoverProps}
            href={route('products.show', p.slug)}
            className="group block"
        >
            <div className="relative aspect-[4/5] overflow-hidden rounded-xl bg-souk-brown/5 ring-1 ring-souk-brown/10">
                {gallery.length > 0 ? (
                    // Same dip-free crossfade stack as `CollectionCard` and
                    // `ProductShowcase` — see either for why the outgoing frame
                    // stays opaque underneath the incoming one rather than
                    // the two simply swapping opacity together.
                    <div className="absolute inset-0 isolate">
                        {gallery.map((image, i) => {
                            const active = i === index;
                            const outgoing = i === previous && i !== index;

                            return (
                                <div
                                    key={image.id}
                                    className={`absolute inset-0 ${
                                        active
                                            ? 'z-20 opacity-100 transition-opacity duration-500 ease-out'
                                            : outgoing
                                              ? 'z-10 opacity-100'
                                              : 'z-0 opacity-0'
                                    }`}
                                >
                                    <img
                                        src={image.url}
                                        alt={i === 0 ? p.name : ''}
                                        loading="lazy"
                                        className="h-full w-full object-cover transition-transform duration-700 group-hover:scale-105"
                                    />
                                </div>
                            );
                        })}
                    </div>
                ) : (
                    <div className="flex h-full items-center justify-center text-souk-brown/25">
                        <ZellijStarIcon className="h-8 w-8" />
                    </div>
                )}
            </div>
            <h3 className="mt-3 font-display text-base leading-snug text-souk-title transition-colors group-hover:text-souk-brown">
                {p.name}
            </h3>
            <p className="mt-1 text-sm">
                {pUnpriced ? (
                    <span className="text-souk-brown-deep/45 italic">
                        {t('buyer.products.price_coming_soon')}
                    </span>
                ) : pTrade !== null ? (
                    <span className="text-olive">
                        {money(pTrade)}
                        <TaxIncluded />
                    </span>
                ) : pSale ? (
                    <>
                        <span className="text-terracotta">
                            {money(Number(p.sale_price))}
                            <TaxIncluded />
                        </span>{' '}
                        <span className="text-xs text-souk-brown-deep/45 line-through">
                            {money(Number(p.base_price))}
                        </span>
                    </>
                ) : (
                    <span className="text-souk-title">
                        {money(Number(p.base_price))}
                        <TaxIncluded />
                    </span>
                )}
            </p>
        </Link>
    );
}

/** A row of product cards, shared by "more from shop" and "you may also like". */
function ProductRow({
    title,
    products,
    money,
    t,
}: {
    title: string;
    products: DetailProduct[];
    money: (v: number | string) => string;
    t: (k: string) => string;
}) {
    if (!products?.length) {
        return null;
    }

    return (
        <section className="container border-t border-souk-brown/10 py-14">
            <h2 className="font-display text-2xl text-souk-title">{title}</h2>
            <div className="mt-8 grid grid-cols-2 gap-x-5 gap-y-9 lg:grid-cols-4">
                {products.map((p) => (
                    <RelatedProductCard
                        key={p.id}
                        product={p}
                        money={money}
                        t={t}
                    />
                ))}
            </div>
        </section>
    );
}

/**
 * Set only by the admin preview (Admin\ProductController::preview): the same
 * page, rendered for a product the storefront may not show yet.
 */
type PreviewInfo = {
    /** Why the public page would 404 right now; empty when it is live. */
    issues: string[];
    back_url: string;
};

/**
 * Sticky strip across the top of the admin preview, so it can never be
 * mistaken for the live page. Admin-only, hence French like the rest of the
 * admin.
 */
function PreviewBanner({ preview }: { preview: PreviewInfo }) {
    const live = preview.issues.length === 0;

    return (
        <div
            className={`sticky top-0 z-50 border-b px-4 py-3 text-sm ${
                live
                    ? 'border-emerald-200 bg-emerald-50 text-emerald-900'
                    : 'border-amber-200 bg-amber-50 text-amber-900'
            }`}
        >
            <div className="container flex flex-wrap items-start justify-between gap-3">
                <div className="flex items-start gap-2.5">
                    <Eye className="mt-0.5 h-4 w-4 shrink-0" />
                    <div>
                        <p className="font-semibold">
                            Aperçu administrateur —{' '}
                            {live
                                ? 'ce produit est visible sur le site.'
                                : 'ce produit n’est pas visible sur le site.'}
                        </p>
                        {!live && (
                            <ul className="mt-1 list-disc ps-5">
                                {preview.issues.map((issue) => (
                                    <li key={issue}>{issue}</li>
                                ))}
                            </ul>
                        )}
                        <p className="mt-1 text-xs opacity-75">
                            Panier et favoris désactivés dans l’aperçu.
                        </p>
                    </div>
                </div>
                <Link
                    href={preview.back_url}
                    className="inline-flex shrink-0 items-center gap-1.5 rounded-full border border-current/25 bg-white/70 px-3 py-1.5 text-xs font-medium hover:bg-white"
                >
                    <ArrowLeft className="h-3.5 w-3.5" />
                    Retour à l’admin
                </Link>
            </div>
        </div>
    );
}

const ProductDetail = ({
    product,
    inWishlist,
    inCart,
    moreFromStore,
    relatedProducts,
    reviewSummary,
    reviews,
    reviewsPagination,
    myReview = null,
    preview = null,
    proOffer = null,
}: {
    product: DetailProduct;
    inWishlist: boolean;
    inCart: boolean;
    moreFromStore: DetailProduct[];
    relatedProducts: DetailProduct[];
    reviewSummary: ReviewSummary;
    reviews: PublicReview[];
    reviewsPagination: ReviewsPagination;
    /** Storefront only — the admin preview leaves it out. */
    myReview?: MyReview;
    preview?: PreviewInfo | null;
    /** Personal prices only: the same piece on the pro list. */
    proOffer?: ProOffer | null;
}) => {
    const { t, locale } = useTranslation();
    /* The drawer SiteHeader mounts — opened once the line is actually in. */
    const { openCart } = useCartSheet();
    const page = usePage();
    /*
     * Where a guest is sent back to after signing in: this very page, in
     * this language — see PostLoginRedirectService.
     */
    const loginHref = route('login', { redirect: page.url });
    const { auth } = page.props as unknown as {
        auth: {
            user: {
                role?: string;
            } | null;
        };
    };

    const variants = product.variants ?? [];
    const groups = product.option_groups ?? [];
    const hasVariants = groups.length > 0 && variants.length > 0;

    // Open on the variant the link names (`?variant=`, as the Google Merchant
    // feed links each one, so the page shows the price that was listed);
    // otherwise on the first variant that can actually be bought, so the
    // page opens on a valid, in-stock combination rather than a dead end.
    const [selection, setSelection] = useState<Selection>(() => {
        if (!hasVariants) {
            return {};
        }

        const linked = Number(
            new URL(page.url, 'http://localhost').searchParams.get('variant'),
        );
        const opening =
            variants.find((v) => v.id === linked) ??
            variants.find((v) => v.in_stock) ??
            variants[0];

        return Object.fromEntries(
            opening.options.map((o) => [o.name, o.value]),
        );
    });

    const selectedVariant = hasVariants
        ? resolveVariant(variants, selection)
        : null;

    /*
     * Particulier or pro — what the storefront is showing, and whether
     * checkout would bill this visitor the pro list (PriceModeService).
     */
    const { isPro } = usePriceMode();

    /** The bulk floor on the trade price, when the workshop set one. */
    const proMinQty = product.min_order_qty_professional ?? 1;

    /**
     * The smallest quantity this viewer is allowed to order.
     *
     * Only ever above 1 in pro mode: the floor belongs to the trade price
     * list (CartService and CheckoutService hold the basket to it). Wholesale
     * rates are offered on the understanding that the trade buys in bulk,
     * which is why the floor travels with the price list rather than with the
     * product.
     */
    const minQty = isPro ? proMinQty : 1;

    const [activeIdx, setActiveIdx] = useState(0);
    // Opens on the minimum rather than 1, so a pro buyer isn't shown a
    // quantity their own price list would refuse.
    const [chosenQty, setQty] = useState(minQty);
    /*
     * Never below the current floor. The first-visit chooser switches the
     * price list without remounting the page, so a stepper opened at 1 on
     * personal prices would otherwise sit under the pro minimum.
     */
    const qty = Math.max(chosenQty, minQty);
    const [wished, setWished] = useState(inWishlist);
    /**
     * Holds the Add-to-Cart button in its confirming state for 3s after a
     * click, so the action reads as having landed even though the guest path
     * is instantaneous and the server path only re-renders the header count.
     */
    const [adding, setAdding] = useState(false);

    useEffect(() => {
        if (!adding) {
            return;
        }

        const timer = setTimeout(() => setAdding(false), 3000);

        // Cleared on unmount too, so navigating away mid-window can't fire
        // setState on a gone component.
        return () => clearTimeout(timer);
    }, [adding]);

    /*
     * Variant photography replaces the product's gallery while that variant is
     * selected — that is the point of uploading it. Falls back to the product's
     * own media when the seller gave this variant none, so a partly-illustrated
     * catalogue never shows an empty frame.
     */
    const productMedia: Media[] = [...product.images, ...product.videos];
    const variantMedia = (selectedVariant?.images ?? []).map((img) => ({
        id: img.id,
        url: img.url,
        type: 'image',
    })) as Media[];
    const media = variantMedia.length > 0 ? variantMedia : productMedia;
    // The index is per-gallery; clamp so switching to a variant with fewer
    // photos can't leave it pointing past the end (which renders nothing).
    const active = media[Math.min(activeIdx, media.length - 1)];

    // Full-screen viewer: photographs only, a video plays in place.
    const photos = media.filter((m) => m.type !== 'video');
    const [lightboxIdx, setLightboxIdx] = useState<number | null>(null);

    // Stock and availability follow the selection: a variant product's own
    // `stock` column is always 0, so reading it here would call everything
    // sold out.
    const stock = hasVariants
        ? (selectedVariant?.stock ?? 0)
        : Number(product.stock);
    const soldOut = hasVariants
        ? selectedVariant !== null && !selectedVariant.in_stock
        : Number(product.stock) === 0;
    const needsChoice = hasVariants && selectedVariant === null;
    /*
     * Demo-only state: see `Product::scopeStorefront()`'s docblock — an
     * unpriced product is temporarily reachable here, but nothing downstream
     * (cart, checkout) will bill it, so the buy actions stay closed. Not
     * meaningful while `needsChoice` is true: a variant's own price can
     * differ from the product's, so this only resolves once one is picked.
     */
    const unpriced = hasVariants
        ? selectedVariant !== null && selectedVariant.price == null
        : product.base_price === null;
    /*
     * In stock, but not by enough to clear the trade minimum. Distinct from
     * sold out: the piece is available, just not in the quantity this buyer is
     * obliged to take, and saying "out of stock" would send them away from
     * something a restock would let them buy.
     */
    const belowMinimum = !needsChoice && !soldOut && stock < minQty;
    /*
     * Nobody can buy this right now, signed in or not. Kept apart from
     * `needsChoice`, which is the shopper's to resolve: a guest who hasn't
     * picked a variant can still go and sign in, but sending a guest to the
     * login page for a sold-out piece leads nowhere.
     */
    const unavailable = soldOut || unpriced || belowMinimum;

    /*
     * Prices arrive from the server in MAD. `money()` renders them in the
     * currency this visitor is reading (their own pick, or their IP's) and
     * appends the currency itself — so nothing here should add a suffix.
     */
    const { money } = useCurrency();

    const onSale =
        product.sale_price &&
        Number(product.sale_price) < Number(product.base_price);

    const isGuestOrConsumer =
        !auth.user || auth.user.role === 'buyer' || !auth.user.role;

    /** Is `value` still reachable given what's chosen in the other groups? */
    const isReachable = (groupName: string, value: string) =>
        variants.some((v) => {
            if (v.options.find((o) => o.name === groupName)?.value !== value) {
                return false;
            }

            if (!v.in_stock) {
                return false;
            }

            const others = Object.fromEntries(
                Object.entries(selection).filter(([n]) => n !== groupName),
            );

            return matches(v, others);
        });

    const chooseValue = (groupName: string, value: string) => {
        setSelection((prev) => {
            const next = { ...prev, [groupName]: value };

            /*
             * Picking a value that doesn't combine with the current choices
             * would strand the shopper on a non-existent combination. Drop
             * back to just this choice and let them rebuild from there,
             * rather than silently keeping an impossible pair.
             */
            if (!variants.some((v) => matches(v, next))) {
                return { [groupName]: value };
            }

            return next;
        });

        // Show that variant's photography from its first frame.
        setActiveIdx(0);
        setQty(minQty);
    };

    /**
     * Add to cart, or send a guest to sign in first.
     *
     * There is no longer a localStorage path here. The basket a guest built
     * was priced entirely client-side, and with two price lists in play that
     * is no longer a safe thing to do: what a line is worth, and whether it
     * may be bought in ones or only by the twenty, is the server's to decide
     * (CartService), so the basket starts once they have signed in.
     */
    const handleAddToCart = () => {
        if (preview) {
            toast.info('Aperçu — l’ajout au panier est désactivé.');

            return;
        }

        if (unavailable || adding) {
            return;
        }

        if (!auth.user) {
            router.visit(loginHref);

            return;
        }

        if (needsChoice) {
            return;
        }

        setAdding(true);

        router.post(
            route('cart.add'),
            {
                product_id: product.id,
                variant_id: selectedVariant?.id ?? null,
                quantity: qty,
            },
            {
                preserveScroll: true,
                /*
                 * The drawer *is* the confirmation — it shows the line that
                 * just landed, priced, against the rest of the basket. A
                 * success toast on top of it would say the same thing twice.
                 * The response carries the refreshed `cart` shared prop, so
                 * the panel is already current by the time it slides in.
                 */
                onSuccess: () => openCart(),
                /*
                 * The server still refuses on a stock race, a variant pulled
                 * mid-visit, or a quantity under the trade minimum. Surface
                 * its message rather than showing a success toast for
                 * something that didn't happen — and drop the confirming
                 * state, which otherwise sat there reading "added" for three
                 * seconds after a rejection.
                 */
                onError: (errors) => {
                    setAdding(false);
                    toast.error(
                        Object.values(errors)[0] ??
                            t('buyer.detail.add_failed'),
                    );
                },
            },
        );
    };

    /** Holds Buy now in its busy state while the server checks the piece. */
    const [buying, setBuying] = useState(false);

    /**
     * Buy now: straight to checkout with this piece alone, the cart left
     * exactly as it is (BuyNowService). A guest signs in first, as for the
     * cart; the server runs the same stock, variant and minimum checks as
     * adding to the cart, and its refusal comes back as a toast.
     */
    const handleBuyNow = () => {
        if (preview) {
            toast.info('Aperçu — l’achat est désactivé.');

            return;
        }

        if (unavailable || buying) {
            return;
        }

        if (!auth.user) {
            router.visit(loginHref);

            return;
        }

        if (needsChoice) {
            return;
        }

        setBuying(true);

        router.post(
            route('checkout.buy_now.start'),
            {
                product_id: product.id,
                variant_id: selectedVariant?.id ?? null,
                quantity: qty,
            },
            {
                onError: (errors) =>
                    toast.error(
                        Object.values(errors)[0] ??
                            t('buyer.detail.buy_now_failed'),
                    ),
                onFinish: () => setBuying(false),
            },
        );
    };

    const toggleWishlist = () => {
        if (preview) {
            toast.info('Aperçu — les favoris sont désactivés.');

            return;
        }

        // The route is auth-only, so a guest would just get bounced; send them
        // to log in instead of firing a request that cannot succeed.
        if (!auth.user) {
            router.visit(loginHref);

            return;
        }

        // Optimistic, rolled back if the request fails.
        setWished((w) => !w);
        router.post(
            route('products.wishlist', product.id),
            {},
            {
                preserveScroll: true,
                onError: () => setWished((w) => !w),
            },
        );
    };

    const maxQty = Math.max(minQty, stock || minQty);

    return (
        <div className="min-h-screen bg-souk-paper">
            <Head title={preview ? `Aperçu — ${product.name}` : product.name} />
            {preview && <PreviewBanner preview={preview} />}
            <SiteHeader />

            {/*
             * No top padding at lg: the gallery is a full viewport tall and
             * pins at top-0, so a padded row would leave a strip of page
             * showing above it once it sticks.
             */}
            <section className="container mt-8 grid grid-cols-12 gap-8 pt-6 pb-12 lg:gap-14 lg:pt-0">
                {/*
                 * Gallery. Sticky and a full viewport tall, so the piece holds
                 * the screen while the buying details scroll past it. The
                 * thumbnails sit in a rail on the photograph's start side, off
                 * the image, so none of the piece is hidden behind them.
                 *
                 * On small screens it drops to a fixed 70svh: `h-screen` there
                 * would push the price and the Add-to-Cart button entirely
                 * below the fold. svh, not vh, so the mobile browser chrome
                 * collapsing doesn't resize it mid-scroll.
                 */}
                <div className="col-span-12 flex h-[70svh] gap-3 lg:sticky lg:top-20 lg:col-span-6 lg:h-[calc(100vh-5rem)] lg:gap-4 lg:self-start">
                    {/*
                     * Thumbnail rail. Scrolls on its own when there are more
                     * frames than fit; the padding keeps the active ring from
                     * being clipped by that overflow.
                     */}
                    {media.length > 1 && (
                        <div className="flex shrink-0 flex-col gap-2.5 overflow-y-auto p-0.5 lg:py-4">
                            {media.map((m, i) => (
                                <button
                                    key={m.id}
                                    onClick={() => setActiveIdx(i)}
                                    aria-label={t(
                                        'buyer.detail.view_media',
                                    ).replace(':n', String(i + 1))}
                                    aria-current={i === activeIdx}
                                    className={`relative h-14 w-14 shrink-0 overflow-hidden rounded-lg bg-souk-brown/5 transition-all md:h-16 md:w-16 lg:h-20 lg:w-20 ${
                                        i === activeIdx
                                            ? 'ring-2 ring-souk-title'
                                            : 'opacity-70 ring-1 ring-souk-brown/15 hover:opacity-100 hover:ring-souk-brown/40'
                                    }`}
                                >
                                    {m.type === 'video' ? (
                                        <>
                                            <video
                                                src={m.url}
                                                className="h-full w-full object-cover"
                                                muted
                                            />
                                            <span className="absolute inset-0 flex items-center justify-center bg-souk-title/40">
                                                <Play className="h-3.5 w-3.5 fill-white text-white" />
                                            </span>
                                        </>
                                    ) : (
                                        <img
                                            src={m.url}
                                            alt=""
                                            loading="lazy"
                                            className="h-full w-full object-cover"
                                        />
                                    )}
                                </button>
                            ))}
                        </div>
                    )}

                    <div className="relative h-full min-w-0 flex-1 overflow-hidden rounded-2xl bg-souk-brown/5 ring-1 ring-souk-brown/10 lg:rounded-none lg:ring-0">
                        {active?.type === 'video' ? (
                            <video
                                key={active.id}
                                src={active.url}
                                controls
                                className="h-full w-full object-cover"
                            />
                        ) : active ? (
                            <button
                                type="button"
                                onClick={() =>
                                    setLightboxIdx(
                                        Math.max(
                                            0,
                                            photos.findIndex(
                                                (m) => m.id === active.id,
                                            ),
                                        ),
                                    )
                                }
                                aria-label={t('buyer.detail.lightbox_open')}
                                style={{ cursor: ZOOM_CURSOR }}
                                className="block h-full w-full"
                            >
                                <img
                                    key={active.id}
                                    src={active.url}
                                    alt={product.name}
                                    // The page's largest paint — fetch it first.
                                    fetchPriority="high"
                                    className="h-full w-full object-cover"
                                />
                            </button>
                        ) : (
                            <div className="flex h-full w-full items-center justify-center text-souk-brown/25">
                                <ZellijStarIcon className="h-10 w-10" />
                            </div>
                        )}

                        {onSale && (
                            <span
                                className={`absolute end-5 top-5 rounded-full bg-terracotta px-3 py-1 text-white ${EYEBROW}`}
                            >
                                {t('buyer.products.badge_sale')}
                            </span>
                        )}
                        {soldOut && (
                            <span
                                className={`absolute end-5 bottom-5 rounded-full bg-souk-title/85 px-3 py-1 text-souk-cream backdrop-blur ${EYEBROW}`}
                            >
                                {t('buyer.detail.sold_out')}
                            </span>
                        )}
                    </div>

                    <ImageLightbox
                        images={photos}
                        index={lightboxIdx}
                        alt={product.name}
                        onIndexChange={setLightboxIdx}
                        onClose={() => setLightboxIdx(null)}
                    />
                </div>

                {/* ── Buying column ──────────────────────────── */}
                <div className="col-span-12 lg:col-span-6">
                    {/* Breadcrumb */}
                    <nav
                        className={`flex flex-wrap items-center gap-x-2 gap-y-1 text-souk-brown-deep/55 ${EYEBROW}`}
                    >
                        <Link
                            href={route('home')}
                            aria-label={t('buyer.detail.home')}
                            className="transition-colors hover:text-souk-title"
                        >
                            <Home className="h-3.5 w-3.5" strokeWidth={1.6} />
                        </Link>
                        <span aria-hidden>/</span>
                        <Link
                            href={route('products.index')}
                            className="transition-colors hover:text-souk-title"
                        >
                            {t('buyer.detail.back_to_market')}
                        </Link>
                        {product.category?.translated_name && (
                            <>
                                <span aria-hidden>/</span>
                                <span>{product.category.translated_name}</span>
                            </>
                        )}
                    </nav>

                    <p className={`mt-7 text-souk-brown ${EYEBROW}`}>
                        {t('buyer.detail.eyebrow_handmade')}
                    </p>
                    <h1 className="mt-3 font-display text-[clamp(1.9rem,3.4vw,2.9rem)] leading-[1.08] tracking-[-0.02em] text-souk-title">
                        {product.name}
                    </h1>

                    {/* Rating at a glance — jumps to the full reviews. */}
                    {reviewSummary.count > 0 && (
                        <a
                            href="#reviews"
                            className="mt-3 inline-flex items-center gap-2 text-sm text-souk-brown-deep/75 transition-colors hover:text-souk-title"
                        >
                            <RatingStars
                                value={reviewSummary.average ?? 0}
                                label={t(
                                    'buyer.detail.reviews_stars_label',
                                ).replace(
                                    ':n',
                                    String(reviewSummary.average ?? 0),
                                )}
                            />
                            <span className="font-medium text-souk-title">
                                {reviewSummary.average?.toFixed(1)}
                            </span>
                            <span className="underline underline-offset-4">
                                {reviewCountLabel(t, reviewSummary.count)}
                            </span>
                        </a>
                    )}

                    {product.description && (
                        <ProductDescription
                            html={product.description}
                            className="mt-4 max-w-xl text-[15px] leading-relaxed text-souk-brown-deep/80"
                        />
                    )}

                    {/* Price, with availability opposite it. */}
                    <div className="mt-7 flex flex-wrap items-center justify-between gap-4">
                        <PriceBlock
                            product={product}
                            variant={selectedVariant}
                            isPro={isPro}
                            money={money}
                            t={t}
                        />

                        {/*
                         * Nothing rendered here while unpriced — PriceBlock
                         * already says so, and a stock note on top of that
                         * would be double-stating a piece that can't be
                         * bought either way yet.
                         */}
                        <p className="flex items-center gap-1.5 text-sm">
                            {needsChoice ? (
                                <span className="text-souk-brown-deep/60">
                                    {t('buyer.detail.select_variant_prompt')}
                                </span>
                            ) : unpriced ? null : soldOut ? (
                                <span className="text-terracotta">
                                    {t('buyer.detail.sold_out')}
                                </span>
                            ) : belowMinimum ? (
                                <span className="text-terracotta">
                                    {t('buyer.detail.below_min_stock')
                                        .replace(':count', String(stock))
                                        .replace(':min', String(minQty))}
                                </span>
                            ) : (
                                <>
                                    <CheckCircle2
                                        className="h-4 w-4 text-olive"
                                        strokeWidth={1.6}
                                    />
                                    <span className="text-olive">
                                        {t('buyer.detail.in_stock')}
                                    </span>
                                </>
                            )}
                        </p>
                    </div>

                    {/* Personal prices: what the business price would be. */}
                    {!isPro && proOffer && (
                        <ProOfferCard
                            offer={proOffer}
                            variant={selectedVariant}
                            money={money}
                            t={t}
                        />
                    )}

                    <div className="mt-8 h-px bg-souk-brown/12" />

                    {/* ── Variant selectors, one row per option ── */}
                    {hasVariants &&
                        groups.map((group) => (
                            <div key={group.name} className="mt-6">
                                <p
                                    className={`text-souk-brown-deep/55 ${EYEBROW}`}
                                >
                                    {group.label}
                                    {selection[group.name] && (
                                        <span className="ms-2 tracking-normal text-souk-title normal-case">
                                            {group.values.find(
                                                (v) =>
                                                    v.value ===
                                                    selection[group.name],
                                            )?.label ?? selection[group.name]}
                                        </span>
                                    )}
                                </p>
                                <div className="mt-3 flex flex-wrap items-center gap-2.5">
                                    {group.values.map((v) => (
                                        <OptionValue
                                            key={v.value}
                                            label={v.label}
                                            selected={
                                                selection[group.name] ===
                                                v.value
                                            }
                                            reachable={isReachable(
                                                group.name,
                                                v.value,
                                            )}
                                            onSelect={() =>
                                                chooseValue(group.name, v.value)
                                            }
                                        />
                                    ))}
                                </div>
                            </div>
                        ))}

                    {/* Quantity — not while the access panel stands in for
                        the buy box: there is nothing to buy a quantity of. */}
                    <div className="mt-7">
                        <p className={`text-souk-brown-deep/55 ${EYEBROW}`}>
                            {t('buyer.detail.quantity')}
                            {minQty > 1 && (
                                <span className="ms-2 tracking-normal text-olive normal-case">
                                    {t('buyer.detail.trade_min_qty').replace(
                                        ':count',
                                        String(minQty),
                                    )}
                                </span>
                            )}
                        </p>
                        <div className="mt-3 inline-flex items-center rounded-xl border border-souk-brown/20">
                            <button
                                onClick={() =>
                                    setQty(Math.max(minQty, qty - 1))
                                }
                                disabled={qty <= minQty}
                                aria-label={t('buyer.detail.decrease')}
                                className="rounded-s-xl px-4 py-3 text-souk-brown-deep transition-colors hover:bg-souk-brown hover:text-souk-cream disabled:opacity-35 disabled:hover:bg-transparent disabled:hover:text-souk-brown-deep"
                            >
                                <Minus className="h-3.5 w-3.5" />
                            </button>
                            <span className="min-w-10 px-1 text-center text-sm text-souk-title tabular-nums">
                                {qty}
                            </span>
                            <button
                                onClick={() =>
                                    setQty(Math.min(maxQty, qty + 1))
                                }
                                disabled={qty >= maxQty || soldOut}
                                aria-label={t('buyer.detail.increase')}
                                className="rounded-e-xl px-4 py-3 text-souk-brown-deep transition-colors hover:bg-souk-brown hover:text-souk-cream disabled:opacity-35 disabled:hover:bg-transparent disabled:hover:text-souk-brown-deep"
                            >
                                <Plus className="h-3.5 w-3.5" />
                            </button>
                        </div>

                        {/*
                         * The pro floor is the one condition on these prices,
                         * so the way round it sits right beside it: fewer
                         * pieces are sold at the personal price, from one.
                         * Not for a trade-only piece, which has no personal
                         * price to fall back on.
                         */}
                        {isPro && minQty > 1 && !product.professional_only && (
                            <p className="mt-3 text-[13px] text-souk-brown-deep/70">
                                {t('pro.price.fewer').replace(
                                    ':count',
                                    String(minQty),
                                )}{' '}
                                <button
                                    type="button"
                                    onClick={() =>
                                        switchPriceMode('individual')
                                    }
                                    className="text-souk-brown underline underline-offset-4 transition-colors hover:text-souk-title"
                                >
                                    {t('pro.price.buy_retail')}
                                </button>
                            </p>
                        )}
                    </div>

                    {/* Actions */}
                    <div className="mt-7 flex flex-col gap-3 sm:flex-row">
                        <button
                            onClick={handleAddToCart}
                            /*
                             * A guest's button is their way in to signing up,
                             * so it stays live while the piece is buyable —
                             * but not for one nobody can buy: a live "sign in
                             * to buy" that did nothing on click was a dead end.
                             */
                            disabled={
                                unavailable ||
                                adding ||
                                (!!auth.user && needsChoice)
                            }
                            aria-live="polite"
                            className={`inline-flex flex-1 items-center justify-center gap-2.5 rounded-xl px-6 py-4 text-sm font-medium transition-colors disabled:cursor-not-allowed ${
                                adding
                                    ? // Not greyed out like the other disabled
                                      // states: this one is a confirmation, so
                                      // it has to stay legible.
                                      'bg-olive text-white disabled:opacity-100'
                                    : 'bg-souk-brown text-souk-cream hover:bg-souk-brown-deep disabled:opacity-45'
                            }`}
                        >
                            {adding ? (
                                <>
                                    {t('buyer.detail.adding')}
                                    <Check
                                        className="h-4 w-4"
                                        strokeWidth={2.2}
                                    />
                                </>
                            ) : !auth.user && !unavailable ? (
                                <>
                                    {t('buyer.detail.login_to_buy')}
                                    <LogIn
                                        className="h-4 w-4"
                                        strokeWidth={1.6}
                                    />
                                </>
                            ) : unpriced ? (
                                <>
                                    {t('buyer.detail.price_coming_soon')}
                                    <Clock
                                        className="h-4 w-4"
                                        strokeWidth={1.6}
                                    />
                                </>
                            ) : (
                                <>
                                    {soldOut
                                        ? t('buyer.detail.sold_out')
                                        : belowMinimum
                                          ? t('buyer.detail.below_min_qty')
                                          : t('buyer.detail.add_to_cart')}
                                    <ShoppingBag
                                        className="h-4 w-4"
                                        strokeWidth={1.6}
                                    />
                                </>
                            )}
                        </button>
                        <button
                            onClick={toggleWishlist}
                            aria-pressed={wished}
                            className="inline-flex flex-1 items-center justify-center gap-2.5 rounded-xl border border-souk-brown/25 px-6 py-4 text-sm font-medium text-souk-brown-deep transition-colors hover:border-souk-brown hover:text-souk-brown"
                        >
                            <Heart
                                className={`h-4 w-4 ${wished ? 'fill-terracotta text-terracotta' : ''}`}
                                strokeWidth={1.6}
                            />
                            {wished
                                ? t('buyer.detail.wishlist_remove')
                                : t('buyer.detail.wishlist_add')}
                        </button>
                    </div>

                    {/*
                     * Straight to checkout with this piece alone — the cart is
                     * left as it is. Hidden when nobody can buy it: the button
                     * above already says why.
                     */}
                    {!unavailable && (
                        <button
                            onClick={handleBuyNow}
                            disabled={buying || (!!auth.user && needsChoice)}
                            data-test="buy-now"
                            className="mt-3 inline-flex w-full items-center justify-center gap-2.5 rounded-xl bg-souk-title px-6 py-4 text-sm font-medium text-white transition-colors hover:bg-souk-brown-deep disabled:cursor-not-allowed disabled:opacity-45"
                        >
                            {t('buyer.detail.buy_now')}
                            <Zap className="h-4 w-4" strokeWidth={1.6} />
                        </button>
                    )}

                    {!auth.user && (
                        <p className="mt-3 text-[13px] leading-relaxed text-souk-brown-deep/70">
                            {t('buyer.detail.login_to_buy_hint')}{' '}
                            <Link
                                href={loginHref}
                                className="text-souk-brown underline underline-offset-4"
                            >
                                {t('buyer.detail.login_to_buy_register')}
                            </Link>
                        </p>
                    )}

                    {inCart && (
                        <Link
                            href={route('cart.show')}
                            className="mt-3 inline-block text-sm text-souk-brown underline underline-offset-4"
                        >
                            {t('buyer.detail.go_to_cart')}
                        </Link>
                    )}

                    <TrustRow t={t} />

                    <Measurements
                        product={product}
                        variant={selectedVariant}
                        locale={String(locale)}
                        t={t}
                    />

                    {/* Handmade-variation note, as in the reference. */}
                    <div className="mt-7 flex items-start gap-3 rounded-2xl bg-souk-peach px-5 py-4">
                        <Leaf
                            className="mt-0.5 h-4 w-4 shrink-0 text-souk-brown"
                            strokeWidth={1.5}
                        />
                        <p className="text-[13px] leading-relaxed text-souk-brown-deep/85">
                            {t('buyer.detail.handmade_note')}
                        </p>
                    </div>

                    {/* ── Artisan card ── */}
                    <div className="mt-7 rounded-2xl border border-souk-brown/12 p-5">
                        <p className={`text-souk-brown-deep/55 ${EYEBROW}`}>
                            {t('buyer.detail.sold_by')}
                        </p>
                        <div className="mt-3 flex items-center gap-4">
                            <div className="h-14 w-14 shrink-0 overflow-hidden rounded-full bg-souk-brown/10 ring-1 ring-souk-brown/15">
                                {product.store.logo ? (
                                    <img
                                        src={product.store.logo}
                                        alt={product.store.store_name}
                                        loading="lazy"
                                        className="h-full w-full object-cover"
                                    />
                                ) : (
                                    <div className="flex h-full w-full items-center justify-center text-souk-brown">
                                        <StoreIcon
                                            className="h-5 w-5"
                                            strokeWidth={1.5}
                                        />
                                    </div>
                                )}
                            </div>
                            <div className="min-w-0 flex-1">
                                <p className="flex flex-wrap items-center gap-x-2 gap-y-1 font-display text-xl text-souk-title">
                                    {product.store.store_name}
                                    {product.store.is_verified && (
                                        <VerifiedBadge />
                                    )}
                                </p>
                                {product.store.city_name && (
                                    <p className="mt-0.5 flex items-center gap-1.5 text-xs text-souk-brown-deep/65">
                                        <MapPin
                                            className="h-3 w-3"
                                            strokeWidth={1.6}
                                        />
                                        {product.store.city_name}
                                    </p>
                                )}
                            </div>
                            {/*
                             * Points at the shop's public page, not
                             * /seller/{slug} — that one is the artisan's own
                             * back office behind `role:seller` and 403s for
                             * the shoppers this page is built for, which is
                             * why the button was pulled until now.
                             */}
                            {product.store.slug && (
                                <Link
                                    href={route(
                                        'stores.show',
                                        product.store.slug,
                                    )}
                                    className="shrink-0 rounded-xl border border-souk-brown/25 px-4 py-2 text-xs font-medium text-souk-brown-deep transition-colors hover:border-souk-brown hover:text-souk-brown"
                                >
                                    {t('buyer.detail.visit_store')}
                                </Link>
                            )}
                        </div>
                        {product.store.description && (
                            <p className="mt-4 text-[13px] leading-relaxed whitespace-pre-line text-souk-brown-deep/70">
                                {product.store.description}
                            </p>
                        )}
                    </div>

                    <div className="mt-6 space-y-2.5 text-[13px] text-souk-brown-deep/70">
                        <p className="flex items-center gap-2.5">
                            <Truck
                                className="h-4 w-4 shrink-0 text-souk-brown"
                                strokeWidth={1.5}
                            />
                            {t('buyer.detail.delivery')}
                        </p>
                        <p className="flex items-center gap-2.5">
                            <ShieldCheck
                                className="h-4 w-4 shrink-0 text-souk-brown"
                                strokeWidth={1.5}
                            />
                            {t('buyer.detail.authentic')}
                        </p>
                    </div>

                    {/* Pro prices, offered to whoever is on personal ones —
                        there is nothing to apply for, just the switch. */}
                    {isGuestOrConsumer && !isPro && !proOffer && (
                        <div className="mt-7 rounded-2xl border border-olive/25 bg-olive/5 p-5">
                            <p className="font-display text-xl text-souk-title">
                                {t('buyer.detail.trade_cta_title')}
                            </p>
                            <p className="mt-1.5 text-[13px] leading-relaxed text-souk-brown-deep/75">
                                {t('buyer.detail.trade_cta_body')}
                            </p>
                            <div className="mt-4 flex flex-wrap gap-2">
                                {/* Shows the trade figures right here, on
                                    this piece. */}
                                <button
                                    type="button"
                                    onClick={() =>
                                        switchPriceMode('professional')
                                    }
                                    className="inline-block rounded-lg bg-olive px-4 py-2.5 text-xs font-medium text-white transition-opacity hover:opacity-90"
                                >
                                    {t('pro.price.see_pro')}
                                </button>
                                {/* How pro prices work, for the curious. */}
                                <Link
                                    href={route('professional.show')}
                                    className="inline-block rounded-lg border border-olive/40 px-4 py-2.5 text-xs font-medium text-olive transition-colors hover:bg-olive/10"
                                >
                                    {t('buyer.detail.trade_cta_button')}
                                </Link>
                            </div>
                        </div>
                    )}
                </div>
            </section>

            <ProductReviews
                summary={reviewSummary}
                reviews={reviews}
                pagination={reviewsPagination}
                productId={product.id}
                productName={product.name}
                myReview={myReview}
            />

            <ProductRow
                title={t('buyer.detail.more_from_store')}
                products={moreFromStore}
                money={money}
                t={t}
            />
            <ProductRow
                title={t('buyer.detail.related')}
                products={relatedProducts}
                money={money}
                t={t}
            />

            <SiteFooter />
        </div>
    );
};

export default ProductDetail;
