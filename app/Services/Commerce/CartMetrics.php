<?php

namespace App\Services\Commerce;

use App\Models\Shop;

/**
 * The four headline numbers on the Carts & orders page, plus the three tab
 * counts. Each is a single grouped aggregate, shop-scoped — never counted in PHP.
 *
 * Recovery rate is the honest WhatsApp metric the locked port decision defined:
 * recovered ÷ carts WITH a phone number in the window. A cart with no phone can't
 * be recovered over WhatsApp, so it's excluded from BOTH sides of the fraction —
 * which is what makes the card's "Of carts with a phone number" caption literally
 * true (the Node original mixed a windowed-recovered numerator with an all-time
 * open-with-phone denominator, so its caption lied).
 *
 * "Recovered revenue" and its count, by contrast, are ALL recovered carts in the
 * window (the real money back), so the number isn't quietly under-reported; its
 * caption is a plain count, not a fraction, so it can't mix bases.
 *
 * The lists behind the tabs are cursor-paginated (no total there), so the tab
 * counts live here — the same split Contacts uses (list vs /contacts/stats).
 */
class CartMetrics
{
    /** Recovery/COD window, in days — matches the page's own 3-day frame. */
    public const WINDOW_DAYS = 3;

    /**
     * @return array{
     *   window_days: int,
     *   currency: string|null,
     *   recovered_revenue_cents: int,
     *   recovered_count: int,
     *   recovery_rate: int,
     *   cod_confirmation_rate: int,
     *   cod_waiting: int,
     *   missing_phone: int,
     *   counts: array{abandoned: int, orders: int, cod: int},
     * }
     */
    public function forShop(Shop $shop): array
    {
        $since = now()->subDays(self::WINDOW_DAYS);

        // Only count money that's in the shop's own currency. Both ingest paths store
        // total_cents in shop currency already (webhook `currency` field + shop-
        // currency total_price; backfill uses totalPriceSet.shopMoney), so this is
        // defence-in-depth: a stray presentment-currency row can't pollute a total
        // we then label with the shop currency. Rows with a null currency are
        // treated as the shop's; the filter is skipped when the shop currency is
        // unknown (we can't tell, so we don't drop anything).
        $shopCurrency = $shop->currency;
        $sameCurrency = fn ($q) => $q->where('currency', $shopCurrency)->orWhereNull('currency');

        // Recovered carts in the window: total money back + count, and the phone-
        // reachable subset that feeds the recovery-rate numerator — all shop-currency.
        $recovered = $shop->checkouts()
            ->where('status', 'recovered')
            ->whereBetween('recovered_at', [$since, now()])
            ->when($shopCurrency !== null, fn ($q) => $q->where($sameCurrency))
            ->toBase()
            ->selectRaw(
                'count(*) as total,'
                .' coalesce(sum(total_cents), 0) as revenue_cents,'
                .' coalesce(sum(case when wa_id is not null then 1 else 0 end), 0) as with_phone'
            )
            ->first();

        $recoveredCount = (int) $recovered->total;
        $recoveredRevenueCents = (int) $recovered->revenue_cents;
        $recoveredWithPhone = (int) $recovered->with_phone;

        // Open carts still recoverable over WhatsApp — abandoned in the window
        // and carrying a phone. The other half of the recovery-rate denominator.
        $openWithPhone = $shop->checkouts()
            ->where('status', 'open')
            ->whereNotNull('wa_id')
            ->where('abandoned_at', '>=', $since)
            ->when($shopCurrency !== null, fn ($q) => $q->where($sameCurrency))
            ->count();

        $cartsWithPhoneInWindow = $recoveredWithPhone + $openWithPhone;
        $recoveryRate = $cartsWithPhoneInWindow > 0
            ? (int) round($recoveredWithPhone / $cartsWithPhoneInWindow * 100)
            : 0;

        // COD confirmation over the window, by processed_at.
        $cod = $shop->orders()
            ->where('is_cod', true)
            ->whereBetween('processed_at', [$since, now()])
            ->toBase()
            ->selectRaw(
                'count(*) as total,'
                ." coalesce(sum(case when cod_status = 'confirmed' then 1 else 0 end), 0) as confirmed,"
                ." coalesce(sum(case when cod_status = 'pending' then 1 else 0 end), 0) as waiting"
            )
            ->first();

        $codTotal = (int) $cod->total;
        $codConfirmationRate = $codTotal > 0
            ? (int) round((int) $cod->confirmed / $codTotal * 100)
            : 0;

        // Currently-open carts with no phone at all — a standing backlog we can't
        // reach, so it's a live count, not windowed (backs "Make phone required").
        $missingPhone = $shop->checkouts()
            ->where('status', 'open')
            ->whereNull('wa_id')
            ->count();

        return [
            'window_days' => self::WINDOW_DAYS,
            'currency' => $shop->currency,
            'recovered_revenue_cents' => $recoveredRevenueCents,
            'recovered_count' => $recoveredCount,
            'recovery_rate' => $recoveryRate,
            'cod_confirmation_rate' => $codConfirmationRate,
            'cod_waiting' => (int) $cod->waiting,
            'missing_phone' => $missingPhone,
            'counts' => [
                'abandoned' => $shop->checkouts()->where('status', 'open')->count(),
                'orders' => $shop->orders()->count(),
                'cod' => $shop->orders()->where('is_cod', true)->count(),
            ],
        ];
    }
}
