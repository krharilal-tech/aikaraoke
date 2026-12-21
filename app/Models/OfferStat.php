<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Model;
use Throwable;

/**
 * Daily totals of how often the credit packs were seen and Buy Now was
 * clicked, by where the visitor came from. Counting must never get in a
 * customer's way, so every failure (including the table not existing yet)
 * is swallowed.
 */
final class OfferStat extends Model
{
    protected static string $table = 'offer_stats';

    /** The "from" values links to /pricing carry => how the admin reads them. */
    public const SOURCES = [
        'video' => 'Under a finished video',
        'email' => '"Your video is ready" email',
        'videos' => 'My Videos page',
        'credits' => 'Credits badge in the menu',
        'limit' => 'Tried to make a song with no credits',
        'other' => 'Pricing page: menu, search or direct',
    ];

    public static function source(mixed $from): string
    {
        return is_string($from) && isset(self::SOURCES[$from]) ? $from : 'other';
    }

    public static function recordView(string $source): void
    {
        self::add($source, 1, 0);
    }

    public static function recordClick(string $source): void
    {
        self::add($source, 0, 1);
    }

    /**
     * Totals per source for the last $days days, or null if they can't be read
     * (migration 011 hasn't been run).
     *
     * @return array<string, array{views: int, clicks: int}>|null
     */
    public static function totals(int $days): ?array
    {
        try {
            $rows = static::db()->fetchAll(
                'SELECT `source`, SUM(`views`) AS views, SUM(`clicks`) AS clicks
                 FROM `offer_stats`
                 WHERE `day` > DATE_SUB(UTC_DATE(), INTERVAL ' . max(1, $days) . ' DAY)
                 GROUP BY `source`'
            );
        } catch (Throwable) {
            return null;
        }

        $totals = array_fill_keys(array_keys(self::SOURCES), ['views' => 0, 'clicks' => 0]);

        foreach ($rows as $row) {
            $totals[(string) $row['source']] = ['views' => (int) $row['views'], 'clicks' => (int) $row['clicks']];
        }

        return $totals;
    }

    private static function add(string $source, int $views, int $clicks): void
    {
        try {
            static::db()->execute(
                'INSERT INTO `offer_stats` (`day`, `source`, `views`, `clicks`) VALUES (UTC_DATE(), ?, ?, ?)
                 ON DUPLICATE KEY UPDATE `views` = `views` + ?, `clicks` = `clicks` + ?',
                [self::source($source), $views, $clicks, $views, $clicks]
            );
        } catch (Throwable) {
            // Not counted; nothing else depends on it.
        }
    }
}
