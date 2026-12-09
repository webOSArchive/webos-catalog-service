<?php
/**
 * App Repository - Database access for app catalog data
 *
 * Replaces JSON file loading with database queries while maintaining
 * backward compatibility with existing response formats.
 */
require_once __DIR__ . '/Database.php';

class AppRepository {
    private $db;

    public function __construct() {
        $this->db = Database::getInstance()->getConnection();
    }

    /**
     * SQL WHERE fragment that hides apps scheduled for the future.
     *
     * An app whose app_metadata.last_modified_time is later than the server's
     * current time is treated as not-yet-published and excluded from
     * client-facing browse/search results. Apps with no metadata row (NULL
     * last_modified_time) are always shown.
     *
     * Requires app_metadata to be joined with the given alias. The clause
     * contains one placeholder; bind publishCutoff() at that position.
     *
     * @param string $alias Table alias used for app_metadata in the query
     * @return string SQL fragment (no leading AND)
     */
    private function notFutureDatedClause($alias = 'm') {
        return "($alias.last_modified_time IS NULL OR $alias.last_modified_time <= ?)";
    }

    /**
     * Cutoff timestamp for notFutureDatedClause().
     *
     * Uses the PHP server clock so legacy clients (which can't be trusted to
     * know the date) never influence visibility. Formatted identically to how
     * MetadataRepository::upsert() writes last_modified_time, so the comparison
     * is timezone-consistent regardless of the MySQL session time_zone.
     *
     * @return string Current server time as 'Y-m-d H:i:s'
     */
    private function publishCutoff() {
        return date('Y-m-d H:i:s');
    }

    /**
     * SQL WHERE fragment that hides apps flagged web_suppressed. Only applied
     * when a caller explicitly asks for web-facing results ($webOnly = true);
     * the JSON API (WebService/*) always passes false (the default) so
     * webOS/LuneOS clients keep seeing these apps.
     *
     * Requires app_metadata to be joined with the given alias.
     *
     * @param string $alias Table alias used for app_metadata in the query
     * @return string SQL fragment (no leading AND)
     */
    private function notWebSuppressedClause($alias = 'm') {
        return "($alias.web_suppressed IS NULL OR $alias.web_suppressed = FALSE)";
    }

    /**
     * Load apps from database - replaces load_catalogs()
     *
     * @param array $statuses Which statuses to include ['active', 'missing', 'archived']
     * @param string $sort Sort order: 'recent' (default), 'alpha', or 'recommended'
     * @param bool $webOnly Exclude web_suppressed apps (web callers only; API always passes false)
     * @return array Apps in format matching original JSON structure
     */
    public function loadCatalog($statuses = ['active'], $sort = 'recent', $webOnly = false) {
        $placeholders = str_repeat('?,', count($statuses) - 1) . '?';
        $webFilter = $webOnly ? " AND {$this->notWebSuppressedClause()}" : "";

        // Determine sort order
        if ($sort === 'recommended') {
            $orderBy = 'a.recommendation_order DESC, a.title';
        } elseif ($sort === 'alpha') {
            $orderBy = 'a.title';
        } else {
            // Default: recent (by app's last_modified_time descending, NULLs last)
            $orderBy = 'm.last_modified_time IS NULL, m.last_modified_time DESC, a.title';
        }

        $sql = "
            SELECT
                a.id,
                a.title,
                a.author,
                a.summary,
                a.app_icon AS appIcon,
                a.app_icon_big AS appIconBig,
                c.name AS category,
                a.vendor_id AS vendorId,
                a.pixi AS Pixi,
                a.pre AS `Pre`,
                a.pre2 AS Pre2,
                a.pre3 AS Pre3,
                a.veer AS Veer,
                a.touchpad AS TouchPad,
                a.touchpad_exclusive,
                a.luneos AS LuneOS,
                a.adult AS Adult,
                a.recommendation_order AS recommendationOrder,
                a.in_revisionist_history AS inRevisionistHistory,
                a.in_curators_choice AS inCuratorsChoice,
                a.status,
                COALESCE(a.review_avg, m.star_rating) AS starRating,
                a.review_count AS reviewCount,
                m.dock_mode AS dockMode,
                m.universal_search AS universalSearch,
                m.connectors AS connectors
            FROM apps a
            LEFT JOIN categories c ON a.category_id = c.id
            LEFT JOIN app_metadata m ON a.id = m.app_id
            WHERE a.status IN ($placeholders)
              AND {$this->notFutureDatedClause()}
              $webFilter
            ORDER BY $orderBy
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute(array_merge($statuses, [$this->publishCutoff()]));

        // Convert boolean fields from int to bool for JSON compatibility
        $results = [];
        while ($row = $stmt->fetch()) {
            $row['Pixi'] = (bool)$row['Pixi'];
            $row['Pre'] = (bool)$row['Pre'];
            $row['Pre2'] = (bool)$row['Pre2'];
            $row['Pre3'] = (bool)$row['Pre3'];
            $row['Veer'] = (bool)$row['Veer'];
            $row['TouchPad'] = (bool)$row['TouchPad'];
            $row['touchpad_exclusive'] = (bool)$row['touchpad_exclusive'];
            $row['LuneOS'] = (bool)$row['LuneOS'];
            $row['Adult'] = (bool)$row['Adult'];
            $row['inRevisionistHistory'] = (bool)$row['inRevisionistHistory'];
            $row['inCuratorsChoice'] = (bool)$row['inCuratorsChoice'];
            // Feature flags for the "Find More…" searches (getMuseumMaster.php?provides=).
            // connectors is stored normalised (see MetadataRepository::normalizeConnectors).
            $row['dockMode'] = (bool)$row['dockMode'];
            $row['universalSearch'] = (bool)$row['universalSearch'];
            $row['connectors'] = ($row['connectors'] ?? '') === '' ? [] : explode(',', $row['connectors']);
            $row['id'] = (int)$row['id'];
            $results[] = $row;
        }

        return $results;
    }

