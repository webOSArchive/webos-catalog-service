-- ============================================================================
-- 0017_community_reviews.sql  —  Re-enable ratings & reviews (TouchPad client)
-- ----------------------------------------------------------------------------
-- Signed-in webOS Community Accounts can rate/review any app from a device.
--
--   1. app_reviews gains:
--        is_historical  1 = a rescued HP/Palm review (every row that exists when
--                       this migration first runs); new rows default to 0. Lets
--                       the two populations be separated later if ever needed.
--        status         visible | pending | hidden. Read endpoints show only
--                       'visible'. No moderation UI yet; the columns exist so
--                       one can be added without another migration.
--        moderated_by_account_id / moderated_at / moderation_note
--        report_count   for a future "report this review" feature
--        device_id      nduid the review was posted from (abuse tracing)
--        updated        last edit time (a user may revise their own review)
--      plus UNIQUE (app_id, author_account_id): one review per account per app.
--      Rescued rows have author_account_id NULL, which a UNIQUE key allows many
--      of; a deleted account's reviews go back to NULL ("Former member").
--
--   2. apps.review_avg: the community average, maintained on every write by
--      ReviewRepository. NULL = no reviews, in which case clients fall back to
--      the curator rating (app_metadata.star_rating). The curator rating is
--      therefore never overwritten.
--
--   3. Post-Shutdown (community-made) apps had placeholder star_rating values,
--      an early sorting idea. They are cleared so those apps start unrated.
--      The old values are copied to app_star_rating_backup_0017 first, so the
--      reset can be undone:
--        UPDATE app_metadata m JOIN app_star_rating_backup_0017 b
--          ON b.app_id = m.app_id SET m.star_rating = b.star_rating;
--      Legacy apps keep their curator rating as the starting point.
--
-- Idempotent: safe to run twice. NOTE: apps.review_count is NOT recomputed here
-- (it may include reviews not present as rows). It is recomputed per app on
-- that app's first new write. Check for drift before launch with:
--   SELECT a.id, a.review_count, COUNT(r.id) rows_
--     FROM apps a LEFT JOIN app_reviews r ON r.app_id = a.id
--      AND r.is_inappropriate = 0 AND r.score BETWEEN 1 AND 5
--    GROUP BY a.id HAVING a.review_count <> rows_;
--
-- Target: MariaDB 10.2+.   BACK UP THE DATABASE FIRST (step 3 is destructive;
-- the backup table covers star_rating only).
--
-- Apply:  mysql -u <user> -p <db> < sql/migrations/0017_community_reviews.sql
-- ============================================================================

SET NAMES utf8mb4;

-- 1. app_reviews ------------------------------------------------------------
-- is_historical is added with DEFAULT 1 so every pre-existing row is marked
-- historical, then the default is flipped to 0 for new rows. Re-running skips
-- the ADD (IF NOT EXISTS) so it never re-marks new reviews as historical.
ALTER TABLE app_reviews
  ADD COLUMN IF NOT EXISTS is_historical TINYINT(1) NOT NULL DEFAULT 1,
  ADD COLUMN IF NOT EXISTS status ENUM('visible','pending','hidden') NOT NULL DEFAULT 'visible',
  ADD COLUMN IF NOT EXISTS moderated_by_account_id BIGINT UNSIGNED NULL,
  ADD COLUMN IF NOT EXISTS moderated_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS moderation_note VARCHAR(255) NULL,
  ADD COLUMN IF NOT EXISTS report_count INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN IF NOT EXISTS device_id VARCHAR(128) NULL,
  ADD COLUMN IF NOT EXISTS updated DATETIME NULL;

ALTER TABLE app_reviews ALTER COLUMN is_historical SET DEFAULT 0;

ALTER TABLE app_reviews
  ADD UNIQUE INDEX IF NOT EXISTS uq_reviews_app_author (app_id, author_account_id),
  ADD INDEX IF NOT EXISTS idx_reviews_app_status (app_id, status, is_inappropriate);

-- 2. community average on apps ----------------------------------------------
ALTER TABLE apps
  ADD COLUMN IF NOT EXISTS review_avg DECIMAL(3,2) NULL DEFAULT NULL;

-- 3. reset placeholder ratings on Post-Shutdown apps -------------------------
CREATE TABLE IF NOT EXISTS app_star_rating_backup_0017 (
  app_id      INT UNSIGNED NOT NULL,
  star_rating TINYINT NULL,
  PRIMARY KEY (app_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO app_star_rating_backup_0017 (app_id, star_rating)
SELECT m.app_id, m.star_rating
  FROM app_metadata m
  JOIN apps a ON a.id = m.app_id
 WHERE a.post_shutdown = 1
   AND m.star_rating IS NOT NULL;

UPDATE app_metadata m
  JOIN apps a ON a.id = m.app_id
   SET m.star_rating = NULL
 WHERE a.post_shutdown = 1;
