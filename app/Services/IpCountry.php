<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Logger;
use GeoIp2\Database\Reader;
use GeoIp2\Exception\AddressNotFoundException;
use Throwable;

/**
 * ISO country code for an IP address, read from the DB-IP "IP to Country
 * Lite" database on disk (storage/geoip/dbip-country-lite.mmdb, refreshed
 * by bin/update-geoip.php). Nothing is sent to an outside service.
 *
 * The data is CC BY 4.0: "IP Geolocation by DB-IP" (https://db-ip.com).
 */
final class IpCountry
{
    public const DATABASE_FILE = 'geoip/dbip-country-lite.mmdb';

    private static ?Reader $reader = null;

    public static function databasePath(): string
    {
        return Config::get('paths.storage') . '/' . self::DATABASE_FILE;
    }

    /**
     * Null for private/local addresses, addresses the database doesn't
     * know, or when the database file is missing — signup never fails
     * because of this.
     */
    public static function lookup(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return null;
        }

        try {
            $reader = self::reader();

            if ($reader === null) {
                return null;
            }

            $country = (string) $reader->country($ip)->country->isoCode;
        } catch (AddressNotFoundException) {
            return null;
        } catch (Throwable $e) {
            Logger::error('IP country lookup failed', ['error' => $e->getMessage()]);

            return null;
        }

        return preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : null;
    }

    private static function reader(): ?Reader
    {
        if (self::$reader === null) {
            $path = self::databasePath();

            if (!is_file($path)) {
                Logger::warning('IP country database missing; run php bin/update-geoip.php', ['path' => $path]);

                return null;
            }

            self::$reader = new Reader($path);
        }

        return self::$reader;
    }
}
