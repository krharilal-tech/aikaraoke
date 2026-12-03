-- AI Karaoke Maker — email verification for password sign-ups
-- Run manually against an already-installed database with:
--   mysql -u root -p aikaraoke < database/migrations/009_email_verification.sql
--
-- Defaults to verified (1): existing accounts, Google sign-ins (Google has
-- already confirmed the address) and the installer's admin all stay
-- verified. Only the public email sign-up form creates accounts with 0;
-- they get their free credit once they click the link emailed to them.

SET NAMES utf8mb4;

ALTER TABLE `users`
    ADD COLUMN `email_verified` TINYINT(1) NOT NULL DEFAULT 1 AFTER `email`;
