import type { ReactNode } from 'react';
import TranslatingBadge from '@/components/admin/translating-badge';
import ProductDescription from '@/components/product-description';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import type { Product, TranslatedLocale, TranslationStatus } from '@/types';

const LANGUAGES: { locale: TranslatedLocale; label: string }[] = [
    { locale: 'en', label: 'Anglais' },
    { locale: 'ar', label: 'Arabe' },
];

/** How each state of a translation reads to the desk. */
export const TRANSLATION_STATUS: Record<
    TranslationStatus,
    { label: string; className: string }
> = {
    missing: { label: 'Manquante', className: 'bg-ink/5 text-ink-soft' },
    outdated: {
        label: 'À revoir — le français a changé',
        className: 'bg-amber-100 text-amber-800',
    },
    current: { label: 'À jour', className: 'bg-emerald-100 text-emerald-800' },
};

/**
 * The French a product's variants are translated from: every distinct value,
 * and the axes the desk named itself — as ProductTranslationService::source().
 */
function frenchOptions(product: Product): string[] {
    const texts = (product.variants ?? []).flatMap((variant) =>
        variant.options.flatMap((option) =>
            option.type === 'other'
                ? [option.name, option.value]
                : [option.value],
        ),
    );

    return [...new Set(texts.map((text) => text.trim()).filter(Boolean))];
}

/** One piece of text, the French beside its translation. */
function Pair({
    label,
    french,
    translated,
    locale,
}: {
    label: string;
    french: ReactNode;
    /** Null when there is none: the storefront shows the French. */
    translated: ReactNode;
    locale: TranslatedLocale;
}) {
    return (
        <div>
            <p className="text-xs font-medium text-ink-soft">{label}</p>
            <div className="mt-1.5 grid gap-3 sm:grid-cols-2">
                <div
                    lang="fr"
                    dir="ltr"
                    className="min-w-0 rounded-lg bg-muted/50 p-3 text-sm break-words text-ink-soft"
                >
                    {french}
                </div>
                <div
                    lang={locale}
                    dir={locale === 'ar' ? 'rtl' : 'ltr'}
                    className="min-w-0 rounded-lg border border-border p-3 text-sm break-words text-ink"
                >
                    {translated ?? '—'}
                </div>
            </div>
        </div>
    );
}

/**
 * What buyers read in English and Arabic, next to the French it was made
 * from. Read only: translations are Claude's, made after each save.
 */
export default function ProductTranslationsDialog({
    product,
    status,
    onClose,
}: {
    product: Product;
    status: Record<TranslatedLocale, TranslationStatus>;
    onClose: () => void;
}) {
    const options = frenchOptions(product);

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
                <DialogHeader>
                    <DialogTitle>Traductions — {product.name}</DialogTitle>
                    <DialogDescription>
                        Le français et le texte que voient les acheteurs dans
                        chaque langue. Sans traduction, la boutique affiche le
                        français.
                    </DialogDescription>
                </DialogHeader>

                <Tabs defaultValue="en" className="min-w-0">
                    <TabsList>
                        {LANGUAGES.map(({ locale, label }) => (
                            <TabsTrigger key={locale} value={locale}>
                                {label}
                            </TabsTrigger>
                        ))}
                    </TabsList>

                    {LANGUAGES.map(({ locale }) => {
                        const translation = product.translations?.[locale];
                        const state = TRANSLATION_STATUS[status[locale]];

                        return (
                            <TabsContent
                                key={locale}
                                value={locale}
                                className="mt-4 space-y-4"
                            >
                                {product.is_translating ? (
                                    <TranslatingBadge />
                                ) : (
                                    <span
                                        className={`inline-flex rounded-full px-2.5 py-0.5 text-xs font-medium ${state.className}`}
                                    >
                                        {state.label}
                                    </span>
                                )}

                                <Pair
                                    label="Nom"
                                    locale={locale}
                                    french={product.name}
                                    translated={translation?.name || null}
                                />

                                {product.description && (
                                    <Pair
                                        label="Description"
                                        locale={locale}
                                        french={
                                            <ProductDescription
                                                html={product.description}
                                            />
                                        }
                                        translated={
                                            translation?.description ? (
                                                <ProductDescription
                                                    html={
                                                        translation.description
                                                    }
                                                />
                                            ) : null
                                        }
                                    />
                                )}

                                {options.length > 0 && (
                                    <div>
                                        <p className="text-xs font-medium text-ink-soft">
                                            Déclinaisons
                                        </p>
                                        <ul className="mt-1.5 divide-y divide-border rounded-lg border border-border text-sm">
                                            {options.map((french) => (
                                                <li
                                                    key={french}
                                                    className="grid grid-cols-2 gap-3 px-3 py-2"
                                                >
                                                    <span
                                                        lang="fr"
                                                        className="min-w-0 break-words text-ink-soft"
                                                    >
                                                        {french}
                                                    </span>
                                                    <span
                                                        lang={locale}
                                                        dir={
                                                            locale === 'ar'
                                                                ? 'rtl'
                                                                : 'ltr'
                                                        }
                                                        className="min-w-0 break-words text-ink"
                                                    >
                                                        {translation?.options?.[
                                                            french
                                                        ] ?? '—'}
                                                    </span>
                                                </li>
                                            ))}
                                        </ul>
                                    </div>
                                )}
                            </TabsContent>
                        );
                    })}
                </Tabs>
            </DialogContent>
        </Dialog>
    );
}
