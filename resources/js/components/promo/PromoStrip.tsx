import { ArrowRight } from 'lucide-react';
import { PromoPercent } from '@/components/promo/PromoMessage';
import { usePromotion } from '@/hooks/use-promotion';
import { useTranslation } from '@/hooks/use-translation';
import room from '@/images/promo/year-end-room.jpg';

/**
 * The campaign over the catalogue grid: one line, the salon in an arch, and
 * the switch between the discounted pieces and the whole collection — the
 * same "Promotions" filter the rail offers, so the two always agree.
 *
 * Without discounted pieces on this visitor's price list there is nothing to
 * switch to, and the strip only announces. On a phone the switch drops to a
 * full-width row under the message.
 */
export default function PromoStrip({
    active,
    onToggle,
    className = '',
}: {
    /** Whether the grid is showing only the discounted pieces. */
    active: boolean;
    onToggle: () => void;
    className?: string;
}) {
    const { t } = useTranslation();
    const { promotion, endsOn } = usePromotion();

    if (!promotion) {
        return null;
    }

    return (
        <div
            className={`relative flex flex-wrap items-center gap-x-4 gap-y-3 overflow-hidden rounded-xl border border-souk-brown/15 bg-linear-to-r from-souk-peach to-souk-paper p-3 motion-safe:animate-promo-rise sm:gap-5 sm:p-3.5 sm:pe-5 rtl:bg-linear-to-l ${className}`}
        >
            {/* A light that crosses the strip every few seconds. */}
            <span
                aria-hidden
                className="pointer-events-none absolute inset-y-0 start-0 w-1/5 bg-linear-to-r from-transparent via-white/50 to-transparent motion-safe:animate-promo-sheen"
            />

            {/* The salon, framed in the arch the header icons wear. */}
            <span className="relative h-16 w-13 shrink-0 overflow-hidden rounded-t-full rounded-b-md ring-1 ring-souk-brown/20 sm:h-18 sm:w-14">
                <img
                    src={room}
                    alt=""
                    className="h-full w-full object-cover object-[center_60%] motion-safe:animate-ken-burns"
                />
            </span>

            <div className="relative min-w-0 flex-1">
                <p className="font-display text-sm text-souk-brown italic sm:text-base">
                    {t('common.promo.eyebrow')}
                </p>
                <p className="mt-0.5 font-display text-base leading-snug text-souk-title sm:text-xl">
                    {t('common.promo.up_to')}{' '}
                    <strong className="font-bold text-souk-brown">
                        <PromoPercent percent={promotion.percent} />
                    </strong>{' '}
                    {t('common.promo.on_selection')}
                </p>
                {endsOn && (
                    <p className="mt-0.5 text-xs text-souk-brown-deep/65">
                        {t('common.promo.until').replace(':date', endsOn)}
                    </p>
                )}
            </div>

            {(promotion.has_offers || active) && (
                <button
                    type="button"
                    onClick={onToggle}
                    aria-pressed={active}
                    className={`group relative inline-flex w-full shrink-0 cursor-pointer items-center justify-center gap-2 rounded-md px-4 py-2.5 text-sm font-semibold transition-colors duration-300 sm:w-auto ${
                        active
                            ? 'border border-souk-brown/40 text-souk-brown-deep hover:border-souk-brown hover:bg-souk-brown/5'
                            : 'bg-souk-brown text-souk-cream shadow-md shadow-souk-brown/20 hover:bg-souk-brown-deep'
                    }`}
                >
                    {active
                        ? t('common.promo.strip_all')
                        : t('common.promo.strip_show')}
                    <ArrowRight
                        className="h-4 w-4 shrink-0 transition-transform duration-300 group-hover:translate-x-0.5 rtl:rotate-180 rtl:group-hover:-translate-x-0.5"
                        strokeWidth={1.75}
                    />
                </button>
            )}
        </div>
    );
}
