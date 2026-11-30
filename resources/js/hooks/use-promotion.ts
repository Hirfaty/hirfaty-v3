import { usePage } from '@inertiajs/react';

/** The running storefront campaign — `PromotionService::payload()`. */
export type Promotion = {
    /** Changes per campaign; "closed the popup" is remembered against it. */
    id: string;
    /** The "up to" figure on the banner. */
    percent: number;
    /** ISO 8601, or null for an open-ended campaign. */
    ends_at: string | null;
    /** Whether this visitor's price list has any discounted piece to show. */
    has_offers: boolean;
};

const LOCALE_TAGS: Record<string, string> = {
    fr: 'fr-MA',
    ar: 'ar-MA',
    en: 'en-MA',
};

/**
 * The campaign shared on every response (HandleInertiaRequests), with the two
 * things every placement derives from it: where "Discover the selection"
 * goes, and the end date written out in the visitor's language.
 *
 * `promotion` is null outside the campaign's dates — every placement renders
 * nothing then, so switching the campaign off is purely a config change.
 */
export function usePromotion() {
    const { promotion, locale } = usePage().props as unknown as {
        promotion?: Promotion | null;
        locale?: string;
    };

    if (!promotion) {
        return { promotion: null, href: '', endsOn: null } as const;
    }

    // The discounted pieces when there are some; otherwise the whole
    // catalogue, rather than landing the visitor on an empty grid.
    const href = promotion.has_offers
        ? route('products.index', { promo: 1 })
        : route('products.index');

    const endsOn = promotion.ends_at
        ? new Intl.DateTimeFormat(LOCALE_TAGS[locale ?? 'fr'] ?? 'fr-MA', {
              day: 'numeric',
              month: 'long',
              // The dates are Moroccan time; read them there, not in the
              // visitor's zone, or "31 décembre" turns into "1 janvier"
              // for anyone east of Casablanca.
              timeZone: 'Africa/Casablanca',
          }).format(new Date(promotion.ends_at))
        : null;

    return { promotion, href, endsOn } as const;
}
