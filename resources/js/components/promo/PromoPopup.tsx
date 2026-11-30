import { usePage } from '@inertiajs/react';
import * as DialogPrimitive from '@radix-ui/react-dialog';
import { X } from 'lucide-react';
import { useEffect, useState } from 'react';
import PromoMessage from '@/components/promo/PromoMessage';
import { DialogOverlay, DialogPortal } from '@/components/ui/dialog';
import { usePriceMode } from '@/hooks/use-price-mode';
import { usePromotion } from '@/hooks/use-promotion';
import { useTranslation } from '@/hooks/use-translation';
import room from '@/images/promo/year-end-room.jpg';
import type { User } from '@/types';

/** Where "closed it" is remembered, as `{ id, at }`. */
const STORAGE_KEY = 'hirfaty_promo_dismissed';

/**
 * How long a closed popup stays closed. Long enough not to nag on every
 * visit; short enough that a month-long campaign is seen again. A new
 * campaign id is shown straight away whatever this says.
 */
const REMIND_AFTER_MS = 3 * 24 * 60 * 60 * 1000;

/** Let the visitor take the page in before interrupting them. */
const OPEN_DELAY_MS = 2500;

/** How often to look again while another dialog is in the way. */
const RETRY_MS = 2000;

/**
 * Pages where an advert would get in the way of what the visitor came to do:
 * signing in, paying, reading an error.
 */
const QUIET_PAGES = [
    'auth/',
    'buyer/cart',
    'buyer/checkout',
    'buyer/onboarding',
    'join/',
    'error',
];

const recentlyDismissed = (id: string) => {
    try {
        const saved = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? 'null');

        return (
            saved?.id === id &&
            typeof saved.at === 'number' &&
            Date.now() - saved.at < REMIND_AFTER_MS
        );
    } catch {
        return false;
    }
};

const rememberDismissed = (id: string) => {
    try {
        localStorage.setItem(
            STORAGE_KEY,
            JSON.stringify({ id, at: Date.now() }),
        );
    } catch {
        // Private mode or storage blocked: it simply asks again next time.
    }
};

/**
 * The campaign popup — "Spécial fin d'année, jusqu'à −30 %".
 *
 * Mounted by SiteHeader, like the price-mode chooser and the review prompt,
 * because the header is the one thing every storefront page shares. It is
 * careful to be the last of the three:
 *
 * - On a first visit the chooser asks "particulier ou pro ?" first; the promo
 *   waits for the next page instead of popping up behind the answer.
 * - Whenever any other dialog is open (the review prompt, the cart drawer,
 *   the search panel, a menu) it waits for that to close.
 *
 * Shoppers only — guests and buyers. Sellers and the desk browse the
 * storefront to check it, not to be sold to. Closed by any means (the X,
 * "Plus tard", Escape, the backdrop, or following the link), it stays closed
 * for REMIND_AFTER_MS for this campaign.
 */
