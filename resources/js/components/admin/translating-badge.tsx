import { router } from '@inertiajs/react';
import { Loader2 } from 'lucide-react';
import { useEffect } from 'react';
import { toast } from 'sonner';
import type { PageProps } from '@/types';

/**
 * "Traduction en cours" — shown while a translation runs in the queue
 * (`is_translating` on a product, an article or a shop).
 */
export default function TranslatingBadge({
    className,
}: {
    className?: string;
}) {
    return (
        <span
            className={`inline-flex items-center gap-1 rounded-full bg-sky-100 px-2 py-0.5 text-[11px] font-medium text-sky-800 ${className ?? ''}`}
        >
            <Loader2 className="size-3 animate-spin" />
            Traduction en cours
        </span>
    );
}

/**
 * Re-read `only` props every few seconds while `active`, so the badge turns
 * into the finished state by itself — the admin never has to refresh.
 */
export function usePollWhile(active: boolean, only: string[]) {
    useEffect(() => {
        if (!active) {
            return;
        }

        const timer = setInterval(() => {
            router.reload({ only });
        }, 4000);

        return () => clearInterval(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [active]);
}

/**
 * Where an article's or a shop's translation stands: the spinner while it
 * runs, a way to start it when something is missing, nothing once it is done.
 */
export function TranslationState({
    isTranslating,
    isTranslated,
    url,
}: {
    isTranslating?: boolean;
    /** Null or absent when there is nothing to translate. */
    isTranslated?: boolean | null;
    /** Where "Retraduire" posts. */
    url: string;
}) {
    if (isTranslating) {
        return <TranslatingBadge />;
    }

    if (isTranslated !== false) {
        return null;
    }

    return (
        <button
            type="button"
            onClick={() =>
                router.post(
                    url,
                    {},
                    {
                        preserveScroll: true,
                        preserveState: true,
                        onSuccess: (page) => {
                            const { flash } =
                                page.props as unknown as PageProps;

                            if (flash?.error) {
                                toast.error(flash.error);
                            } else if (flash?.success) {
                                toast.success(flash.success);
                            }
                        },
                    },
                )
            }
            className="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-medium text-amber-800 transition hover:bg-amber-200"
        >
            À traduire · Retraduire
        </button>
    );
}
