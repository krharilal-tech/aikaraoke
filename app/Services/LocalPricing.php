<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Models\Setting;
use DateTimeZone;
use Throwable;

/**
 * What each credit pack costs in a visitor's own currency, for the pricing
 * page. The amounts come from Dodo's checkout preview, not an exchange rate
 * of our own, so they follow the same rules as its checkout page (including
 * any Localized Pricing set in Dodo's dashboard).
 *
 * The country comes from the browser's time zone, so no visitor IP has to be
 * sent to a lookup service. It only decides what is displayed: the buyer's
 * billing country at checkout decides what is charged.
 */
final class LocalPricing
{
    private const CACHE_SECONDS = 6 * 3600;
    /** A failed lookup is remembered briefly, so an outage isn't hammered. */
    private const FAILURE_CACHE_SECONDS = 600;

    /**
     * Currencies without two decimals (ISO 4217). Sent with each price,
     * since browsers disagree on some (e.g. IDR) and would be out by 100x.
     */
    private const NO_DECIMALS = [
        'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];
    private const THREE_DECIMALS = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    /** Old time zone names browsers still report, which PHP has no country for. */
    private const OLD_ZONES = [
        'Asia/Saigon' => 'VN',
        'Asia/Katmandu' => 'NP',
        'Asia/Rangoon' => 'MM',
        'Europe/Kiev' => 'UA',
        'America/Buenos_Aires' => 'AR',
        'America/Indianapolis' => 'US',
        'America/Louisville' => 'US',
    ];

    /** ISO country code for a browser time zone, or null if it has none. */
    public static function countryForTimeZone(string $timeZone): ?string
    {
        if (isset(self::OLD_ZONES[$timeZone])) {
            return self::OLD_ZONES[$timeZone];
        }

        try {
            $location = (new DateTimeZone($timeZone))->getLocation();
        } catch (Throwable) {
            return null;
        }

        $country = is_array($location) ? (string) ($location['country_code'] ?? '') : '';

        return preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : null;
    }

    /**
     * @param array<int, array<string, mixed>> $packages packages rows
     * @return array<int, array{amount: int, currency: string, decimals: int}> by package id,
     *         amounts in the currency's smallest unit. Empty means "show INR":
     *         the visitor pays in INR, or a price couldn't be fetched (never a
     *         mix of currencies on one page).
     */
    public static function forCountry(string $country, array $packages): array
    {
        if ($country === 'IN' || $packages === [] || !DodoPayments::configured()) {
            return [];
        }

        $products = [];

        foreach ($packages as $package) {
            $productId = trim((string) ($package['dodo_product_id'] ?? ''));

            if ($productId === '') {
                return [];
            }

            $products[(int) $package['id']] = $productId;
        }

        // Keyed on everything that changes the answer, so editing a pack or
        // switching between test and live takes effect at once.
        $key = md5((string) json_encode([
            Setting::get('dodo_mode', 'test'),
            $country,
            $products,
            array_column($packages, 'price_inr'),
        ]));
        $file = Config::get('paths.tmp') . '/local-prices-' . $key . '.json';
        $cached = self::readCache($file);

        if ($cached !== null) {
            return $cached;
        }

        $prices = self::fetch($country, $products);

        @file_put_contents($file, json_encode([
            'expires' => time() + ($prices === null ? self::FAILURE_CACHE_SECONDS : self::CACHE_SECONDS),
            'prices' => $prices ?? [],
        ]), LOCK_EX);

        return $prices ?? [];
    }

    /**
     * @param array<int, string> $products Dodo product id by package id
     * @return array<int, array{amount: int, currency: string, decimals: int}>|null null if any lookup failed
     */
    private static function fetch(string $country, array $products): ?array
    {
        $dodo = new DodoPayments();
        $prices = [];

        foreach ($products as $packageId => $productId) {
            $preview = $dodo->previewCheckout($productId, $country);
            $currency = (string) ($preview['currency'] ?? '');

            if (!is_int($preview['total_price'] ?? null) || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                return null;
            }

            if ($currency === 'INR') {
                return [];
            }

            $prices[$packageId] = [
                'amount' => $preview['total_price'],
                'currency' => $currency,
                'decimals' => match (true) {
                    in_array($currency, self::NO_DECIMALS, true) => 0,
                    in_array($currency, self::THREE_DECIMALS, true) => 3,
                    default => 2,
                },
            ];
        }

        return $prices;
    }

    /**
     * @return array<int, array{amount: int, currency: string, decimals: int}>|null null if missing or expired
     */
    private static function readCache(string $file): ?array
    {
        $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

        if (!is_array($data) || (int) ($data['expires'] ?? 0) < time() || !is_array($data['prices'] ?? null)) {
            return null;
        }

        return $data['prices'];
    }
}