    /**
     * Search apps by title/id - replaces search_apps()
     *
     * @param string $searchStr Search term
     * @param bool $adult Whether to include adult content
     * @param array $statuses Which statuses to search
     * @param bool $webOnly Exclude web_suppressed apps (web callers only; API always passes false)
     * @return array Matching apps
     */
    public function searchApps($searchStr, $adult = false, $statuses = ['active'], $webOnly = false) {
        $searchStr = $this->sanitizeSearch($searchStr);
        if (empty($searchStr)) {
            return [];
        }
        // Alphanumeric-only form of the query (no spaces or punctuation) so a
        // title with punctuation (e.g. "Blue Defense: Second Wave!") still
        // matches when the query has been stripped to "bluedefensesecondwave".
        $normStr = preg_replace('/[^a-z0-9]/', '', $searchStr);

        $statusPlaceholders = str_repeat('?,', count($statuses) - 1) . '?';

        // Try exact ID match first
        $sql = "
            SELECT
                a.id,
                a.title,
                a.author,
                a.summary,
                a.app_icon AS appIcon,
                a.app_icon_big AS appIconBig,
                c.name AS category,
                a.vendor_id AS vendorId,
                a.pixi AS Pixi,
                a.pre AS `Pre`,
                a.pre2 AS Pre2,
                a.pre3 AS Pre3,
                a.veer AS Veer,
                a.touchpad AS TouchPad,
                a.touchpad_exclusive,
                a.luneos AS LuneOS,
                a.adult AS Adult
            FROM apps a
            LEFT JOIN categories c ON a.category_id = c.id
            LEFT JOIN app_metadata m ON a.id = m.app_id
            WHERE a.status IN ($statusPlaceholders)
        ";

        $params = $statuses;

        // Build search conditions. Matches title (exact / partial /
        // alphanumeric-only so punctuation in a title doesn't block the
        // match), exact ID, author, the short summary, and the full
        // description (app_metadata.description via join m).
        $sql .= " AND (
            LOWER(a.title) = LOWER(?)
            OR a.id = ?
            OR LOWER(a.title) LIKE LOWER(?)
            OR {$this->alnumOnly('a.title')} LIKE ?
            OR LOWER(a.author) LIKE LOWER(?)
            OR LOWER(a.summary) LIKE LOWER(?)
            OR LOWER(m.description) LIKE LOWER(?)
        )";

        $params[] = $searchStr;
        $params[] = is_numeric($searchStr) ? (int)$searchStr : 0;
        $params[] = "%{$searchStr}%"; // title partial
        $params[] = "%{$normStr}%";   // title, alphanumeric-only
        $params[] = "%{$searchStr}%"; // author
        $params[] = "%{$searchStr}%"; // summary
        $params[] = "%{$searchStr}%"; // description

        // Hide apps scheduled for the future (server clock)
        $sql .= " AND " . $this->notFutureDatedClause();
        $params[] = $this->publishCutoff();

        if ($webOnly) {
            $sql .= " AND " . $this->notWebSuppressedClause();
        }

        if (!$adult) {
            $sql .= " AND a.adult = FALSE";
        }

        // Order by relevance: exact title, then ID, then a title match, then
        // an alphanumeric-only title match, then author, then everything else.
        $sql .= " ORDER BY
            CASE
                WHEN LOWER(a.title) = LOWER(?) THEN 1
                WHEN a.id = ? THEN 2
                WHEN LOWER(a.title) LIKE LOWER(?) THEN 3
                WHEN {$this->alnumOnly('a.title')} LIKE ? THEN 4
                WHEN LOWER(a.author) LIKE LOWER(?) THEN 5
                ELSE 6
            END,
            a.title";

