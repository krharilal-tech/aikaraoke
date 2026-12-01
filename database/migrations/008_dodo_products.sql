-- AI Karaoke Maker — which Dodo Payments product each credit pack sells as
-- Run manually against an already-installed database with:
--   mysql -u root -p aikaraoke < database/migrations/008_dodo_products.sql
--
-- Filled in on Admin -> Packages (the "pdt_..." id from Dodo's Products
-- page). Test-mode and live-mode products have different ids, so this is
-- changed when switching Dodo from test to live. A pack without one can't
-- be bought.

SET NAMES utf8mb4;

ALTER TABLE `packages`
    ADD COLUMN `dodo_product_id` VARCHAR(64) NULL AFTER `price_inr`;
