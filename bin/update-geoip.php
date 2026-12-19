#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Downloads this month's DB-IP "IP to Country Lite" database into
 * storage/geoip/, used by App\Services\IpCountry to record each new
 * account's signup country. DB-IP publishes a new file at the start of
 * every month; run this once after deploying and then monthly via cron
 * (e.g. on the 3rd). The old file is kept if the download fails.
 *
 * Usage: php bin/update-geoip.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Services\IpCountry;
use GeoIp2\Database\Reader;

date_default_timezone_set('UTC');

$target = IpCountry::databasePath();
$dir = dirname($target);

if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
    fwrite(STDERR, "Cannot create {$dir}\n");
    exit(1);
}

// This month's file may not be up yet on the 1st, so fall back to last month's.
$months = [gmdate('Y-m'), gmdate('Y-m', strtotime('first day of last month'))];
$gzip = null;

foreach ($months as $month) {
    $url = "https://download.db-ip.com/free/dbip-country-lite-{$month}.mmdb.gz";
    $data = @file_get_contents($url);

    if ($data !== false && $data !== '') {
        echo "Downloaded {$url}\n";
        $gzip = $data;
        break;
    }

    echo "Not available: {$url}\n";
}

if ($gzip === null) {
    fwrite(STDERR, "Download failed; keeping the existing database.\n");
    exit(1);
}

$mmdb = gzdecode($gzip);
$tmp = $target . '.tmp';

if ($mmdb === false || file_put_contents($tmp, $mmdb) === false) {
    fwrite(STDERR, "Could not unpack the download; keeping the existing database.\n");
    exit(1);
}

try {
    // Make sure the file opens before it replaces the working one.
    (new Reader($tmp))->close();
} catch (Throwable $e) {
    @unlink($tmp);
    fwrite(STDERR, 'Downloaded file is not a valid database: ' . $e->getMessage() . "\n");
    exit(1);
}

if (!rename($tmp, $target)) {
    fwrite(STDERR, "Could not replace {$target}\n");
    exit(1);
}

echo "Saved {$target}\n";