        $params[] = $searchStr;
        $params[] = is_numeric($searchStr) ? (int)$searchStr : 0;
        $params[] = "%{$searchStr}%"; // title match rank
        $params[] = "%{$normStr}%";   // alphanumeric-only title match rank
        $params[] = "%{$searchStr}%"; // author match rank

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $this->formatResults($stmt->fetchAll());
    }

    /**
     * Search by author - replaces search_apps_by_author()
     *
     * @param string $authorStr Author name to search
     * @param bool $adult Whether to include adult content
     * @param array $statuses Which statuses to search
     * @param string $sort Sort order: 'alpha' (default) or 'recent'
     * @param bool $webOnly Exclude web_suppressed apps (web callers only; API always passes false)
     * @return array Matching apps
     */
    public function searchByAuthor($authorStr, $adult = false, $statuses = ['active'], $sort = 'alpha', $webOnly = false) {
        $authorStr = $this->sanitizeSearch($authorStr);
        if (empty($authorStr)) {
            return [];
        }

        $statusPlaceholders = str_repeat('?,', count($statuses) - 1) . '?';
        $webFilter = $webOnly ? " AND {$this->notWebSuppressedClause()}" : "";

        $sql = "
            SELECT
                a.id,
                a.title,
                a.author,
                a.summary,
                a.app_icon AS appIcon,
                a.app_icon_big AS appIconBig,
                c.name AS category,
                a.vendor_id AS vendorId,
                a.pixi AS Pixi,
                a.pre AS `Pre`,
                a.pre2 AS Pre2,
                a.pre3 AS Pre3,
                a.veer AS Veer,
                a.touchpad AS TouchPad,
                a.touchpad_exclusive,
                a.luneos AS LuneOS,
                a.adult AS Adult
            FROM apps a
            LEFT JOIN categories c ON a.category_id = c.id
            LEFT JOIN app_metadata m ON a.id = m.app_id
            WHERE a.status IN ($statusPlaceholders)
              AND (
                  LOWER(a.author) = LOWER(?)
                  OR LOWER(a.author) LIKE LOWER(?)
                  OR LOWER(REPLACE(a.author, ' ', '')) = LOWER(?)
                  OR LOWER(REPLACE(a.author, ' ', '')) LIKE LOWER(?)
              )
              AND {$this->notFutureDatedClause()}
              $webFilter
        ";

        $params = array_merge($statuses, [
            $authorStr,
            "%{$authorStr}%",
            $authorStr,
            "%{$authorStr}%",
            $this->publishCutoff()
        ]);

        if (!$adult) {
            $sql .= " AND a.adult = FALSE";
        }

        // Sort order (default alpha; 'recent' mirrors filterByCategory)
        if ($sort === 'recent') {
            $sql .= " ORDER BY m.last_modified_time IS NULL, m.last_modified_time DESC, a.title";
        } else {
            $sql .= " ORDER BY a.title";
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $this->formatResults($stmt->fetchAll());
    }

    /**
     * Filter by category - replaces filter_apps_by_category()
     *
     * @param string $category Category name ('All' for no filter)
     * @param bool $adult Whether to include adult content
     * @param int $limit Max results (0 for unlimited)
     * @param array $statuses Which statuses to include
     * @param string $sort Sort order: 'recent' (default), 'alpha', or 'recommended'
     * @param bool $webOnly Exclude web_suppressed apps (web callers only; API always passes false)
     * @return array Filtered apps
     */
    public function filterByCategory($category, $adult = false, $limit = 0, $statuses = ['active'], $sort = 'recent', $webOnly = false) {
        $statusPlaceholders = str_repeat('?,', count($statuses) - 1) . '?';

        $sql = "
            SELECT
                a.id,
                a.title,
                a.author,
                a.summary,
                a.app_icon AS appIcon,
                a.app_icon_big AS appIconBig,
                c.name AS category,
                a.vendor_id AS vendorId,
                a.pixi AS Pixi,
                a.pre AS `Pre`,
                a.pre2 AS Pre2,
                a.pre3 AS Pre3,
                a.veer AS Veer,
                a.touchpad AS TouchPad,
                a.touchpad_exclusive,
                a.luneos AS LuneOS,
                a.adult AS Adult,
                a.recommendation_order AS recommendationOrder
            FROM apps a
            LEFT JOIN categories c ON a.category_id = c.id
            LEFT JOIN app_metadata m ON a.id = m.app_id
            WHERE a.status IN ($statusPlaceholders)
        ";

        $params = $statuses;

        // Handle virtual categories vs real categories
        if ($category === "Revisionist History") {
            $sql .= " AND a.in_revisionist_history = TRUE";
        } elseif ($category === "Curator's Choice") {
            $sql .= " AND a.in_curators_choice = TRUE";
        } elseif ($category !== 'All') {
            $sql .= " AND c.name = ?";
            $params[] = $category;
        }

        if (!$adult) {
            $sql .= " AND a.adult = FALSE";
        }

        // Hide apps scheduled for the future (server clock)
        $sql .= " AND " . $this->notFutureDatedClause();
        $params[] = $this->publishCutoff();

        if ($webOnly) {
            $sql .= " AND " . $this->notWebSuppressedClause();
        }

        // Determine sort order
        if ($sort === 'recommended') {
            $orderBy = 'a.recommendation_order DESC, a.title';
        } elseif ($sort === 'alpha') {
            $orderBy = 'a.title';
        } else {
            // Default: recent (by app's last_modified_time descending, NULLs last)
            $orderBy = 'm.last_modified_time IS NULL, m.last_modified_time DESC, a.title';
        }
        $sql .= " ORDER BY $orderBy";

        if ($limit > 0) {
            $sql .= " LIMIT " . (int)$limit;
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $this->formatResults($stmt->fetchAll());
    }

    /**
     * Get apps by vendor ID
     *
     * @param string $vendorId Vendor identifier
     * @param bool $adult Whether to include adult content
     * @param array $statuses Which statuses to include
     * @return array Apps by this vendor
     */
    public function getByVendorId($vendorId, $adult = false, $statuses = ['active']) {
        $statusPlaceholders = str_repeat('?,', count($statuses) - 1) . '?';

        $sql = "
            SELECT
                a.id,
                a.title,
                a.author,
                a.summary,
                a.app_icon AS appIcon,
                a.app_icon_big AS appIconBig,
                c.name AS category,
                a.vendor_id AS vendorId,
                a.pixi AS Pixi,
                a.pre AS `Pre`,
                a.pre2 AS Pre2,
                a.pre3 AS Pre3,
                a.veer AS Veer,
                a.touchpad AS TouchPad,
                a.touchpad_exclusive,
                a.luneos AS LuneOS,
                a.adult AS Adult
            FROM apps a
            LEFT JOIN categories c ON a.category_id = c.id
            WHERE a.status IN ($statusPlaceholders)
              AND a.vendor_id = ?
        ";

        $params = array_merge($statuses, [$vendorId]);

        if (!$adult) {
            $sql .= " AND a.adult = FALSE";
        }

        $sql .= " ORDER BY a.title";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $this->formatResults($stmt->fetchAll());
    }

    /**
     * Recent catalog activity for the public RSS feed (feed.php): the same
     * "recent" ordering as the web UI (app_metadata.last_modified_time desc),
     * limited, with the version fields the feed needs. Newly added apps and
     * updated apps both surface here because both get a fresh
     * last_modified_time.
     *
     * Apps without a last_modified_time are skipped (nothing to date them by).
     * Future-dated (scheduled) apps are excluded until they publish, as in
     * every other client-facing query.
     *
     * @param int $limit Max rows
     * @param bool $adult Include adult apps
     * @param bool $webOnly Exclude web_suppressed apps
     * @return array
     */
    public function getRecentChanges($limit = 50, $adult = false, $webOnly = true) {
        $limit = max(1, (int)$limit);
        $adultFilter = $adult ? "" : " AND a.adult = 0";
        $webFilter = $webOnly ? " AND {$this->notWebSuppressedClause()}" : "";

        $sql = "
            SELECT
                a.id,
                a.title,
                a.author,
                a.summary,
                a.app_icon AS appIcon,
                a.app_icon_big AS appIconBig,
                a.vendor_id AS vendorId,
                c.name AS category,
                a.adult AS Adult,
                a.post_shutdown AS postShutdown,
                m.public_application_id AS publicApplicationId,
                m.version,
                m.version_note AS versionNote,
                m.last_modified_time AS lastModifiedTime
            FROM apps a
            LEFT JOIN categories c ON a.category_id = c.id
            JOIN app_metadata m ON a.id = m.app_id
            WHERE a.status = 'active'
              AND m.last_modified_time IS NOT NULL
              AND {$this->notFutureDatedClause()}
              $adultFilter
              $webFilter
            ORDER BY m.last_modified_time DESC, a.title
            LIMIT $limit
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([$this->publishCutoff()]);

        $results = [];
        while ($row = $stmt->fetch()) {
            $row['id'] = (int)$row['id'];
            $row['Adult'] = (bool)$row['Adult'];
            $row['postShutdown'] = (bool)$row['postShutdown'];
            $results[] = $row;
        }
        return $results;
    }

    /**
     * Get single app by ID
     *
     * @param int $id App ID
     * @return array|null App data or null if not found
     */
    public function getById($id) {
        $sql = "
            SELECT
                a.*,
                c.name AS category
            FROM apps a
            LEFT JOIN categories c ON a.category_id = c.id
            WHERE a.id = ?
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([$id]);
        $result = $stmt->fetch();

        return $result ?: null;
    }

    /**
     * Public application IDs (package ids) of apps owned by an account. Used to
     * scope IPK uploads: a developer may only upload IPKs whose filename begins
     * with one of these package ids.
     *
     * @param int $accountId
     * @return string[]
     */
    public function getOwnedApplicationIds($accountId) {
        $stmt = $this->db->prepare("
            SELECT m.public_application_id
            FROM apps a
            JOIN app_metadata m ON a.id = m.app_id
            WHERE a.owner_account_id = ?
              AND m.public_application_id IS NOT NULL
              AND m.public_application_id <> ''
        ");
        $stmt->execute([(int)$accountId]);
        return array_map(function ($r) { return $r['public_application_id']; }, $stmt->fetchAll());
    }

    /**
     * Claim an unowned app for an account (Phase 3-lite: auto-granted).
     *
     * Atomically assigns ownership and records the claim + explanation in
     * app_claims for the audit trail / future approval flow. The WHERE guard
     * on owner_account_id closes the race where two accounts claim at once.
     *
     * @param int    $appId
     * @param int    $accountId
     * @param string $explanation Why the claimant should own this app
     * @return bool True if ownership was assigned; false if the app is already owned
     */
    public function claimApp($appId, $accountId, $explanation) {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare("
                UPDATE apps SET owner_account_id = ?
                WHERE id = ? AND owner_account_id IS NULL
            ");
            $stmt->execute([(int)$accountId, (int)$appId]);
            if ($stmt->rowCount() === 0) {
                $this->db->rollBack();
                return false;
            }
            $stmt = $this->db->prepare("
                INSERT INTO app_claims (app_id, account_id, explanation, status)
                VALUES (?, ?, ?, 'granted')
            ");
            $stmt->execute([(int)$appId, (int)$accountId, $explanation]);
            $this->db->commit();
            return true;
        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Update just the icon paths for an app (used by the image uploader). */
    public function updateIconPaths($id, $appIcon, $appIconBig) {
        $stmt = $this->db->prepare("UPDATE apps SET app_icon = ?, app_icon_big = ? WHERE id = ?");
        return $stmt->execute([$appIcon, $appIconBig, (int)$id]);
    }

    /**
     * Get apps by list of IDs
     *
     * @param array $ids Array of app IDs
     * @param bool $adult Whether to include adult content
     * @return array Apps matching the IDs
     */
    public function getByIds($ids, $adult = false) {
        if (empty($ids)) {
            return [];
        }

        $placeholders = str_repeat('?,', count($ids) - 1) . '?';

        $sql = "
            SELECT
                a.id,
                a.title,
                a.author,
                a.summary,
                a.app_icon AS appIcon,
                a.app_icon_big AS appIconBig,
                c.name AS category,
                a.vendor_id AS vendorId,
                a.pixi AS Pixi,
                a.pre AS `Pre`,
                a.pre2 AS Pre2,
                a.pre3 AS Pre3,
                a.veer AS Veer,
                a.touchpad AS TouchPad,
                a.touchpad_exclusive,
                a.luneos AS LuneOS,
                a.adult AS Adult
            FROM apps a
            LEFT JOIN categories c ON a.category_id = c.id
            WHERE a.id IN ($placeholders)
        ";

        $params = $ids;

        if (!$adult) {
            $sql .= " AND a.adult = FALSE";
        }

        $sql .= " ORDER BY a.title";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $this->formatResults($stmt->fetchAll());
    }

    /**
     * Get random app
     *
     * @param bool $adult Whether to include adult content
     * @param array $statuses Which statuses to include
     * @return array|null Random app or null
     */
    public function getRandom($adult = false, $statuses = ['active']) {
        $statusPlaceholders = str_repeat('?,', count($statuses) - 1) . '?';

        $sql = "
            SELECT
                a.id,
                a.title,
                a.author,
                a.summary,
                a.app_icon AS appIcon,
                a.app_icon_big AS appIconBig,
                c.name AS category,
                a.vendor_id AS vendorId,
                a.pixi AS Pixi,
                a.pre AS `Pre`,
                a.pre2 AS Pre2,
                a.pre3 AS Pre3,
                a.veer AS Veer,
                a.touchpad AS TouchPad,
                a.touchpad_exclusive,
                a.luneos AS LuneOS,
                a.adult AS Adult
            FROM apps a
            LEFT JOIN categories c ON a.category_id = c.id
            WHERE a.status IN ($statusPlaceholders)
        ";

        $params = $statuses;

        if (!$adult) {
            $sql .= " AND a.adult = FALSE";
        }

        $sql .= " ORDER BY RAND() LIMIT 1";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $result = $stmt->fetch();

        return $result ? $this->formatResults([$result])[0] : null;
    }

    /**
     * Get category counts for getMuseumMaster appCount response
     *
     * @param bool $adult Whether to include adult content
     * @param array $statuses Which statuses to count
     * @return array Category name => count
     */
    public function getCategoryCounts($adult = false, $statuses = ['active']) {
        $statusPlaceholders = str_repeat('?,', count($statuses) - 1) . '?';

        $sql = "
            SELECT c.name, COUNT(*) as count
            FROM apps a
            LEFT JOIN categories c ON a.category_id = c.id
            LEFT JOIN app_metadata m ON a.id = m.app_id
            WHERE a.status IN ($statusPlaceholders)
              AND {$this->notFutureDatedClause()}
        ";

        $params = $statuses;
        $params[] = $this->publishCutoff();

        if (!$adult) {
            $sql .= " AND a.adult = FALSE";
        }

        $sql .= " GROUP BY c.name";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        $counts = ['All' => 0, 'Missing Apps' => 0];
        while ($row = $stmt->fetch()) {
            if ($row['name']) {
                $counts[$row['name']] = (int)$row['count'];
                $counts['All'] += (int)$row['count'];
            }
        }

        // Get missing count (also exclude future-dated apps to match the listing)
        $missingStmt = $this->db->prepare("SELECT COUNT(*) FROM apps a LEFT JOIN app_metadata m ON a.id = m.app_id WHERE a.status = 'missing' AND {$this->notFutureDatedClause()}");
        $missingStmt->execute([$this->publishCutoff()]);
        $counts['Missing Apps'] = (int)$missingStmt->fetchColumn();

        // Get virtual category counts (not added to All since they overlap with real categories)
        $adultClause = $adult ? "" : " AND a.adult = FALSE";

        $rhStmt = $this->db->prepare("SELECT COUNT(*) FROM apps a LEFT JOIN app_metadata m ON a.id = m.app_id WHERE a.in_revisionist_history = TRUE AND a.status IN ($statusPlaceholders)" . $adultClause . " AND {$this->notFutureDatedClause()}");
        $rhStmt->execute(array_merge($statuses, [$this->publishCutoff()]));
        $counts['Revisionist History'] = (int)$rhStmt->fetchColumn();

        $ccStmt = $this->db->prepare("SELECT COUNT(*) FROM apps a LEFT JOIN app_metadata m ON a.id = m.app_id WHERE a.in_curators_choice = TRUE AND a.status IN ($statusPlaceholders)" . $adultClause . " AND {$this->notFutureDatedClause()}");
        $ccStmt->execute(array_merge($statuses, [$this->publishCutoff()]));
        $counts["Curator's Choice"] = (int)$ccStmt->fetchColumn();

        return $counts;
    }

    /**
     * Get total count of apps matching criteria
     *
     * @param array $filters Filter options
     * @return int Count of matching apps
     */
    public function getCount($filters = []) {
        $statuses = $filters['statuses'] ?? ['active'];
        $statusPlaceholders = str_repeat('?,', count($statuses) - 1) . '?';

        $sql = "SELECT COUNT(*) FROM apps a WHERE a.status IN ($statusPlaceholders)";
        $params = $statuses;

        if (!empty($filters['adult']) !== true) {
            $sql .= " AND a.adult = FALSE";
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return (int)$stmt->fetchColumn();
    }

    /**
     * Get all categories
     *
     * @return array Categories with id, name, display_order
     */
    public function getCategories() {
        $stmt = $this->db->query("SELECT id, name, display_order FROM categories ORDER BY display_order, name");
        return $stmt->fetchAll();
    }

    // ============ Admin CRUD Methods ============

    /**
     * Create a new app
     *
     * @param array $data App data
     * @return int New app ID
     */
    public function create($data) {
        $sql = "
            INSERT INTO apps (
                id, title, author, summary, app_icon, app_icon_big,
                category_id, vendor_id, pixi, pre, pre2, pre3, veer,
                touchpad, touchpad_exclusive, luneos, adult,
                in_revisionist_history, in_curators_choice, post_shutdown, recommendation_order, status, owner_account_id
            ) VALUES (
                ?, ?, ?, ?, ?, ?,
                (SELECT id FROM categories WHERE name = ?),
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?
            )
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            $data['id'],
            $data['title'],
            $data['author'],
            $data['summary'] ?? '',
            $data['app_icon'] ?? '',
            $data['app_icon_big'] ?? '',
            $data['category'] ?? 'Productivity',
            $data['vendor_id'] ?? null,
            (int)($data['pixi'] ?? false),
            (int)($data['pre'] ?? false),
            (int)($data['pre2'] ?? false),
            (int)($data['pre3'] ?? false),
            (int)($data['veer'] ?? false),
            (int)($data['touchpad'] ?? false),
            (int)($data['touchpad_exclusive'] ?? false),
            (int)($data['luneos'] ?? false),
            (int)($data['adult'] ?? false),
            (int)($data['in_revisionist_history'] ?? false),
            (int)($data['in_curators_choice'] ?? false),
            (int)($data['post_shutdown'] ?? false),
            (int)($data['recommendation_order'] ?? 0),
            $data['status'] ?? 'active',
            $data['owner_account_id'] ?? null
        ]);

        return $data['id'];
    }

    /**
     * Update an existing app
     *
     * @param int $id App ID
     * @param array $data Updated data
     * @return bool Success
     */
    public function update($id, $data) {
        $sql = "
            UPDATE apps SET
                title = ?,
                author = ?,
                summary = ?,
                app_icon = ?,
                app_icon_big = ?,
                category_id = (SELECT id FROM categories WHERE name = ?),
                vendor_id = ?,
                pixi = ?,
                pre = ?,
                pre2 = ?,
                pre3 = ?,
                veer = ?,
                touchpad = ?,
                touchpad_exclusive = ?,
                luneos = ?,
                adult = ?,
                in_revisionist_history = ?,
                in_curators_choice = ?,
                post_shutdown = ?,
                recommendation_order = ?,
                status = ?,
                owner_account_id = ?
            WHERE id = ?
        ";

        $stmt = $this->db->prepare($sql);
        return $stmt->execute([
            $data['title'],
            $data['author'],
            $data['summary'] ?? '',
            $data['app_icon'] ?? '',
            $data['app_icon_big'] ?? '',
            $data['category'] ?? 'Productivity',
            $data['vendor_id'] ?? null,
            (int)($data['pixi'] ?? false),
            (int)($data['pre'] ?? false),
            (int)($data['pre2'] ?? false),
            (int)($data['pre3'] ?? false),
            (int)($data['veer'] ?? false),
            (int)($data['touchpad'] ?? false),
            (int)($data['touchpad_exclusive'] ?? false),
            (int)($data['luneos'] ?? false),
            (int)($data['adult'] ?? false),
            (int)($data['in_revisionist_history'] ?? false),
            (int)($data['in_curators_choice'] ?? false),
            (int)($data['post_shutdown'] ?? false),
            (int)($data['recommendation_order'] ?? 0),
            $data['status'] ?? 'active',
            isset($data['owner_account_id']) ? $data['owner_account_id'] : null,
            $id
        ]);
    }

    /**
     * Delete an app
     *
     * @param int $id App ID
     * @return bool Success
     */
    public function delete($id) {
        $stmt = $this->db->prepare("DELETE FROM apps WHERE id = ?");
        return $stmt->execute([$id]);
    }

    /**
     * Search for admin interface (with pagination)
     *
     * @param array $filters Search filters
     * @return array Matching apps
     */
    public function adminSearch($filters = []) {
        $sql = "
            SELECT
                a.id,
                a.title,
                a.author,
                a.app_icon AS appIcon,
                c.name AS category,
                a.status,
                a.adult,
                a.recommendation_order,
                a.updated_at,
                a.owner_account_id,
                acct.username AS owner_username,
                m.public_application_id AS publicApplicationId
            FROM apps a
            LEFT JOIN categories c ON a.category_id = c.id
            LEFT JOIN accounts acct ON acct.id = a.owner_account_id
            LEFT JOIN app_metadata m ON a.id = m.app_id
            WHERE 1=1
        ";

        $params = [];

        if (!empty($filters['search'])) {
            $sql .= " AND (a.title LIKE ? OR a.author LIKE ? OR a.id = ?)";
            $search = "%{$filters['search']}%";
            $params[] = $search;
            $params[] = $search;
            $params[] = is_numeric($filters['search']) ? (int)$filters['search'] : 0;
        }

        if (!empty($filters['status'])) {
            if ($filters['status'] === 'post_eol') {
                $sql .= " AND a.post_shutdown = 1";
            } else {
                $sql .= " AND a.status = ?";
                $params[] = $filters['status'];
            }
        }

        if (!empty($filters['category'])) {
            $sql .= " AND c.name = ?";
            $params[] = $filters['category'];
        }

        if (!empty($filters['owner_account_id'])) {
            $sql .= " AND a.owner_account_id = ?";
            $params[] = (int)$filters['owner_account_id'];
        }

        // Determine sort order
        $allowedSorts = ['id', 'title', 'author', 'owner', 'category', 'recommendation', 'status'];
        $sort = in_array($filters['sort'] ?? '', $allowedSorts, true) ? $filters['sort'] : 'title';

        // Some columns have a more useful default direction than ascending
        // (e.g. newest IDs / highest recommendation first) when the caller
        // hasn't explicitly asked for a direction.
        $defaultDirs = ['id' => 'desc', 'recommendation' => 'desc'];
        $requestedDir = $filters['dir'] ?? null;
        $dir = $requestedDir !== null
            ? (strtolower($requestedDir) === 'desc' ? 'DESC' : 'ASC')
            : strtoupper($defaultDirs[$sort] ?? 'asc');

        switch ($sort) {
            case 'recommendation':
                $sql .= " ORDER BY a.recommendation_order $dir, a.title ASC";
                break;
            case 'id':
                $sql .= " ORDER BY a.id $dir";
                break;
            case 'author':
                $sql .= " ORDER BY a.author $dir";
                break;
            case 'owner':
                $sql .= " ORDER BY acct.username $dir";
                break;
            case 'category':
                $sql .= " ORDER BY c.name $dir";
                break;
            case 'status':
                $sql .= " ORDER BY a.status $dir";
                break;
            default:
                $sql .= " ORDER BY a.title $dir";
        }

        $page = max(1, (int)($filters['page'] ?? 1));
        $perPage = (int)($filters['perPage'] ?? 50);
        $offset = ($page - 1) * $perPage;

        $sql .= " LIMIT $perPage OFFSET $offset";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * Count for admin search (for pagination)
     *
     * @param array $filters Search filters
     * @return int Total count
     */
    public function adminSearchCount($filters = []) {
        $sql = "
            SELECT COUNT(*)
            FROM apps a
            LEFT JOIN categories c ON a.category_id = c.id
            WHERE 1=1
        ";

        $params = [];

        if (!empty($filters['search'])) {
            $sql .= " AND (a.title LIKE ? OR a.author LIKE ? OR a.id = ?)";
            $search = "%{$filters['search']}%";
            $params[] = $search;
            $params[] = $search;
            $params[] = is_numeric($filters['search']) ? (int)$filters['search'] : 0;
        }

        if (!empty($filters['status'])) {
            if ($filters['status'] === 'post_eol') {
                $sql .= " AND a.post_shutdown = 1";
            } else {
                $sql .= " AND a.status = ?";
                $params[] = $filters['status'];
            }
        }

        if (!empty($filters['category'])) {
            $sql .= " AND c.name = ?";
            $params[] = $filters['category'];
        }

        if (!empty($filters['owner_account_id'])) {
            $sql .= " AND a.owner_account_id = ?";
            $params[] = (int)$filters['owner_account_id'];
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return (int)$stmt->fetchColumn();
    }

    // ============ Related Apps Methods ============

    /**
     * Get related apps for an app (bidirectional)
     *
     * @param int $appId App ID
     * @param int $limit Maximum number of related apps
     * @param bool $webOnly Exclude web_suppressed apps (web callers only; API always passes false)
     * @return array Related apps with basic info
     */
    public function getRelatedApps($appId, $limit = 10, $webOnly = false) {
        $webFilter = $webOnly ? " AND {$this->notWebSuppressedClause()}" : "";
        $sql = "
            SELECT a.id, a.title, a.author,
                   a.app_icon as appIcon, a.app_icon_big as appIconBig
            FROM app_relationships ar
            JOIN apps a ON (
                (ar.app_id = ? AND a.id = ar.related_app_id) OR
                (ar.related_app_id = ? AND a.id = ar.app_id)
            )
            LEFT JOIN app_metadata m ON a.id = m.app_id
            WHERE a.status = 'active'
              $webFilter
            ORDER BY a.title
            LIMIT ?
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([$appId, $appId, $limit]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Get IDs of related apps (for admin UI)
     *
     * @param int $appId App ID
     * @return array Array of related app IDs
     */
    public function getRelatedAppIds($appId) {
        $sql = "
            SELECT
                CASE
                    WHEN ar.app_id = ? THEN ar.related_app_id
                    ELSE ar.app_id
                END as related_id
            FROM app_relationships ar
            WHERE ar.app_id = ? OR ar.related_app_id = ?
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([$appId, $appId, $appId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Add a related app (bidirectional - stores with smaller ID first)
     *
     * @param int $appId First app ID
     * @param int $relatedAppId Second app ID
     * @return bool Success
     */
    public function addRelatedApp($appId, $relatedAppId) {
        if ($appId == $relatedAppId) {
            return false; // Can't relate app to itself
        }

        // Always store with smaller ID first to prevent duplicates
        $first = min($appId, $relatedAppId);
        $second = max($appId, $relatedAppId);

        $sql = "INSERT IGNORE INTO app_relationships (app_id, related_app_id) VALUES (?, ?)";
        $stmt = $this->db->prepare($sql);
        return $stmt->execute([$first, $second]);
    }

    /**
     * Remove a related app relationship
     *
     * @param int $appId First app ID
     * @param int $relatedAppId Second app ID
     * @return bool Success
     */
    public function removeRelatedApp($appId, $relatedAppId) {
        $sql = "
            DELETE FROM app_relationships
            WHERE (app_id = ? AND related_app_id = ?)
               OR (app_id = ? AND related_app_id = ?)
        ";
        $stmt = $this->db->prepare($sql);
        return $stmt->execute([$appId, $relatedAppId, $relatedAppId, $appId]);
    }

    /**
     * Set related apps for an app (replaces all existing)
     *
     * @param int $appId App ID
     * @param array $relatedIds Array of related app IDs
     * @return bool Success
     */
    public function setRelatedApps($appId, $relatedIds) {
        $this->db->beginTransaction();
        try {
            // Remove all existing relationships for this app
            $sql = "DELETE FROM app_relationships WHERE app_id = ? OR related_app_id = ?";
            $stmt = $this->db->prepare($sql);
            $stmt->execute([$appId, $appId]);

            // Add new relationships
            foreach ($relatedIds as $relatedId) {
                if ($relatedId != $appId) {
                    $this->addRelatedApp($appId, $relatedId);
                }
            }

            $this->db->commit();
            return true;
        } catch (Exception $e) {
            $this->db->rollBack();
            return false;
        }
    }

    // ============ Helper Methods ============

    /**
     * Sanitize search string
     */
    private function sanitizeSearch($str) {
        $str = urldecode(strtolower($str));
        $str = preg_replace("/[^a-zA-Z0-9 ]+/", "", $str);
        return trim($str);
    }

    /**
     * Build a SQL expression that lowercases $col and strips every ASCII
     * non-alphanumeric character, so a punctuation-free query can match a
     * title like "Blue Defense: Second Wave!". Uses nested REPLACE (not
     * REGEXP_REPLACE) so it works on older MySQL/MariaDB too. The characters
     * are constants quoted via PDO::quote(), so there is no injection risk.
     */
    private function alnumOnly($col) {
        $expr = $col;
        foreach (str_split(' !"#$%&\'()*+,-./:;<=>?@[\\]^_`{|}~') as $ch) {
            $expr = "REPLACE($expr, " . $this->db->quote($ch) . ", '')";
        }
        return "LOWER($expr)";
    }

    /**
     * Format database results to match original JSON structure
     */
    private function formatResults($rows) {
        $results = [];
        foreach ($rows as $row) {
            $row['Pixi'] = (bool)$row['Pixi'];
            $row['Pre'] = (bool)$row['Pre'];
            $row['Pre2'] = (bool)$row['Pre2'];
            $row['Pre3'] = (bool)$row['Pre3'];
            $row['Veer'] = (bool)$row['Veer'];
            $row['TouchPad'] = (bool)$row['TouchPad'];
            $row['touchpad_exclusive'] = (bool)$row['touchpad_exclusive'];
            $row['LuneOS'] = (bool)$row['LuneOS'];
            $row['Adult'] = (bool)$row['Adult'];
            $row['id'] = (int)$row['id'];
            $results[] = $row;
        }
        return $results;
    }

    /**
     * Get author/vendor data by vendor_id
     *
     * @param string $vendorId Vendor ID
     * @return array|null Author data or null if not found
     */
    public function getAuthorByVendorId($vendorId) {
        $sql = "SELECT * FROM authors WHERE vendor_id = ?";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$vendorId]);
        $result = $stmt->fetch();

        if (!$result) {
            return null;
        }

        // Format to match expected structure
        return [
            'author' => $result['author_name'],
            'summary' => $result['summary'],
            'favicon' => $result['favicon'],
            'icon' => $result['icon'],
            'iconBig' => $result['icon_big'],
            'sponsorMessage' => $result['sponsor_message'],
            'sponsorLink' => $result['sponsor_link'],
            'socialLinks' => $result['social_links'] ? json_decode($result['social_links'], true) : null
        ];
    }
}
