<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Logger;
use App\Core\Model;
use App\Services\IpCountry;
use Throwable;

final class User extends Model
{
    protected static string $table = 'users';

    public static function findByEmail(string $email): ?array
    {
        return static::firstWhere(['email' => strtolower(trim($email))]);
    }

    public static function findByGoogleId(string $googleId): ?array
    {
        return static::firstWhere(['google_id' => $googleId]);
    }

    public static function verifyPassword(array $user, string $password): bool
    {
        // Google-only accounts have no password_hash — nothing can verify
        // against it, so treat every attempt as a mismatch rather than
        // passing null into password_verify() (which itself returns false,
        // but relying on that implicitly instead of stating it is a trap
        // for the next person who touches this).
        if ($user['password_hash'] === null) {
            return false;
        }

        return password_verify($password, $user['password_hash']);
    }

    /**
     * $emailVerified false is for the public sign-up form only: the account
     * gets its free credit once the emailed link is clicked. Left out of the
     * insert otherwise, so the installer works on a database without the
     * column (it defaults to verified).
     */
    public static function createUser(
        string $email,
        string $password,
        string $role = 'admin',
        ?string $name = null,
        bool $emailVerified = true
    ): string {
        $data = [
            'email' => strtolower(trim($email)),
            'name' => $name,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => $role,
        ];

        if (!$emailVerified) {
            $data['email_verified'] = 0;
        }

        return static::create($data);
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function emailIsVerified(array $user): bool
    {
        return (int) ($user['email_verified'] ?? 1) === 1;
    }

    /**
     * Marks the email verified. Returns whether this call did it, so the
     * free credit that comes with verifying is granted only once.
     */
    public static function markEmailVerified(int $userId): bool
    {
        return static::db()->execute(
            'UPDATE `users` SET `email_verified` = 1 WHERE `id` = ? AND `email_verified` = 0',
            [$userId]
        ) > 0;
    }

    /**
     * Google-authenticated accounts have no password — sign-in happens
     * entirely through Google, so there's nothing for a local password to
     * protect (and nothing more secure than blocking that path than simply
     * not having a hash to check at all).
     */
    public static function createGoogleUser(string $email, string $googleId, ?string $name): string
    {
        return static::create([
            'email' => strtolower(trim($email)),
            'name' => $name,
            'google_id' => $googleId,
            'role' => 'user',
        ]);
    }

    /**
     * Stores the IP a new account signed up from and the country it maps to
     * (App\Services\IpCountry), for the admin user list. Never lets signup
     * fail: if migration 010 hasn't been run yet the account is still made,
     * just without these.
     */
    public static function recordSignupLocation(int $userId, string $ip): void
    {
        try {
            static::update($userId, [
                'signup_ip' => $ip,
                'signup_country' => IpCountry::lookup($ip),
            ]);
        } catch (Throwable $e) {
            Logger::error('Could not record signup location', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }
    }

    public static function linkGoogleId(int $userId, string $googleId): void
    {
        static::update($userId, ['google_id' => $googleId]);
    }

    /**
     * Blocks or unblocks an account. A blocked user can't log in and has
     * any live session torn down on their next request
     * (App\Core\Auth::enforceNotBlocked()). Nothing is deleted, so the row
     * — and its credit ledger and jobs — stays intact for the audit trail.
     */
    public static function setBlocked(int $userId, bool $blocked, ?string $reason = null): void
    {
        static::update($userId, [
            'status' => $blocked ? 'blocked' : 'active',
            'blocked_at' => $blocked ? gmdate('Y-m-d H:i:s') : null,
            'blocked_reason' => $blocked ? $reason : null,
        ]);
    }

    /**
     * Every user plus their current credit balance in one query, for the
     * admin user list — an N+1 of Credit::balance() per row would work but
     * doesn't need to when this is one join.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function allWithBalance(): array
    {
        return static::db()->fetchAll(
            'SELECT u.*, COALESCE(SUM(c.delta), 0) AS balance
             FROM `users` u
             LEFT JOIN `credits` c ON c.user_id = u.id
             GROUP BY u.id
             ORDER BY u.created_at DESC'
        );
    }
}
