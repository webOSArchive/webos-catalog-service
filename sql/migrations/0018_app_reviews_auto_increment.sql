-- ============================================================================
-- 0018_app_reviews_auto_increment.sql  —  app_reviews.id must auto-increment
-- ----------------------------------------------------------------------------
-- The rescued HP/Palm reviews kept HP's own ids, so app_reviews.id was created
-- as a plain INT UNSIGNED NOT NULL with no default. New reviews (0017,
-- ReviewRepository::submit) insert without an id and failed with
-- "1364 Field 'id' doesn't have a default value". AUTO_INCREMENT continues from
-- the highest existing id, so no rescued id is touched or reused.
--
-- Idempotent: re-running just re-applies the same definition.
--
-- Apply:  sudo mysql webos_catalog < sql/migrations/0018_app_reviews_auto_increment.sql
-- ============================================================================

ALTER TABLE app_reviews MODIFY id INT UNSIGNED NOT NULL AUTO_INCREMENT;
