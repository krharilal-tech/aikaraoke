<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;
use RuntimeException;

/**
 * "Confirm your email" links for password sign-ups, so only someone who
 * can read the inbox gets the free credit. The link carries no stored
 * token: it's signed (HMAC) over the user id, email and expiry with the
 * app's secret, so changing any part of it, or the account's email,
 * invalidates it.
 */
final class EmailVerification
{
    private const VALID_FOR_SECONDS = 3 * 24 * 3600;

    /**
     * @param array<string, mixed> $user a users row
     */
    public static function link(array $user): string
    {
        $expires = time() + self::VALID_FOR_SECONDS;

        return base_url('verify-email') . '?' . http_build_query([
            'u' => (int) $user['id'],
            'x' => $expires,
            's' => self::signature((int) $user['id'], (string) $user['email'], $expires),
        ]);
    }

    /**
     * @param array<string, mixed> $user a users row
     */
    public static function linkIsValid(array $user, int $expires, string $signature): bool
    {
        if ($expires < time()) {
            return false;
        }

        return hash_equals(self::signature((int) $user['id'], (string) $user['email'], $expires), $signature);
    }

    public static function linkHasExpired(int $expires): bool
    {
        return $expires < time();
    }

    /**
     * @param array<string, mixed> $user a users row
     */
    public static function send(array $user): bool
    {
        try {
            $link = self::link($user);
        } catch (RuntimeException $e) {
            Logger::error('Email verification link could not be made', ['error' => $e->getMessage()]);

            return false;
        }

        $name = trim((string) ($user['name'] ?? '')) !== '' ? (string) $user['name'] : 'there';

        $body = '<p>Hi ' . e($name) . ',</p>'
            . '<p>Thanks for signing up to KaraokAI. Please confirm your email address to get your free karaoke video:</p>'
            . '<p><a href="' . e($link) . '" style="display:inline-block;padding:12px 22px;border-radius:10px;'
            . 'background:#f2650c;color:#ffffff;text-decoration:none;font-weight:600;">Confirm my email</a></p>'
            . '<p style="color:#666;font-size:13px;">Or open this link: ' . e($link) . '</p>'
            . '<p style="color:#666;font-size:13px;">The link works for 3 days. If you didn\'t sign up, you can ignore this email.</p>';

        return (new Mailer())->send((string) $user['email'], $name, 'Confirm your email for KaraokAI', $body);
    }

    private static function signature(int $userId, string $email, int $expires): string
    {
        $key = (string) config('app.key', '');

        if ($key === '') {
            // A server set up before APP_KEY existed: fall back to the other
            // long random secret it always has.
            $key = (string) env('WORKER_API_SECRET', '');
        }

        if ($key === '') {
            throw new RuntimeException('APP_KEY is not set, so verification links cannot be signed.');
        }

        $data = 'verify-email|' . $userId . '|' . strtolower($email) . '|' . $expires;

        return rtrim(strtr(base64_encode(hash_hmac('sha256', $data, $key, true)), '+/', '-_'), '=');
    }
}
