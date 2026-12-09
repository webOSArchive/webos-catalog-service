<?php
/**
 * ReviewRepository - community ratings & reviews written from devices.
 *
 * One review per (app, account): submit() inserts or revises it. Reads and the
 * aggregate only count rows with status = 'visible' and is_inappropriate = 0, so
 * future moderation (status / is_inappropriate) takes effect without code
 * changes here. Rescued HP/Palm rows (is_historical = 1) count like any other.
 *
 * Aggregates: recompute() sets apps.review_count and apps.review_avg. With no
 * reviews review_avg is NULL and clients fall back to the curator rating
 * (app_metadata.star_rating), which is never overwritten.
 */
require_once __DIR__ . '/Database.php';

class ReviewRepository {
    const MAX_COMMENT_CHARS = 2000;

    private $db;

    public function __construct() {
        $this->db = Database::getInstance()->getConnection();
    }

    /** Minimal app row (id, post_shutdown) or null if the app doesn't exist. */
    public function findApp($appId) {
        $stmt = $this->db->prepare("SELECT id, post_shutdown FROM apps WHERE id = ?");
        $stmt->execute([(int)$appId]);
        return $stmt->fetch() ?: null;
    }

    /** The account's own review of an app, or null. Includes hidden ones so the
     *  author still sees (and can replace or delete) their own. */
    public function getByAccount($appId, $accountId) {
        $stmt = $this->db->prepare(
            "SELECT id, score, comments, creator, is_anonymous, created, updated
               FROM app_reviews WHERE app_id = ? AND author_account_id = ?"
        );
        $stmt->execute([(int)$appId, (int)$accountId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Insert or revise the account's review.
     *
     * @param string $nameStyle 'full' | 'initial' | 'anonymous'
     * @return array the stored review row
     */
    public function submit($appId, array $account, $score, $comment, $nameStyle, $deviceId, $locale) {
        $anonymous = ($nameStyle === 'anonymous');
        $creator   = $anonymous ? '' : self::creatorName($account, $nameStyle);

        $stmt = $this->db->prepare(
            "INSERT INTO app_reviews
                (app_id, author_account_id, creator, comments, score, locale,
                 is_anonymous, is_historical, status, device_id, created, updated)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, 'visible', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
                creator = VALUES(creator), comments = VALUES(comments),
                score = VALUES(score), locale = VALUES(locale),
                is_anonymous = VALUES(is_anonymous), device_id = VALUES(device_id),
                updated = UTC_TIMESTAMP()"
        );
        $stmt->execute([
            (int)$appId, (int)$account['id'], $creator, $comment, (int)$score,
            $locale, $anonymous ? 1 : 0, $deviceId,
        ]);
        $this->recompute($appId);
        return $this->getByAccount($appId, $account['id']);
    }

    /** All of an account's reviews, newest first, with the app's title. */
    public function listByAccount($accountId) {
        $stmt = $this->db->prepare(
            "SELECT r.id, r.app_id, a.title, r.score, r.comments, r.creator, r.is_anonymous,
                    r.status, r.created, r.updated
               FROM app_reviews r JOIN apps a ON a.id = r.app_id
              WHERE r.author_account_id = ?
              ORDER BY COALESCE(r.updated, r.created) DESC"
        );
        $stmt->execute([(int)$accountId]);
        return $stmt->fetchAll();
    }

    /** Delete one of the account's own reviews by id (never another account's). */
    public function deleteOwnById($reviewId, $accountId) {
        $find = $this->db->prepare("SELECT app_id FROM app_reviews WHERE id = ? AND author_account_id = ?");
        $find->execute([(int)$reviewId, (int)$accountId]);
        $appId = $find->fetchColumn();
        if ($appId === false) {
            return false;
        }
        $del = $this->db->prepare("DELETE FROM app_reviews WHERE id = ? AND author_account_id = ?");
        $del->execute([(int)$reviewId, (int)$accountId]);
        $this->recompute((int)$appId);
        return true;
    }

    /** Remove the account's own review. True if one was deleted. */
    public function deleteByAccount($appId, $accountId) {
        $stmt = $this->db->prepare("DELETE FROM app_reviews WHERE app_id = ? AND author_account_id = ?");
        $stmt->execute([(int)$appId, (int)$accountId]);
        $deleted = $stmt->rowCount() > 0;
        if ($deleted) {
            $this->recompute($appId);
        }
        return $deleted;
    }

    /** Refresh apps.review_count / review_avg from the visible rows. */
    public function recompute($appId) {
        $stmt = $this->db->prepare(
            "UPDATE apps a
                LEFT JOIN (
                    SELECT app_id, COUNT(*) AS n, ROUND(AVG(score), 2) AS avg_score
                      FROM app_reviews
                     WHERE app_id = ? AND status = 'visible' AND is_inappropriate = 0
                       AND score BETWEEN 1 AND 5
                     GROUP BY app_id
                ) r ON r.app_id = a.id
                SET a.review_count = COALESCE(r.n, 0), a.review_avg = r.avg_score
              WHERE a.id = ?"
        );
        $stmt->execute([(int)$appId, (int)$appId]);
    }

    /** "Jane Doe" / "Jane D" from the account's display name (username fallback). */
    public static function creatorName(array $account, $nameStyle) {
        $name = trim((string)($account['display_name'] ?? ''));
        if ($name === '') {
            $name = (string)($account['username'] ?? '');
            // Usernames start as the email address; never publish that.
            if (strpos($name, '@') !== false) {
                $name = substr($name, 0, strpos($name, '@'));
            }
        }
        $name = mb_substr(trim($name), 0, 60);
        if ($nameStyle === 'initial') {
            $parts = preg_split('/\s+/', $name, -1, PREG_SPLIT_NO_EMPTY);
            if (count($parts) > 1) {
                return $parts[0] . ' ' . mb_substr(end($parts), 0, 1);
            }
        }
        return $name;
    }
}
