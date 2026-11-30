<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The storefront campaign ("Spécial fin d'année — jusqu'à -30 %").
 *
 * The campaign is configuration (`hirfaty.promotion`), not data: it announces
 * discounts, it does not apply any. The prices themselves are each product's
 * `sale_price` / `professional_sale_price`, filed by the desk on the product
 * form, and the announcement sends visitors to the whole catalogue.
 */
class PromotionService
{
    /** The dates in the config are written in Moroccan time. */
    private const TIMEZONE = 'Africa/Casablanca';

    /**
     * What the storefront needs to announce the running campaign, or null
     * when there is none — which is what every component checks first.
     *
     * @return array{id: string, percent: int, ends_at: string|null}|null
     */
    public function payload(): ?array
    {
        $campaign = $this->active();

        if ($campaign === null) {
            return null;
        }

        return [
            'id' => $campaign['id'],
            'percent' => $campaign['percent'],
            'ends_at' => $campaign['ends_at']?->toIso8601String(),
        ];
    }

    /**
     * The configured campaign if it is switched on and running at `$now`.
     *
     * @return array{id: string, percent: int, starts_at: CarbonImmutable|null, ends_at: CarbonImmutable|null}|null
     */
    public function active(?CarbonInterface $now = null): ?array
    {
        $config = config('hirfaty.promotion', []);

        if (! ($config['enabled'] ?? false) || ($config['percent'] ?? 0) <= 0) {
            return null;
        }

        $now = CarbonImmutable::instance($now ?? now());
        $startsAt = $this->date($config['starts_at'] ?? null);
        $endsAt = $this->date($config['ends_at'] ?? null);

        if (($startsAt && $now->lt($startsAt)) || ($endsAt && $now->gt($endsAt))) {
            return null;
        }

        return [
            'id' => (string) ($config['id'] ?? 'promotion'),
            'percent' => (int) $config['percent'],
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ];
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse((string) $value, self::TIMEZONE);
    }
}
