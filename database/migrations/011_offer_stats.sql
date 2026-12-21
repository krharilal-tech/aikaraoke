-- AI Karaoke Maker — how often the credit packs are seen, and from where
-- Run manually against an already-installed database with:
--   mysql -u root -p aikaraoke < database/migrations/011_offer_stats.sql
--
-- Daily totals only, no user or IP. Until this is run the site works as
-- normal and simply doesn't count (App\Models\OfferStat).

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `offer_stats` (
    `day` DATE NOT NULL,
    `source` VARCHAR(20) NOT NULL,
    `views` INT UNSIGNED NOT NULL DEFAULT 0,
    `clicks` INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`day`, `source`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
