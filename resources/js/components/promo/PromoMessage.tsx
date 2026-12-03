import { Link } from '@inertiajs/react';
import { ArrowRight, Truck } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import type { CSSProperties, ElementType, ReactNode } from 'react';
import { ZellijStarIcon } from '@/components/home/CraftIcons';
import { usePromotion } from '@/hooks/use-promotion';
import { useTranslation } from '@/hooks/use-translation';

/** The crafts the campaign covers, in the order the artwork lists them. */
const TAGS = ['furniture', 'decoration', 'crafts', 'hospitality'] as const;

const prefersReducedMotion = () =>
    typeof window !== 'undefined' &&
    window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/**
 * A number that counts up from zero the first time it scrolls into view.
 *
 * Renders the final figure, and the animation writes straight onto the node
 * from rAF — a per-frame setState would re-render the whole message for every
 * digit. So the number is right for anyone with motion turned off, without
 * IntersectionObserver, or before the effect has run at all.
 */
export function CountUp({
    to,
    delay = 300,
    duration = 1100,
}: {
    to: number;
    delay?: number;
    duration?: number;
}) {
    const ref = useRef<HTMLSpanElement | null>(null);

    useEffect(() => {
        const node = ref.current;

        if (
            !node ||
            prefersReducedMotion() ||
            typeof IntersectionObserver === 'undefined'
        ) {
            return;
        }

        let frame = 0;
        let timer = 0;

        node.textContent = '0';

        const observer = new IntersectionObserver(
            (entries) => {
                if (!entries[0]?.isIntersecting) {
                    return;
                }

                observer.disconnect();

                timer = window.setTimeout(() => {
                    let start = 0;

                    const step = (now: number) => {
                        start ||= now;
                        const progress = Math.min(1, (now - start) / duration);
                        // Ease-out cubic: quick off the mark, settling onto
                        // the figure rather than slamming into it.
                        const eased = 1 - (1 - progress) ** 3;
                        node.textContent = String(Math.round(eased * to));

                        if (progress < 1) {
                            frame = requestAnimationFrame(step);
                        }
                    };

                    frame = requestAnimationFrame(step);
                }, delay);
            },
            { threshold: 0.4 },
        );

        observer.observe(node);

        return () => {
            observer.disconnect();
            window.clearTimeout(timer);
            cancelAnimationFrame(frame);
            node.textContent = String(to);
        };
    }, [to, delay, duration]);

    return (
        <span ref={ref} className="tabular-nums">
            {to}
        </span>
    );
}

/**
 * "-30 %", spaced per language by the translation ("-30 %" in French,
 * "-30%" in English) and counting up. A plain hyphen, not a minus sign:
 * Didot draws U+2212 and the en dash nearly as wide as a digit, so "−30"
 * read as "—30".
 *
 * Isolated left-to-right: in an Arabic paragraph the bidi algorithm would
 * otherwise carry the minus sign over to the far side of the number.
 */
export function PromoPercent({
    percent,
    delay,
}: {
    percent: number;
    delay?: number;
}) {
    const { t } = useTranslation();
    const [before, after = ''] = t('common.promo.percent').split(':value');

    return (
        <bdi dir="ltr" className="whitespace-nowrap">
            {before}
            <CountUp to={percent} delay={delay} />
            {after}
        </bdi>
    );
}

/** "Mobilier • Décoration • Artisanat • Aménagement hôtelier", then delivery. */
export function PromoTags({
    className = '',
    tone = 'dark',
}: {
    className?: string;
    tone?: 'dark' | 'light';
}) {
    const { t } = useTranslation();

    return (
        <div
            className={`${className} ${tone === 'light' ? 'text-souk-cream/80' : 'text-souk-brown-deep/65'}`}
        >
            <ul className="flex flex-wrap items-center justify-center gap-x-2.5 gap-y-1 text-[10.5px] font-semibold tracking-[0.16em] uppercase rtl:text-xs rtl:tracking-normal">
                {TAGS.map((tag, index) => (
                    <li key={tag} className="flex items-center gap-2.5">
                        {index > 0 && (
                            <span
                                aria-hidden
                                className="h-1 w-1 rotate-45 bg-souk-brown/45"
                            />
                        )}
                        {t(`common.promo.tag.${tag}`)}
                    </li>
                ))}
            </ul>
            <p className="mt-2 flex items-center justify-center gap-1.5 text-xs">
                <Truck className="h-3.5 w-3.5 shrink-0" strokeWidth={1.6} />
                {t('common.promo.delivery')}
            </p>
        </div>
    );
}

