<?php
/**
 * Metadata Repository - Database access for detailed app metadata
 *
 * Replaces individual JSON metadata file access with database queries.
 * Returns data in the exact format expected by the API.
 */
require_once __DIR__ . '/Database.php';

class MetadataRepository {
    private $db;

    /**
     * Synergy connector capability names, as they appear in an app's account
     * templates (usr/palm/accounts/<template>.json -> capabilityProviders[].capability).
     * Stored in app_metadata.connectors as a comma-separated upper-case list and
     * matched by getMuseumMaster.php?provides=connector/<CAPABILITY> (the Accounts
     * app's "Find More…" search). The list drives the admin checkboxes; other
     * names are still accepted and kept.
     */
    const CONNECTOR_CAPABILITIES = [
        'CONTACTS', 'CALENDAR', 'EMAIL', 'MESSAGING', 'TASKS', 'MEMOS',
        'PHOTO.UPLOAD', 'DOCUMENTS', 'PHONE', 'REMOTECONTACTS', 'LOCAL.FILESTORAGE'
    ];

    public function __construct() {
        $this->db = Database::getInstance()->getConnection();
    }

    /**
     * Normalise a list of connector capabilities to sorted, unique, upper-case names.
     *
     * Accepts an array or a comma-separated string. Strips a "connector/" prefix
     * (the form the catalog client sends), drops the literal "null" HP's export
     * left behind, and maps MAIL -> EMAIL (account templates say MAIL, the
     * catalog client's "Works with" badges and HP's data say EMAIL).
     *
     * @param array|string|null $value
     * @return string[]
     */
    public static function normalizeConnectors($value) {
        if (is_string($value)) {
            $value = explode(',', $value);
        }
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $v) {
            $v = strtoupper(trim((string)$v));
            if (stripos($v, 'CONNECTOR/') === 0) {
                $v = substr($v, strlen('CONNECTOR/'));
            }
            if ($v === 'MAIL') {
                $v = 'EMAIL';
            }
            if ($v === '' || $v === 'NULL' || !preg_match('/^[A-Z0-9._-]+$/', $v)) {
                continue;
            }
            $out[$v] = true;
        }
        $out = array_keys($out);
        sort($out);
        return $out;
    }

    /**
     * Build the `attributes` object for API responses.
     *
     * The stored JSON blob (imported from HP's catalog, [] or NULL for newer
     * apps) is kept for its extra keys, but attributes.provides.{dockMode,
     * universalSearch, connectors} always come from the dedicated columns so
     * the details view and the "Find More…" searches agree.
     *
     * @param array $row app_metadata row
     * @return array
     */
    private function buildAttributes($row) {
        $attrs = !empty($row['attributes']) ? json_decode($row['attributes'], true) : null;
        if (!is_array($attrs) || isset($attrs[0])) {
            // NULL, invalid, [] or a JSON list: start from an empty object
            $attrs = [];
        }
        $provides = (isset($attrs['provides']) && is_array($attrs['provides'])) ? $attrs['provides'] : [];
        $services = (isset($provides['services']) && is_array($provides['services'])) ? array_values($provides['services']) : [];

        $attrs['provides'] = [
            'noApp'                   => (bool)($provides['noApp'] ?? false),
            'dockMode'                => (bool)($row['dock_mode'] ?? false),
            'universalSearch'         => (bool)($row['universal_search'] ?? false),
            'connectors'              => self::normalizeConnectors($row['connectors'] ?? ''),
            'services'                => $services,
            'optimizedUserExperience' => (bool)($provides['optimizedUserExperience'] ?? false)
        ];
        return $attrs;
    }

    /**
     * Get full metadata for an app - replaces reading {id}.json file
     *
     * @param int $appId App ID
     * @return array|null Metadata in original JSON format, or null if not found
     */
    public function getMetadata($appId) {
        $sql = "
            SELECT
                m.*,
                a.title,
                a.author,
                a.touchpad_exclusive,
                a.vendor_id,
                a.review_avg
            FROM app_metadata m
            JOIN apps a ON m.app_id = a.id
            WHERE m.app_id = ?
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([$appId]);
        $metadata = $stmt->fetch();

        if (!$metadata) {
            return null;
        }

        // Get images
        $images = $this->getImages($appId);

        // Format response to match original JSON structure exactly
        return [
            'publicApplicationId' => $metadata['public_application_id'],
            'description' => $metadata['description'],
            'version' => $metadata['version'],
            'versionNote' => $metadata['version_note'],
            'homeURL' => $metadata['home_url'],
            'supportURL' => $metadata['support_url'],
            'custsupportemail' => $metadata['cust_support_email'],
            'custsupportphonenum' => $metadata['cust_support_phone'] ?? '',
            'copyright' => $metadata['copyright'],
            'licenseURL' => $metadata['license_url'],
            'locale' => $metadata['locale'] ?? 'en_US',
            'appSize' => $metadata['app_size'] ? (int)$metadata['app_size'] : null,
            'installSize' => $metadata['install_size'] ? (int)$metadata['install_size'] : null,
            'isEncrypted' => (bool)$metadata['is_encrypted'],
            'adultRating' => (bool)$metadata['adult_rating'],
            'webSuppressed' => (bool)$metadata['web_suppressed'],
            'islocationbased' => (bool)$metadata['is_location_based'],
            'lastModifiedTime' => $metadata['last_modified_time'],
            'lastHistoricalUpdate' => $metadata['last_historical_update'] ?? null,
            'mediaLink' => $metadata['media_link'],
            'mediaIcon' => $metadata['media_icon'],
            'attributes' => $this->buildAttributes($metadata),
            'price' => (float)$metadata['price'],
            'currency' => $metadata['currency'] ?? 'USD',
            'isAdvertized' => (bool)$metadata['is_advertized'],
            'filename' => $metadata['filename'],
            'free' => (bool)$metadata['free'],
            'touchpad_exclusive' => (bool)$metadata['touchpad_exclusive'],
            'vendorId' => $metadata['vendor_id'],
            'images' => $images,
            'originalFileName' => $metadata['original_filename'],
            // Community average when the app has reviews, else the curator rating.
            'starRating' => $metadata['review_avg'] !== null ? (float)$metadata['review_avg']
                : ($metadata['star_rating'] ? (int)$metadata['star_rating'] : null)
        ];
    }

    /**
     * Look up an app's numeric ID by its developer-facing Application ID
     * (app_metadata.public_application_id, e.g. "org.webosarchive.secondscreen").
     * Distinct from the numeric Museum ID (apps.id) shown alongside it in the UI.
     *
     * @param string $publicApplicationId
     * @return int|null Museum ID (apps.id), or null if no app has this Application ID
     */
    public function getAppIdByPublicApplicationId($publicApplicationId) {
        $stmt = $this->db->prepare("
            SELECT app_id FROM app_metadata WHERE LOWER(public_application_id) = LOWER(?)
        ");
        $stmt->execute([$publicApplicationId]);
        $result = $stmt->fetch();

        return $result ? (int)$result['app_id'] : null;
    }

    /**
     * Is $publicApplicationId free for $appId to take as its Application ID?
     *
     * Used when an owner-only account (developer) sets the ID on an app they
     * created. ipk-manager.php authorizes their uploads by matching the upload
     * filename against this ID ("<id>_<version>_<arch>.ipk" or "<id>.ipk"), so
     * the ID must not collide with any other app's - exact match (case-
     * insensitive) or as an underscore prefix (an app with ID "com.foo" could
     * otherwise overwrite the package of an app with ID "com.foo_bar").
     *
     * @param string $publicApplicationId
     * @param int    $appId  The app that wants the ID (its own row is ignored)
     * @return bool
     */
    public function isApplicationIdAvailable($publicApplicationId, $appId) {
        $escaped = addcslashes($publicApplicationId, '%_\\');
        $stmt = $this->db->prepare("
            SELECT COUNT(*) FROM app_metadata
            WHERE app_id <> ?
              AND (LOWER(public_application_id) = LOWER(?)
                   OR LOWER(public_application_id) LIKE LOWER(?))
        ");
        $stmt->execute([(int)$appId, $publicApplicationId, $escaped . '\\_%']);
        return (int)$stmt->fetchColumn() === 0;
    }

    /**
     * Cheap check of the web_suppressed flag, without loading full metadata
     * (images, description, etc). Used to gate web-only visibility before
     * deciding whether to render an app's detail page.
     *
     * @param int $appId
     * @return bool
     */
    public function isWebSuppressed($appId) {
        $stmt = $this->db->prepare("SELECT web_suppressed FROM app_metadata WHERE app_id = ?");
        $stmt->execute([$appId]);
        $result = $stmt->fetch();

        return $result ? (bool)$result['web_suppressed'] : false;
    }

    /**
     * Get images for an app
     *
     * @param int $appId App ID
     * @return array Images in original format (keyed by order number)
     */
    public function getImages($appId) {
        $stmt = $this->db->prepare("
            SELECT image_order, screenshot_path, thumbnail_path, orientation, device
            FROM app_images
            WHERE app_id = ?
            ORDER BY image_order
        ");
        $stmt->execute([$appId]);

        $images = [];
        while ($img = $stmt->fetch()) {
            // Original format uses string keys like "1", "2", etc.
            $key = (string)$img['image_order'];
            $images[$key] = [
                'screenshot' => $img['screenshot_path'],
                'thumbnail' => $img['thumbnail_path'],
                'orientation' => $img['orientation'],
                'device' => $img['device']
            ];
        }

        return $images;
    }

    /**
     * Get version info for update checking (getLatestVersionInfo.php)
     *
     * @param int $appId App ID
     * @return array|null Version info or null if not found
     */
    public function getVersionInfo($appId) {
        $sql = "
            SELECT
                version,
                version_note AS versionNote,
                last_modified_time AS lastModifiedTime,
                filename
            FROM app_metadata
            WHERE app_id = ?
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute([$appId]);

        return $stmt->fetch() ?: null;
    }

    /**
     * Check if metadata exists for an app
     *
     * @param int $appId App ID
     * @return bool
     */
    public function exists($appId) {
        $stmt = $this->db->prepare("SELECT 1 FROM app_metadata WHERE app_id = ?");
        $stmt->execute([$appId]);
        return $stmt->fetch() !== false;
    }

    // ============ Admin CRUD Methods ============

    /**
     * Create or update metadata for an app
     *
     * @param int $appId App ID
     * @param array $data Metadata fields
     * @return bool Success
     */
    public function upsert($appId, $data) {
        // `attributes` (HP's imported JSON blob) is only replaced when the caller
        // supplies one; admin/metadata-edit.php never does, and before this
        // COALESCE every curator save wiped it. The feature flags the API
        // derives from it now live in their own columns (dock_mode,
        // universal_search, connectors) - see buildAttributes().
        $sql = "
            INSERT INTO app_metadata (
                app_id, public_application_id, description, version, version_note,
                home_url, support_url, cust_support_email, cust_support_phone,
                copyright, license_url, locale, app_size, install_size,
                is_encrypted, adult_rating, web_suppressed, is_location_based,
                dock_mode, universal_search, connectors, last_modified_time,
                last_historical_update,
                media_link, media_icon, price, currency, free, is_advertized,
                filename, original_filename, star_rating, attributes
            ) VALUES (
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?,
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?
            )
            ON DUPLICATE KEY UPDATE
                public_application_id = VALUES(public_application_id),
                description = VALUES(description),
                version = VALUES(version),
                version_note = VALUES(version_note),
                home_url = VALUES(home_url),
                support_url = VALUES(support_url),
                cust_support_email = VALUES(cust_support_email),
                cust_support_phone = VALUES(cust_support_phone),
                copyright = VALUES(copyright),
                license_url = VALUES(license_url),
                locale = VALUES(locale),
                app_size = VALUES(app_size),
                install_size = VALUES(install_size),
                is_encrypted = VALUES(is_encrypted),
                adult_rating = VALUES(adult_rating),
                web_suppressed = VALUES(web_suppressed),
                is_location_based = VALUES(is_location_based),
                dock_mode = VALUES(dock_mode),
                universal_search = VALUES(universal_search),
                connectors = VALUES(connectors),
                last_modified_time = VALUES(last_modified_time),
                media_link = VALUES(media_link),
                media_icon = VALUES(media_icon),
                price = VALUES(price),
                currency = VALUES(currency),
                free = VALUES(free),
                is_advertized = VALUES(is_advertized),
                filename = VALUES(filename),
                original_filename = VALUES(original_filename),
                star_rating = VALUES(star_rating),
                attributes = COALESCE(VALUES(attributes), attributes)
        ";

        $lastModified = null;
        if (!empty($data['lastModifiedTime'])) {
            $lastModified = date('Y-m-d H:i:s', strtotime($data['lastModifiedTime']));
        }

        $stmt = $this->db->prepare($sql);
        return $stmt->execute([
            $appId,
            $data['publicApplicationId'] ?? null,
            $data['description'] ?? null,
            $data['version'] ?? null,
            $data['versionNote'] ?? null,
            $data['homeURL'] ?? null,
            $data['supportURL'] ?? null,
            $data['custsupportemail'] ?? null,
            $data['custsupportphonenum'] ?? null,
            $data['copyright'] ?? null,
            $data['licenseURL'] ?? null,
            $data['locale'] ?? 'en_US',
            $data['appSize'] ?? null,
            $data['installSize'] ?? null,
            (int)($data['isEncrypted'] ?? false),
            (int)($data['adultRating'] ?? false),
            (int)($data['webSuppressed'] ?? false),
            (int)($data['islocationbased'] ?? false),
            (int)($data['dockMode'] ?? false),
            (int)($data['universalSearch'] ?? false),
            implode(',', self::normalizeConnectors($data['connectors'] ?? [])),
            $lastModified,
            $lastModified, // last_historical_update: first insert only, never in ON DUPLICATE
            $data['mediaLink'] ?? null,
            $data['mediaIcon'] ?? null,
            $data['price'] ?? 0,
            $data['currency'] ?? 'USD',
            (int)($data['free'] ?? true),
            (int)($data['isAdvertized'] ?? false),
            $data['filename'] ?? null,
            $data['originalFileName'] ?? null,
            $data['starRating'] ?? null,
            isset($data['attributes']) ? json_encode($data['attributes']) : null
        ]);
    }

    /**
     * Update images for an app (replaces existing)
     *
     * @param int $appId App ID
     * @param array $images Images array in original format
     * @return bool Success
     */
    public function updateImages($appId, $images) {
        // Delete existing images
        $stmt = $this->db->prepare("DELETE FROM app_images WHERE app_id = ?");
        $stmt->execute([$appId]);

        if (empty($images)) {
            return true;
        }

        // Insert new images
        $insertStmt = $this->db->prepare("
            INSERT INTO app_images (app_id, image_order, screenshot_path, thumbnail_path, orientation, device)
            VALUES (?, ?, ?, ?, ?, ?)
        ");

        foreach ($images as $order => $image) {
            $insertStmt->execute([
                $appId,
                (int)$order,
                $image['screenshot'] ?? null,
                $image['thumbnail'] ?? null,
                $image['orientation'] ?? null,
                $image['device'] ?? null
            ]);
        }

        return true;
    }

    /**
     * Delete metadata for an app
     *
     * @param int $appId App ID
     * @return bool Success
     */
    public function delete($appId) {
        // Images are deleted via CASCADE
        $stmt = $this->db->prepare("DELETE FROM app_metadata WHERE app_id = ?");
        return $stmt->execute([$appId]);
    }

    /**
     * Get metadata for admin editing (raw database format)
     *
     * @param int $appId App ID
     * @return array|null
     */
    public function getForAdmin($appId) {
        $stmt = $this->db->prepare("SELECT * FROM app_metadata WHERE app_id = ?");
        $stmt->execute([$appId]);
        $result = $stmt->fetch();

        if ($result && $result['attributes']) {
            $result['attributes'] = json_decode($result['attributes'], true);
        }

        return $result ?: null;
    }
}
