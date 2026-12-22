<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\Logger;
use App\Models\Credit;
use App\Models\User;

/**
 * The free karaoke every new account gets, and the limits that stop one
 * person collecting it again and again with new accounts:
 *
 *  - at most MAX_PER_ADDRESS accounts per signup IP address per WINDOW_DAYS
 *    get it (not 1: in India many mobile users share one address), and
 *  - not in a browser that has already had one (BROWSER_COOKIE).
 *
 * Videos made with it carry a small watermark (watermarkFor()).
 */
final class FreeCredit
{
    public const MAX_PER_ADDRESS = 2;
    public const WINDOW_DAYS = 7;
    public const BROWSER_COOKIE = 'ak_free';
    public const WATERMARK = 'Made with KaraokAI.in';

    private const CREDITS = 1;

    public const WITHHELD_MESSAGE = 'This network or browser has already had its free karaoke videos recently, '
        . 'so no free credit was added to this account. You can still buy a pack on the Pricing page.';

    /**
     * Gives the account its free credit unless a limit applies. Returns
     * whether it was given.
     */
    public static function grant(int $userId, string $ip): bool
    {
        $user = User::find($userId);
        $address = (string) ($user['signup_ip'] ?? '') !== '' ? (string) $user['signup_ip'] : $ip;
        $reason = self::reasonToWithhold($userId, $address);

        if ($reason !== null) {
            Logger::info('Free credit withheld', ['user_id' => $userId, 'reason' => $reason]);

            return false;
        }

        Credit::grant($userId, self::CREDITS, Credit::REASON_SIGNUP_BONUS);
        self::markBrowser();

        return true;
    }

    /**
     * On sign-in: a browser that's been used by an account that had a free
     * credit is marked too, so accounts made before this marker existed
     * count as well.
     */
    public static function markBrowserIfUsed(int $userId): void
    {
        if (!isset($_COOKIE[self::BROWSER_COOKIE]) && Credit::count(['user_id' => $userId, 'reason' => Credit::REASON_SIGNUP_BONUS]) > 0) {
            self::markBrowser();
        }
    }

    /** The text to put on this user's next video, or "" for none. */
    public static function watermarkFor(?int $userId): string
    {
        return $userId !== null && !Credit::hasPaidCredits($userId) ? self::WATERMARK : '';
    }

    /**
     * How many other accounts from this address had a free credit lately,
     * for the admin note on a withheld credit.
     */
    private static function reasonToWithhold(int $userId, string $address): ?string
    {
        if (isset($_COOKIE[self::BROWSER_COOKIE])) {
            return 'this browser already had a free credit';
        }

        if ($address === '') {
            return null;
        }

        $row = Database::instance()->fetchOne(
            'SELECT COUNT(DISTINCT u.`id`) AS n
             FROM `users` u
             JOIN `credits` c ON c.`user_id` = u.`id` AND c.`reason` = ?
             WHERE u.`signup_ip` = ? AND u.`id` <> ?
               AND c.`created_at` >= (NOW() - INTERVAL ' . self::WINDOW_DAYS . ' DAY)',
            [Credit::REASON_SIGNUP_BONUS, $address, $userId]
        );
        $others = (int) ($row['n'] ?? 0);

        return $others >= self::MAX_PER_ADDRESS
            ? $others . ' other accounts from this address had one in the last ' . self::WINDOW_DAYS . ' days'
            : null;
    }

    private static function markBrowser(): void
    {
        if (headers_sent()) {
            return;
        }

        setcookie(self::BROWSER_COOKIE, '1', [
            'expires' => time() + 365 * 86400,
            'path' => '/',
            'secure' => str_starts_with((string) Config::get('app.url', ''), 'https://'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[self::BROWSER_COOKIE] = '1';
    }
}