/** One line of the message, rising into focus after `delay` ms. */
export function Rise({
    delay,
    children,
    className = '',
    as: Tag = 'div',
}: {
    delay: number;
    children: ReactNode;
    className?: string;
    as?: ElementType;
}) {
    return (
        <Tag
            className={`motion-safe:animate-promo-rise ${className}`}
            style={{ animationDelay: `${delay}ms` } as CSSProperties}
        >
            {children}
        </Tag>
    );
}

/**
 * Type sizes and spacing per placement. The hero slide shares the hero's
 * fixed height (as little as 18rem on a short laptop), so it drops the craft
 * list and tightens everything else.
 */
const SIZES = {
    popup: {
        eyebrow: 'text-[1.6rem] sm:text-[2rem]',
        ornament: 'mt-3',
        heading: 'mt-2',
        upTo: 'text-xl sm:text-[1.65rem]',
        figure: 'text-[4.25rem] sm:text-[5.75rem]',
        figureDelay: 550,
        sub: 'text-[1.4rem] sm:text-[1.75rem]',
        cta: 'mt-7',
        tags: true,
        ticker: false,
    },
    hero: {
        eyebrow: 'text-xl sm:text-2xl lg:text-[1.9rem]',
        ornament: 'mt-2 lg:mt-3 [@media(max-height:680px)]:hidden',
        heading: 'mt-1 lg:mt-2',
        upTo: 'text-lg sm:text-xl lg:text-2xl',
        figure: 'text-[3.5rem] sm:text-[4.25rem] lg:text-[clamp(4.25rem,11svh,5.75rem)]',
        figureDelay: 450,
        sub: 'text-lg sm:text-xl lg:text-[1.65rem]',
        tickerTitle:
            'text-[2.25rem] sm:text-[2.5rem] lg:text-[clamp(2.75rem,7svh,3.5rem)]',
        tickerSub: 'text-base sm:text-lg lg:text-xl',
        cta: 'mt-4 lg:mt-[clamp(1rem,3svh,1.5rem)]',
        tags: false,
        ticker: true,
    },
} as const;

/** How long each message of the hero's ticker stays before the next rolls in. */
const TICKER_MS = 3600;

/** Where a ticker line sits: showing, gone up, or waiting below. */
type TickerState = 'in' | 'out' | 'wait';

const TICKER_STATES: Record<TickerState, string> = {
    in: 'translate-y-0 opacity-100 blur-none duration-600',
    out: '-translate-y-[0.6em] opacity-0 blur-[3px] duration-300',
    wait: 'translate-y-[0.6em] opacity-0 blur-[3px] duration-0',
};

/**
 * Leaving is quick and arriving waits for it, so the two messages never
 * sit on top of each other mid-roll.
 */
const TICKER_DELAY: Record<TickerState, number> = { in: 260, out: 0, wait: 0 };

/**
 * One line of a ticker message. Lines move one after another, top first,
 * so a message rolls up line by line rather than as a block.
 */
function TickerLine({
    state,
    index,
    className = '',
    children,
}: {
    state: TickerState;
    index: number;
    className?: string;
    children: ReactNode;
}) {
    return (
        <span
            className={`block max-w-full transition-[translate,opacity,filter] ease-[cubic-bezier(0.2,0.7,0.2,1)] motion-reduce:transition-none ${TICKER_STATES[state]} ${className}`}
            style={
                {
                    transitionDelay: `${TICKER_DELAY[state] + index * 80}ms`,
                } as CSSProperties
            }
        >
            {children}
        </span>
    );
}

/**
 * The hero's headline, rolling between the offer's messages like a shop's
 * ticker: "Jusqu'à -30 % sur toute la sélection", then delivery, then the
 * end date (when the campaign has one), and round again — the figure
 * counting up afresh each time it comes back.
 *
 * Every message sits in the same grid cell, so the block keeps the height
 * of the tallest and nothing below it jumps. Only the offer itself is read
 * out as the heading; the other messages repeat facts and are hidden from
 * screen readers. With reduced motion it stays on the offer.
 */
