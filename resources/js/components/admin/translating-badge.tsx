import { router } from '@inertiajs/react';
import { Loader2 } from 'lucide-react';
import { useEffect } from 'react';

/**
 * "Traduction en cours" — shown while a product's translation runs in the
 * queue (Product::$is_translating).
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
