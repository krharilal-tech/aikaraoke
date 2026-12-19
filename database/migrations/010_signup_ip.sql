-- AI Karaoke Maker — remember where each account signed up from
-- Run manually against an already-installed database with:
--   mysql -u root -p aikaraoke < database/migrations/010_signup_ip.sql
--
-- Both stay NULL for accounts created before this migration (their IP was
-- never stored), and signup_country stays NULL when the IP is local or
-- unknown to the DB-IP database (App\Services\IpCountry).

SET NAMES utf8mb4;

ALTER TABLE `users`
    ADD COLUMN `signup_ip` VARCHAR(45) NULL,
    ADD COLUMN `signup_country` CHAR(2) NULL;