function PromoTicker({
    heading: Heading,
    percent,
    sizes,
}: {
    heading: ElementType;
    percent: number;
    sizes: (typeof SIZES)['hero'];
}) {
    const { t } = useTranslation();
    const { endsOn } = usePromotion();
    const [step, setStep] = useState(0);

    useEffect(() => {
        if (prefersReducedMotion()) {
            return;
        }

        const timer = window.setInterval(
            () => setStep((current) => current + 1),
            TICKER_MS,
        );

        return () => window.clearInterval(timer);
    }, []);

    const count = endsOn ? 3 : 2;
    const active = step % count;
    const previous = step === 0 ? -1 : (step - 1) % count;
    const stateOf = (slide: number): TickerState =>
        slide === active ? 'in' : slide === previous ? 'out' : 'wait';

    const title = `bg-linear-to-b from-souk-brown to-souk-brown-deep bg-clip-text pb-1 leading-[1.05] font-bold tracking-tight text-balance text-transparent ${sizes.tickerTitle}`;
    const slide =
        'col-start-1 row-start-1 flex flex-col items-center justify-center';

    return (
        // minmax(0, 1fr): a long line wraps instead of widening the column.
        <Heading className="grid grid-cols-[minmax(0,1fr)] font-display text-souk-title">
            <span className={slide}>
                <TickerLine
                    state={stateOf(0)}
                    index={0}
                    className="flex flex-wrap items-baseline justify-center gap-x-3 sm:gap-x-4"
                >
                    <span className={sizes.upTo}>
                        {t('common.promo.up_to')}
                    </span>
                    <span
                        className={`bg-linear-to-b from-souk-brown to-souk-brown-deep bg-clip-text leading-none font-bold tracking-tight text-transparent ${sizes.figure}`}
                    >
                        <PromoPercent
                            // A fresh count each time the offer comes round.
                            key={Math.floor(step / count)}
                            percent={percent}
                            delay={step === 0 ? sizes.figureDelay : 250}
                        />
                    </span>
                </TickerLine>
                <TickerLine
                    state={stateOf(0)}
                    index={1}
                    className={`mt-1 ${sizes.sub}`}
                >
                    {t('common.promo.on_selection')}
                </TickerLine>
            </span>

            <span aria-hidden className={slide}>
                <TickerLine state={stateOf(1)} index={0} className={title}>
                    {t('common.promo.ticker.anywhere')}
                </TickerLine>
                <TickerLine
                    state={stateOf(1)}
                    index={1}
                    className={`mt-3 text-balance text-souk-brown-deep/80 ${sizes.tickerSub}`}
                >
                    <Truck
                        className="me-2 inline h-[1.1em] w-[1.1em] -translate-y-px align-middle text-souk-brown"
                        strokeWidth={1.5}
                    />
                    {t('common.promo.delivery')}
                </TickerLine>
            </span>

            {endsOn && (
                <span aria-hidden className={slide}>
                    <TickerLine state={stateOf(2)} index={0} className={title}>
                        {t('common.promo.ticker.hurry')}
                    </TickerLine>
                    <TickerLine
                        state={stateOf(2)}
                        index={1}
                        className={`mt-3 text-balance text-souk-brown-deep/80 ${sizes.tickerSub}`}
                    >
                        {t('common.promo.until').replace(':date', endsOn)}
                    </TickerLine>
                </span>
            )}
        </Heading>
    );
}

/**
 * The campaign's message, shared by the popup and the hero slide so the two
 * can never say different things.
 *
 * Laid out like the artwork it comes from — "Spécial fin d'année", then
 * "Jusqu'à -30 %" with the figure doing the shouting, "sur toute la
 * sélection", the call to action — but in the site's own type and colours:
 * Didot, the souk browns, the arch and zellij-star ornaments. Each line rises
 * in on mount, so remounting it replays the entrance.
 *
 * `heading` lets the popup render its headline as the dialog's title.
 */