export default function PromoPopup() {
    const { t } = useTranslation();
    const page = usePage();
    const { promotion } = usePromotion();
    const { needs_choice } = usePriceMode();
    const user = (page.props.auth as { user?: User | null } | undefined)?.user;

    /*
     * Captured once per page mount: if the chooser was due when this page
     * opened, this page belongs to it. Read from state rather than the live
     * prop, which turns false the moment it is answered — and would then
     * open this one straight behind it.
     */
    const [chooserFirst] = useState(needs_choice);
    const [open, setOpen] = useState(false);

    const shopper =
        !user || user.role === 'buyer' || user.role === 'professional_buyer';
    const quiet = QUIET_PAGES.some((prefix) =>
        page.component.startsWith(prefix),
    );
    // Already looking at the offers: the popup would cover what it points to.
    const onOffers =
        page.component === 'buyer/products/index' &&
        /[?&]promo=1/.test(page.url);
    const promotionId = promotion?.id;

    useEffect(() => {
        if (
            !promotionId ||
            !shopper ||
            quiet ||
            onOffers ||
            chooserFirst ||
            needs_choice ||
            recentlyDismissed(promotionId)
        ) {
            return;
        }

        let timer = 0;

        const tryOpen = () => {
            // Radix mounts a dialog's content only while it is open, so any
            // match here is something the visitor is looking at right now.
            if (
                document.querySelector('[role="dialog"], [role="alertdialog"]')
            ) {
                timer = window.setTimeout(tryOpen, RETRY_MS);

                return;
            }

            setOpen(true);
        };

        timer = window.setTimeout(tryOpen, OPEN_DELAY_MS);

        return () => window.clearTimeout(timer);
    }, [promotionId, shopper, quiet, onOffers, chooserFirst, needs_choice]);

    if (!promotion) {
        return null;
    }

    const close = () => {
        rememberDismissed(promotion.id);
        setOpen(false);
    };

    return (
        <DialogPrimitive.Root
            open={open}
            // Escape and the backdrop as well as the buttons: every way out
            // is remembered, not only the X.
            onOpenChange={(next) => (next ? setOpen(true) : close())}
        >
            <DialogPortal>
                <DialogOverlay className="bg-souk-title/55 backdrop-blur-[3px] duration-500" />
                {/* The title already carries the whole offer; there is no
                    separate description to point at. */}
                <DialogPrimitive.Content
                    aria-describedby={undefined}
                    className="fixed top-1/2 left-1/2 z-50 grid max-h-[calc(100svh-1.5rem)] w-[calc(100%-1.5rem)] max-w-[56rem] -translate-x-1/2 -translate-y-1/2 overflow-y-auto overscroll-contain rounded-2xl border border-souk-brown/15 bg-linear-to-b from-souk-peach to-souk-paper shadow-2xl shadow-souk-title/40 duration-500 data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=closed]:zoom-out-95 data-[state=open]:animate-in data-[state=open]:fade-in-0 data-[state=open]:zoom-in-95 data-[state=open]:slide-in-from-bottom-6 sm:grid-cols-[minmax(0,1.12fr)_minmax(0,1fr)] sm:overflow-hidden"
                >
                    <DialogPrimitive.Close
                        aria-label={t('common.promo.close')}
                        className="absolute end-3 top-3 z-20 grid size-9 place-items-center rounded-full bg-souk-paper/85 text-souk-title shadow-md ring-1 shadow-souk-title/10 ring-souk-brown/10 backdrop-blur transition-[background-color,transform] duration-200 hover:scale-105 hover:bg-souk-paper focus-visible:ring-2 focus-visible:ring-souk-brown focus-visible:outline-none"
                    >
                        <X className="h-4 w-4" strokeWidth={1.75} />
                    </DialogPrimitive.Close>

                    {/* ── The photograph: on top on a phone, at the end
                        side from a tablet up (so on the left in Arabic).
                        Its inner edge is masked to transparent, so it melts
                        into the card's plaster gradient — the same one the
                        copy sits on, at every height — as the artwork does. ── */}
                    <div className="relative h-44 overflow-hidden [mask-image:linear-gradient(to_top,transparent,black_35%)] min-[400px]:h-52 sm:order-2 sm:h-auto sm:min-h-[34rem] sm:[mask-image:linear-gradient(to_left,black_78%,transparent)] rtl:sm:[mask-image:linear-gradient(to_right,black_78%,transparent)]">
                        <div className="absolute inset-0 motion-safe:animate-arch-unveil">
                            <img
                                src={room}
                                alt={t('common.promo.image_alt')}
                                className="h-full w-full object-cover object-[center_62%] motion-safe:animate-ken-burns sm:object-center"
                            />
                        </div>
                    </div>

                    {/* ── The message ── */}
                    <div className="relative overflow-hidden px-5 pt-5 pb-6 sm:order-1 sm:flex sm:items-center sm:justify-center sm:px-10 sm:py-12">
                        {/* The warm pool of a lantern, drifting behind the
                            copy. */}
                        <span
                            aria-hidden
                            className="pointer-events-none absolute -top-28 left-1/2 h-72 w-72 -translate-x-1/2 rounded-full bg-[radial-gradient(circle,rgba(201,150,74,0.30),transparent_65%)] motion-safe:animate-float-slow"
                        />

                        <div className="relative w-full">
                            <PromoMessage
                                heading={DialogPrimitive.Title}
                                onNavigate={close}
                                secondary={
                                    <button
                                        type="button"
                                        onClick={close}
                                        className="cursor-pointer px-3 py-1.5 text-sm text-souk-brown-deep/60 underline-offset-4 transition-colors hover:text-souk-title hover:underline"
                                    >
                                        {t('common.promo.later')}
                                    </button>
                                }
                            />
                        </div>
                    </div>
                </DialogPrimitive.Content>
            </DialogPortal>
        </DialogPrimitive.Root>
    );
}
