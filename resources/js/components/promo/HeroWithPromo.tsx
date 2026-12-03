import { useState } from 'react';
import type { CSSProperties, ReactNode } from 'react';
import PromoMessage from '@/components/promo/PromoMessage';
import { usePromotion } from '@/hooks/use-promotion';
import { useTranslation } from '@/hooks/use-translation';
import room from '@/images/promo/year-end-room.jpg';

type Scene = 'hero' | 'promo';

const SCENES: Scene[] = ['hero', 'promo'];

/**
 * How long each scene stays. The hero goes first, long enough to read its
 * claim; the offer gets longer, since it
 * has more to read.
 */
const SCENE_MS: Record<Scene, number> = { hero: 5000, promo: 9000 };

/**
 * The homepage hero, taking turns with the campaign.
 *
 * "L'âme marocaine, signée" shows first; then the offer pops up in the same
 * frame, holds, and hands back — round and round, for as long as the
 * campaign runs. Outside the campaign this is just the hero.
 *
 * The timing lives in CSS, not in a timer: the active bar in the switcher
 * fills over its scene's duration, and its `animationend` turns the scene.
 * So hovering the hero or tabbing into it (which pauses the bar) holds the scene
 * for as long as the visitor is reading it; a background tab, where
 * animations do not run, never piles up turns; and with reduced motion
 * there is no animation, so nothing moves on its own — the bars still
 * switch scenes by hand.
 *
 * The scene that is not showing stays mounted (the hero's h1 is the page's
 * heading either way) but `inert`, so neither keyboard nor screen reader
 * lands on what cannot be seen.
 */
export default function HeroWithPromo({ children }: { children: ReactNode }) {
    const { t } = useTranslation();
    const { promotion } = usePromotion();
    const [scene, setScene] = useState<Scene>('hero');
    /** Counts the offer's appearances; remounting replays its entrance. */
    const [round, setRound] = useState(0);

    if (!promotion) {
        return <>{children}</>;
    }

    const show = (next: Scene) => {
        if (next === 'promo') {
            setRound((r) => r + 1);
        }

        setScene(next);
    };

    const onPromo = scene === 'promo';

    const labels: Record<Scene, string> = {
        hero: t('welcome.hero.line'),
        promo: t('common.promo.eyebrow'),
    };

    return (
        <div className="group/scenes relative mx-auto max-w-384">
            <div
                inert={onPromo}
                aria-hidden={onPromo}
                className={`transition-[opacity,scale,filter] duration-700 ease-out ${
                    onPromo
                        ? 'pointer-events-none scale-[0.985] opacity-0 blur-[3px]'
                        : 'opacity-100'
                }`}
            >
                {children}
            </div>

            <div
                inert={!onPromo}
                aria-hidden={!onPromo}
                className={`absolute inset-0 z-40 transition-opacity duration-500 ${
                    onPromo ? 'opacity-100' : 'pointer-events-none opacity-0'
                }`}
            >
                <PromoScene key={round} />
            </div>

            {/* The switcher. Each bar is a button; the active one fills for
                as long as its scene stays. In the bottom-end corner: clear
                of the hero's dots (centred) and of the offer's copy (which
                sits on the start side), over the photo instead. */}
            <div
                role="group"
                aria-label={labels.promo}
                className="absolute end-5 bottom-4 z-50 flex items-center gap-1.5 sm:end-8 sm:bottom-6 lg:bottom-8"
            >
                {SCENES.map((item) => (
                    <button
                        key={item}
                        type="button"
                        onClick={() => show(item)}
                        aria-label={labels[item]}
                        aria-current={scene === item}
                        className={`relative h-1.5 w-8 cursor-pointer overflow-hidden rounded-full transition-colors duration-500 sm:w-11 ${
                            onPromo
                                ? 'bg-souk-brown/20 hover:bg-souk-brown/35'
                                : 'bg-white/40 hover:bg-white/60'
                        }`}
                    >
                        {scene === item && (
                            <span
                                // A fresh bar per turn, so it starts from empty.
                                key={`${item}-${round}`}
                                onAnimationEnd={() =>
                                    show(item === 'hero' ? 'promo' : 'hero')
                                }
                                style={
                                    {
                                        animationDuration: `${SCENE_MS[item]}ms`,
                                    } as CSSProperties
                                }
                                className={`absolute inset-0 origin-left rounded-full group-hover/scenes:[animation-play-state:paused] group-has-[:focus-visible]/scenes:[animation-play-state:paused] motion-safe:animate-[scene-progress_linear_both] rtl:origin-right ${
                                    onPromo ? 'bg-souk-brown' : 'bg-souk-cream'
                                }`}
                            />
                        )}
                    </button>
                ))}
            </div>
        </div>
    );
}

/**
 * The offer with the hero's frame to itself, at the height the hero slider
 * has. Its headline is the page's h1, since there is no hero claim above it.
 */
export function PromoHero() {
    const { promotion } = usePromotion();

    if (!promotion) {
        return null;
    }

    return (
        <div className="relative mx-auto h-[clamp(25rem,58svh,30rem)] max-w-384 sm:h-[clamp(18rem,50svh,30rem)]">
            <PromoScene heading="h1" />
        </div>
    );
}

/**
 * The offer, filling the hero's frame: the message on the warm plaster of
 * the artwork, the salon beside it — or, on a phone, behind it, under a
 * veil that keeps the lanterns showing above the copy.
 */
function PromoScene({ heading = 'h2' }: { heading?: 'h1' | 'h2' }) {
    const { t } = useTranslation();

    return (
        <div className="relative h-full w-full overflow-hidden bg-souk-peach motion-safe:animate-promo-pop sm:grid sm:grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)]">
            <div className="absolute inset-0 sm:relative sm:order-2">
                <div className="absolute inset-0">
                    <img
                        src={room}
                        alt={t('common.promo.image_alt')}
                        className="h-full w-full object-cover object-[center_20%] sm:object-[center_62%]"
                    />
                </div>
            </div>

            {/* Phone only: the photo stays legible at the top and gives way
                to plaster where the copy sits. */}
            <span
                aria-hidden
                className="pointer-events-none absolute inset-0 bg-linear-to-b from-transparent from-5% via-souk-peach/85 via-55% to-souk-peach sm:hidden"
            />

            <div className="relative flex h-full flex-col items-center justify-end overflow-hidden px-5 pb-11 sm:order-1 sm:justify-center sm:px-10 sm:pb-0">
                {/* The warm pool of a lantern, drifting behind the copy. */}
                <span
                    aria-hidden
                    className="pointer-events-none absolute -top-28 left-1/2 hidden h-80 w-80 -translate-x-1/2 rounded-full bg-[radial-gradient(circle,rgba(201,150,74,0.28),transparent_65%)] motion-safe:animate-float-slow sm:block"
                />

                <div className="relative w-full">
                    <PromoMessage heading={heading} size="hero" />
                </div>
            </div>
        </div>
    );
}