export default function PromoMessage({
    heading: Heading = 'h2',
    onNavigate,
    secondary,
    size = 'popup',
}: {
    heading?: ElementType;
    /** Runs as the call to action is followed (the popup records it). */
    onNavigate?: () => void;
    /** Rendered under the call to action — the popup's "Maybe later". */
    secondary?: ReactNode;
    size?: keyof typeof SIZES;
}) {
    const { t } = useTranslation();
    const { promotion, href, endsOn } = usePromotion();

    if (!promotion) {
        return null;
    }

    const sizes = SIZES[size];

    return (
        <div className="relative flex flex-col items-center text-center">
            <Rise delay={120}>
                <p
                    className={`font-display text-souk-brown italic ${sizes.eyebrow}`}
                >
                    {t('common.promo.eyebrow')}
                </p>
            </Rise>

            {/* Rule · star · rule — the zellij ornament the site uses
                between a heading and what it introduces. */}
            <Rise
                delay={220}
                className={`flex items-center gap-3 ${sizes.ornament}`}
            >
                <span className="h-px w-10 bg-souk-brown/30 sm:w-14" />
                <ZellijStarIcon className="h-3.5 w-3.5 text-souk-brown/70" />
                <span className="h-px w-10 bg-souk-brown/30 sm:w-14" />
            </Rise>

            {sizes.ticker ? (
                <Rise delay={320} className={sizes.heading}>
                    <PromoTicker
                        heading={Heading}
                        percent={promotion.percent}
                        sizes={SIZES.hero}
                    />
                </Rise>
            ) : (
                <Heading
                    className={`font-display text-souk-title ${sizes.heading}`}
                >
                    <Rise
                        delay={320}
                        as="span"
                        className="flex flex-wrap items-baseline justify-center gap-x-3 sm:gap-x-4"
                    >
                        <span className={sizes.upTo}>
                            {t('common.promo.up_to')}
                        </span>
                        <span
                            className={`bg-linear-to-b from-souk-brown to-souk-brown-deep bg-clip-text leading-none font-bold tracking-tight text-transparent ${sizes.figure}`}
                        >
                            <PromoPercent
                                percent={promotion.percent}
                                delay={sizes.figureDelay}
                            />
                        </span>
                    </Rise>
                    <Rise
                        delay={440}
                        as="span"
                        className={`mt-1 block ${sizes.sub}`}
                    >
                        {t('common.promo.on_selection')}
                    </Rise>
                </Heading>
            )}

            <Rise delay={560} className={sizes.cta}>
                <Link
                    href={href}
                    onClick={onNavigate}
                    className="group relative inline-flex items-center justify-center gap-2.5 overflow-hidden rounded-md bg-souk-brown px-7 py-3.5 text-sm font-semibold tracking-[0.04em] text-souk-cream shadow-lg shadow-souk-brown/25 transition-[background-color,transform,box-shadow] duration-300 hover:-translate-y-0.5 hover:bg-souk-brown-deep hover:shadow-xl hover:shadow-souk-brown/30 focus-visible:ring-2 focus-visible:ring-souk-brown focus-visible:ring-offset-2 focus-visible:outline-none sm:px-9 sm:text-base"
                >
                    {/* A light passing over the button every few seconds. */}
                    <span
                        aria-hidden
                        className="pointer-events-none absolute inset-y-0 start-0 w-1/4 bg-linear-to-r from-transparent via-white/30 to-transparent motion-safe:animate-promo-sheen"
                    />
                    {t('common.promo.cta')}
                    <ArrowRight
                        className="h-4 w-4 shrink-0 transition-transform duration-300 group-hover:translate-x-1 rtl:rotate-180 rtl:group-hover:-translate-x-1"
                        strokeWidth={1.75}
                    />
                </Link>
            </Rise>

            {secondary && (
                <Rise delay={640} className="mt-2">
                    {secondary}
                </Rise>
            )}

            {/* The ticker already rolls the end date round. */}
            {endsOn && !sizes.ticker && (
                <Rise delay={700} className={secondary ? 'mt-2' : 'mt-3'}>
                    <p className="text-[13px] text-souk-brown-deep/70">
                        {t('common.promo.until').replace(':date', endsOn)}
                    </p>
                </Rise>
            )}

            {sizes.tags && (
                <Rise
                    delay={800}
                    className="mt-6 w-full border-t border-souk-brown/15 pt-4"
                >
                    <PromoTags />
                </Rise>
            )}
        </div>
    );
}
