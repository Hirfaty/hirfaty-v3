import { useEffect, useRef, useState } from 'react';
import PromoMessage from '@/components/promo/PromoMessage';
import { usePromotion } from '@/hooks/use-promotion';
import { useTranslation } from '@/hooks/use-translation';
import room from '@/images/promo/year-end-room.jpg';

/**
 * The campaign as a homepage section — the artwork the popup is drawn from,
 * at full width: the message on a warm plaster panel, the salon beside it.
 *
 * Its animations (the photo opening out of an arch, the copy rising line by
 * line, the figure counting up) are held, paused on their first frame, until
 * the banner scrolls into view: it sits below the hero, and played on load
 * they would be over before anyone reached it.
 *
 * Renders nothing outside the campaign's dates.
 */
export default function PromoBanner() {
    const { t } = useTranslation();
    const { promotion } = usePromotion();
    const ref = useRef<HTMLElement | null>(null);
    const [inView, setInView] = useState(
        () => typeof IntersectionObserver === 'undefined',
    );

    useEffect(() => {
        const node = ref.current;

        if (inView || !node) {
            return;
        }

        const observer = new IntersectionObserver(
            (entries) => {
                if (entries[0]?.isIntersecting) {
                    setInView(true);
                    observer.disconnect();
                }
            },
            { threshold: 0.25 },
        );

        observer.observe(node);

        return () => observer.disconnect();
    }, [inView]);

    if (!promotion) {
        return null;
    }

    return (
        <section
            ref={ref}
            data-inview={inView}
            aria-label={t('common.promo.eyebrow')}
            className="bg-souk-paper px-5 py-10 sm:px-8 sm:py-14 lg:px-12 [&:not([data-inview=true])_*]:[animation-play-state:paused]"
        >
            <div className="group mx-auto grid max-w-[1440px] overflow-hidden rounded-2xl border border-souk-brown/15 bg-linear-to-b from-souk-peach to-souk-paper shadow-[0_30px_80px_-50px_var(--color-souk-brown)] md:grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)]">
                {/* ── The photograph, at the end side from a tablet up,
                    its inner edge masked into the card's gradient. ── */}
                <div className="relative h-60 overflow-hidden [mask-image:linear-gradient(to_top,transparent,black_30%)] sm:h-80 md:order-2 md:h-auto md:min-h-[32rem] md:[mask-image:linear-gradient(to_left,black_75%,transparent)] rtl:md:[mask-image:linear-gradient(to_right,black_75%,transparent)]">
                    <div className="absolute inset-0 motion-safe:animate-arch-unveil">
                        <img
                            src={room}
                            alt={t('common.promo.image_alt')}
                            loading="lazy"
                            className="h-full w-full object-cover object-[center_62%] transition-transform duration-[2500ms] ease-out group-hover:scale-[1.06] md:object-center"
                        />
                    </div>
                </div>

                {/* ── The message ── */}
                <div className="relative overflow-hidden px-6 pt-4 pb-8 sm:px-10 md:order-1 md:flex md:items-center md:justify-center md:px-12 md:py-14 lg:px-16">
                    <span
                        aria-hidden
                        className="pointer-events-none absolute -top-32 left-1/2 h-80 w-80 -translate-x-1/2 rounded-full bg-[radial-gradient(circle,rgba(201,150,74,0.28),transparent_65%)] motion-safe:animate-float-slow"
                    />

                    <div className="relative w-full max-w-xl">
                        <PromoMessage size="banner" />
                    </div>
                </div>
            </div>
        </section>
    );
}
