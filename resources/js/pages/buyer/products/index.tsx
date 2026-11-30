import { router } from '@inertiajs/react';
import { Head } from '@inertiajs/react';
import {
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    Loader2,
    PackageSearch,
    Percent,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { CollectionCard } from '@/components/buyer/CollectionCard';
import type { ListingProduct } from '@/components/buyer/ProductCard';
import ProPriceNotice from '@/components/buyer/ProPriceNotice';
import PromoStrip from '@/components/promo/PromoStrip';
import SiteFooter from '@/components/SiteFooter';
import SiteHeader from '@/components/SiteHeader';
import { useCurrency } from '@/hooks/use-currency';
import { useTranslation } from '@/hooks/use-translation';

type Filters = {
    search: string;
    category_id: string;
    /** Only the pieces whose sale price undercuts their list price. */
    promo: boolean;
};

/**
 * A leaf in the filter rail — a subcategory. Trimmed server-side to just the
 * fields the rail renders, rather than the whole Category model: `name` is a
 * per-locale object that must never reach the page raw, so only the resolved
 * `translated_name` is sent.
 */
type SubCategory = {
    id: number;
    slug: string;
    translated_name: string;
};

/** A parent craft in the filter rail, with the subcategories nested below it. */
type FilterCategory = {
    id: number;
    slug: string;
    translated_name: string;
    children: SubCategory[];
};

type Props = {
    products: ListingProduct[];
    pagination: {
        current_page: number;
        last_page: number;
        total: number;
        has_more: boolean;
    };
    categories: FilterCategory[];
    filters: Filters;
    /** Whether any piece is on sale for this price list (the rail's filter). */
    hasOffers: boolean;
    audience: 'individual' | 'professional';
    /** Product ids the signed-in buyer has already wishlisted. */
    wishlisted: number[];
    /** False for guests and non-buyers, whom the wishlist route rejects. */
    canWishlist: boolean;
};

/** Maps the app locale onto a BCP-47 tag for Intl number formatting. */

export default function ProductsIndex({
    products,
    pagination,
    categories,
    filters,
    hasOffers,
    audience,
    wishlisted,
    canWishlist,
}: Props) {
    const { t, isRTL } = useTranslation();
    const [busy, setBusy] = useState(false);
    const [loadingMore, setLoadingMore] = useState(false);

    /**
     * Which parent crafts have their subcategory rows unfolded in the filter
     * rail. Seeded from the server's current filter so the active branch is
     * already open on first paint; afterwards the rail owns the state, because
     * applyFilters() preserves component state across visits.
     */
    const [expanded, setExpanded] = useState<Record<number, boolean>>(() => {
        if (!filters.category_id) {
            return {};
        }

        const activeId = Number(filters.category_id);
        const parent = categories.find(
            (category) =>
                category.id === activeId ||
                category.children.some((child) => child.id === activeId),
        );

        return parent ? { [parent.id]: true } : {};
    });

    const toggleExpanded = (id: number) =>
        setExpanded((prev) => ({ ...prev, [id]: !prev[id] }));

    const heroTitleRef = useRef<HTMLHeadingElement | null>(null);
    const heroRaf = useRef<number | null>(null);

    /**
     * A touch of parallax on the hero title: as the page scrolls the words
     * drift up faster than the section, leading the scroll out of frame.
     *
     * Written straight onto the node from a rAF-coalesced scroll listener
     * rather than a React state value — a per-frame setState would re-render
     * the whole listing (grid and all) just to move one transform.
     */
    useEffect(() => {
        const onScroll = () => {
            if (heroRaf.current !== null) {
                return;
            }

            heroRaf.current = requestAnimationFrame(() => {
                heroRaf.current = null;

                const node = heroTitleRef.current;

                if (!node) {
                    return;
                }

                const shift = Math.min(window.scrollY, 400) * 0.3;
                node.style.transform = `translate3d(0, ${-shift}px, 0)`;
            });
        };

        onScroll();
        window.addEventListener('scroll', onScroll, { passive: true });

        return () => {
            window.removeEventListener('scroll', onScroll);

            if (heroRaf.current !== null) {
                cancelAnimationFrame(heroRaf.current);
            }
        };
    }, []);

    const wished = new Set(wishlisted);

    /*
     * Prices arrive from the server in MAD. `money()` renders them in the
     * currency this visitor is reading (their own pick, or their IP's) and
     * appends the currency itself — so nothing here should add a suffix.
     */
    const { money } = useCurrency();

    /**
     * Any filter change restarts the listing at page 1, so `products` must be
     * reset — without it the merge strategy used by "load more" would append
     * the new results onto the old ones.
     *
     * Deliberately NOT `reset: ['products']`. That option made Inertia apply
     * only the named merge prop and leave every other prop at its previous
     * value, so `filters` and `pagination` went stale on each visit: the grid
     * refreshed, but the active tab never lit up and the result count read
     * against the unfiltered total ("3 of 6" when the filtered total was 3).
     * This is a full visit rather than a partial reload, and a full visit
     * replaces merge props anyway — the append behaviour `reset` was guarding
     * against only applies to the `only:`-scoped reload in loadMore below.
     */
    const applyFilters = (overrides: Partial<Filters> = {}) => {
        // The search itself comes from the header's search panel, which
        // lands here as ?search=; a category pick keeps it.
        const next = {
            search: filters.search,
            category_id: filters.category_id,
            promo: filters.promo,
            ...overrides,
        };

        router.get(
            route('products.index'),
            {
                search: next.search || undefined,
                category_id: next.category_id || undefined,
                promo: next.promo ? 1 : undefined,
            },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
            },
        );
    };

    const loadMore = () => {
        // reload() already forces preserveScroll/preserveState, which is why
        // its options type omits them.
        router.reload({
            data: { page: pagination.current_page + 1 },
            only: ['products', 'pagination'],
            onStart: () => setLoadingMore(true),
            onFinish: () => setLoadingMore(false),
        });
    };

    // A category listing is its own page for search engines, so it carries
    // its own title (same shape as SeoService::forCatalogue).
    const activeCategoryName = filters.category_id
        ? categories
              .flatMap((category) => [category, ...category.children])
              .find((category) => category.id === Number(filters.category_id))
              ?.translated_name
        : undefined;

    const hasActiveFilters =
        Boolean(filters.search) ||
        Boolean(filters.category_id) ||
        filters.promo;

    const togglePromo = () => applyFilters({ promo: !filters.promo });

    return (
        <>
            <Head
                title={
                    activeCategoryName
                        ? `${activeCategoryName} — ${t('titles.catalogue')}`
                        : t('titles.catalogue')
                }
            />
            <div className="min-h-screen bg-souk-paper">
                <SiteHeader />

                {/* ── The full collection ──────────────────────────────── */}
                <section className="mx-auto max-w-[1440px] px-5 py-8 sm:px-8 sm:py-8 lg:px-12">
                    <div className="mb-10 border-b border-souk-brown/15 pb-9">
                        <h2 className="font-display text-4xl text-souk-title sm:text-5xl">
                            {t('buyer.products.collection_title')}
                        </h2>
                    </div>

                    <div className="lg:grid lg:grid-cols-[280px_minmax(0,1fr)] lg:items-start lg:gap-12">
                        <aside className="mb-10 border-b border-souk-brown/15 pb-10 lg:sticky lg:top-28 lg:mb-0 lg:max-h-[calc(100svh-8rem)] lg:overflow-y-auto lg:border-e lg:border-b-0 lg:pe-10 lg:pb-0">
                            {/* Pieces on sale — combined with a category
                                or a search, like the other filters. */}
                            {(hasOffers || filters.promo) && (
                                <button
                                    type="button"
                                    onClick={togglePromo}
                                    aria-pressed={filters.promo}
                                    className={`mb-6 flex w-full cursor-pointer items-center gap-3 rounded-md border px-3 py-2.5 text-start text-sm transition-colors ${
                                        filters.promo
                                            ? 'border-souk-brown bg-souk-brown font-semibold text-souk-cream'
                                            : 'border-souk-brown/20 bg-souk-peach/60 text-souk-brown-deep hover:border-souk-brown/50 hover:bg-souk-peach'
                                    }`}
                                >
                                    <span
                                        className={`grid size-7 shrink-0 place-items-center rounded-t-full rounded-b-md ${
                                            filters.promo
                                                ? 'bg-souk-cream/15'
                                                : 'bg-souk-brown/10 text-souk-brown'
                                        }`}
                                    >
                                        <Percent
                                            className="h-3.5 w-3.5"
                                            strokeWidth={2}
                                        />
                                    </span>
                                    {t('common.promo.filter')}
                                </button>
                            )}

                            <h3 className="mb-4 text-[10px] font-semibold tracking-[0.16em] text-souk-brown-deep/50 uppercase">
                                {t('buyer.products.categories')}
                            </h3>

                            <ul className="space-y-1">
                                <li>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            applyFilters({ category_id: '' })
                                        }
                                        aria-pressed={!filters.category_id}
                                        className={`w-full cursor-pointer rounded-sm px-3 py-2 text-start text-sm transition-colors ${
                                            filters.category_id
                                                ? 'text-souk-brown-deep/70 hover:text-souk-brown'
                                                : 'font-semibold text-souk-brown'
                                        }`}
                                    >
                                        {t('buyer.products.category_all')}
                                    </button>
                                </li>

                                {categories.map((category) => {
                                    const categoryId = String(category.id);
                                    const hasChildren =
                                        category.children.length > 0;
                                    const isOpen = Boolean(
                                        expanded[category.id],
                                    );
                                    const isActive =
                                        filters.category_id === categoryId;
                                    const containsActive =
                                        isActive ||
                                        category.children.some(
                                            (child) =>
                                                filters.category_id ===
                                                String(child.id),
                                        );

                                    return (
                                        <li key={category.id}>
                                            <div className="flex items-center gap-1">
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        applyFilters({
                                                            category_id:
                                                                categoryId,
                                                        });
                                                        setExpanded((prev) => ({
                                                            ...prev,
                                                            [category.id]: true,
                                                        }));
                                                    }}
                                                    aria-pressed={isActive}
                                                    className={`min-w-0 flex-1 cursor-pointer truncate rounded-sm px-3 py-2 text-start text-sm transition-colors ${
                                                        containsActive
                                                            ? 'font-semibold text-souk-brown'
                                                            : 'text-souk-brown-deep/70 hover:text-souk-brown'
                                                    }`}
                                                >
                                                    {category.translated_name}
                                                </button>

                                                {hasChildren && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            toggleExpanded(
                                                                category.id,
                                                            )
                                                        }
                                                        aria-expanded={isOpen}
                                                        aria-label={
                                                            isOpen
                                                                ? t(
                                                                      'common.collapse',
                                                                  )
                                                                : t(
                                                                      'common.expand',
                                                                  )
                                                        }
                                                        className="grid size-8 shrink-0 cursor-pointer place-items-center rounded-t-full rounded-b-md text-souk-brown-deep/45 transition-colors hover:text-souk-brown"
                                                    >
                                                        {isOpen ? (
                                                            <ChevronDown className="h-4 w-4" />
                                                        ) : isRTL ? (
                                                            <ChevronLeft className="h-4 w-4" />
                                                        ) : (
                                                            <ChevronRight className="h-4 w-4" />
                                                        )}
                                                    </button>
                                                )}
                                            </div>

                                            {hasChildren && isOpen && (
                                                <ul className="ms-3 mt-1 space-y-1 border-s border-souk-brown/10 ps-3">
                                                    {category.children.map(
                                                        (child) => {
                                                            const childActive =
                                                                filters.category_id ===
                                                                String(
                                                                    child.id,
                                                                );

                                                            return (
                                                                <li
                                                                    key={
                                                                        child.id
                                                                    }
                                                                >
                                                                    <button
                                                                        type="button"
                                                                        onClick={() =>
                                                                            applyFilters(
                                                                                {
                                                                                    category_id:
                                                                                        String(
                                                                                            child.id,
                                                                                        ),
                                                                                },
                                                                            )
                                                                        }
                                                                        aria-pressed={
                                                                            childActive
                                                                        }
                                                                        className={`w-full cursor-pointer truncate rounded-sm px-3 py-1.5 text-start text-sm transition-colors ${
                                                                            childActive
                                                                                ? 'font-semibold text-souk-brown'
                                                                                : 'text-souk-brown-deep/70 hover:text-souk-brown'
                                                                        }`}
                                                                    >
                                                                        {
                                                                            child.translated_name
                                                                        }
                                                                    </button>
                                                                </li>
                                                            );
                                                        },
                                                    )}
                                                </ul>
                                            )}
                                        </li>
                                    );
                                })}
                            </ul>
                        </aside>

                        <div className="min-w-0">
                            {/* Pro prices on screen, but not this visitor's
                                to buy at yet: how to get there. */}
                            <ProPriceNotice className="mb-7" />

                            {/* The running campaign, with the switch to
                                its discounted pieces. */}
                            <PromoStrip
                                active={filters.promo}
                                onToggle={togglePromo}
                                className="mb-7"
                            />

                            <div className="mb-7 flex items-center justify-between gap-4 text-xs text-souk-brown-deep/70">
                                <span>
                                    {pagination.total}{' '}
                                    {t('buyer.products.count_pieces')}
                                </span>
                                <span className="hidden sm:inline">
                                    {t('buyer.products.made_in_morocco')}
                                </span>
                            </div>

                            {products.length === 0 ? (
                                <div className="flex flex-col items-center gap-4 border border-dashed border-souk-brown/20 py-24 text-center">
                                    <PackageSearch
                                        className="h-9 w-9 text-souk-brown/25"
                                        strokeWidth={1.5}
                                    />
                                    <p className="text-souk-brown-deep/70">
                                        {filters.search
                                            ? t(
                                                  'buyer.products.empty_with_search',
                                              )
                                            : filters.promo
                                              ? t('common.promo.empty')
                                              : t('buyer.products.empty')}
                                    </p>
                                    {hasActiveFilters && (
                                        <button
                                            onClick={() =>
                                                applyFilters({
                                                    search: '',
                                                    category_id: '',
                                                    promo: false,
                                                })
                                            }
                                            className="border border-souk-brown px-6 py-2.5 text-sm text-souk-brown-deep transition-colors hover:bg-souk-brown hover:text-souk-cream"
                                        >
                                            {t('buyer.products.reset_all')}
                                        </button>
                                    )}
                                </div>
                            ) : (
                                <div
                                    className={`grid grid-cols-2 gap-x-3 gap-y-10 transition-opacity duration-300 sm:gap-x-6 sm:gap-y-14 md:grid-cols-3 lg:gap-x-7 xl:grid-cols-4 ${busy ? 'opacity-50' : ''}`}
                                >
                                    {products.map((p) => (
                                        <CollectionCard
                                            key={p.id}
                                            product={p}
                                            audience={audience}
                                            money={money}
                                            t={t}
                                            wishlisted={wished.has(p.id)}
                                            canWishlist={canWishlist}
                                        />
                                    ))}
                                </div>
                            )}

                            {pagination.has_more && (
                                <div className="mt-16 flex justify-center">
                                    <button
                                        onClick={loadMore}
                                        disabled={loadingMore}
                                        className="inline-flex items-center gap-2 rounded-md border border-souk-brown px-8 py-3.5 text-sm text-souk-brown-deep transition-colors hover:bg-souk-brown hover:text-souk-cream disabled:opacity-50"
                                    >
                                        {loadingMore && (
                                            <Loader2 className="h-4 w-4 animate-spin" />
                                        )}
                                        {loadingMore
                                            ? t('buyer.products.loading')
                                            : t('buyer.products.load_more')}
                                    </button>
                                </div>
                            )}
                        </div>
                    </div>
                </section>

                {/* ── Closing band ─────────────────────────────────────
                One dark full-bleed rule between the last row of tiles and the
                footer, so the grid ends rather than simply stopping. */}
                <section className="border-t border-souk-brown bg-souk-brown px-5 py-16 text-souk-cream sm:px-8 lg:px-12">
                    <div className="mx-auto max-w-[1440px] text-center md:text-end">
                        <p className="font-display text-3xl text-souk-cream sm:text-4xl">
                            {t('buyer.products.closing_title')}
                        </p>
                        <p className="mt-3 text-sm text-souk-cream/75">
                            {t('buyer.products.closing_subtitle')}
                        </p>
                    </div>
                </section>

                <SiteFooter />
            </div>
        </>
    );
}
