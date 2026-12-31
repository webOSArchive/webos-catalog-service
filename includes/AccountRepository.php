<?php
/**
 * AccountRepository - data access for the user accounts system (Phase 0).
 *
 * Backed by the tables created in sql/migrations/0001_accounts.sql:
 *   accounts, roles, account_roles (account_tokens is used from Phase 4 on).
 *
 * Phase 0 provides account CRUD-lite, password verification and role/capability
 * helpers. Nothing calls these yet; Phase 1 (admin login) will be the first
 * consumer. Passwords are hashed with password_hash(); find*() never returns
 * the password hash - only the internal verifyLogin() reads it.
 */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Capabilities.php';

class AccountRepository {
    private $db;

    /** Columns safe to return to callers (excludes password_hash). */
    const PUBLIC_COLS = 'id, username, email, display_name, status, author_vendor_id, legacy_account_id, created_at, updated_at, last_login_at';

    /**
     * A valid throwaway bcrypt hash. verifyLogin() always runs one
     * password_verify() - against this when the account is missing or has no
     * password - so response time doesn't reveal whether a username exists.
     */
    const DUMMY_HASH = '$2y$12$ztFAj8B7XTfOoq0.FkVVZejCjlIBBohgn7zUkGmRxFpDAS386VvqG';

    public function __construct() {
        $this->db = Database::getInstance()->getConnection();
    }

    // -- Lookups --------------------------------------------------------------

    public function findById($id) {
        $stmt = $this->db->prepare("SELECT " . self::PUBLIC_COLS . " FROM accounts WHERE id = ?");
        $stmt->execute([(int)$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findByUsername($username) {
        $stmt = $this->db->prepare("SELECT " . self::PUBLIC_COLS . " FROM accounts WHERE username = ?");
        $stmt->execute([$username]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findByEmail($email) {
        $stmt = $this->db->prepare("SELECT " . self::PUBLIC_COLS . " FROM accounts WHERE email = ?");
        $stmt->execute([$email]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * List accounts with their role names (for the future admin Accounts page).
     * @return array
     */
    public function listAccounts() {
        $stmt = $this->db->query("SELECT " . self::PUBLIC_COLS . " FROM accounts ORDER BY username");
        $accounts = $stmt->fetchAll();
        foreach ($accounts as &$a) {
            $a['roles'] = $this->getRoleNames($a['id']);
        }
        return $accounts;
    }

    // -- Create / update ------------------------------------------------------

    /**
     * Create an account: admin-provisioned (accounts.php, create-account.php)
     * or self-signup from a device (device.php createDeviceAccount). Every
     * account gets the baseline 'viewer' role here, so none is left role-less
     * (which blocks admin login entirely, see login.php's admin.access check);
     * callers add any further role themselves.
     *
     * @param array $data username (required), plus optional password (plaintext,
     *                    hashed here), email, display_name, status,
     *                    author_vendor_id, legacy_account_id, created_ip
     *                    (public sign-ups only; see signupCount()).
     * @return int New account id.
     */
    public function create(array $data) {
        if (empty($data['username'])) {
            throw new InvalidArgumentException('username is required');
        }
        $hash = !empty($data['password'])
            ? password_hash($data['password'], PASSWORD_DEFAULT)
            : null;

        $stmt = $this->db->prepare("
            INSERT INTO accounts
                (username, email, password_hash, display_name, status, author_vendor_id, legacy_account_id, created_ip)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $data['username'],
            $data['email'] ?? null,
            $hash,
            $data['display_name'] ?? null,
            $data['status'] ?? 'active',
            $data['author_vendor_id'] ?? null,
            $data['legacy_account_id'] ?? null,
            $data['created_ip'] ?? null,
        ]);
        $id = (int)$this->db->lastInsertId();
        $this->assignRole($id, 'viewer');
        return $id;
    }

    public function setPassword($accountId, $plainPassword) {
        $hash = password_hash($plainPassword, PASSWORD_DEFAULT);
        $stmt = $this->db->prepare("UPDATE accounts SET password_hash = ? WHERE id = ?");
        return $stmt->execute([$hash, (int)$accountId]);
    }

    // -- Sign-up limits -------------------------------------------------------

    /** Sign-up attempts allowed per IP per hour, failed ones included. */
    const MAX_SIGNUP_ATTEMPTS_PER_HOUR = 4;

    /** Accounts that may ever be signed up from one IP, disabled ones included. */
    const MAX_SIGNUPS_PER_IP = 5;

    /**
     * What the sign-up limits count as one IP: the address itself for IPv4, the
     * /64 for IPv6 (as 16 hex digits), since one IPv6 connection normally has a
     * whole /64 to pick addresses from.
     */
    public static function signupNetwork($ip) {
        $bin = @inet_pton((string)$ip);
        return ($bin !== false && strlen($bin) === 16) ? strtoupper(bin2hex(substr($bin, 0, 8))) : (string)$ip;
    }

    /**
     * Is this IP on the config's signup_unlimited_ips list (dev/test machines)?
     * An IPv6 entry covers its whole /64, like the limits themselves.
     */
    public static function signupLimitExempt($ip, array $unlimitedIps) {
        return in_array(self::signupNetwork($ip), array_map([self::class, 'signupNetwork'], $unlimitedIps), true);
    }

    /**
     * Hold a lock on sign-ups from this IP, so a burst of parallel requests
     * can't all pass the limits before any is counted. Released when the
     * request's database connection closes.
     *
     * @return bool false if another sign-up from the IP held it for too long.
     */
    public function lockSignups($ip) {
        $stmt = $this->db->prepare("SELECT GET_LOCK(?, 5)");
        $stmt->execute(['wosa-signup:' . md5(self::signupNetwork($ip))]);
        return (int)$stmt->fetchColumn() === 1;
    }

    /** How many existing accounts were signed up from this IP (see signupNetwork()). */
    public function signupCount($ip) {
        $network = self::signupNetwork($ip);
        // The LENGTH test keeps this to IPv6 rows; IPv4 is 8 hex digits.
        $where = $network === (string)$ip
            ? "created_ip = ?"
            : "LENGTH(HEX(INET6_ATON(created_ip))) = 32 AND SUBSTR(HEX(INET6_ATON(created_ip)), 1, 16) = ?";
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM accounts WHERE $where");
        $stmt->execute([$network]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Sign-up IPs by account id, for accounts that have one. Separate from
     * PUBLIC_COLS so ordinary lookups never carry it.
     *
     * @return array<int,string>
     */
    public function signupIps() {
        $ips = [];
        foreach ($this->db->query("SELECT id, created_ip FROM accounts WHERE created_ip IS NOT NULL") as $row) {
            $ips[(int)$row['id']] = $row['created_ip'];
        }
        return $ips;
    }

    // -- Password reset links -------------------------------------------------

    /** How long a reset link works, in hours. */
    const RESET_LINK_HOURS = 24;

    /**
     * Token for a password reset link: "<account id>.<expiry>.<signature>".
     * Nothing is stored. The signature covers the current password hash, so
     * setting a password by any route (including using the link) kills every
     * outstanding link, and the account's roles, so a link made for a viewer
     * can't be used after that account is promoted.
     *
     * @return string|null null when the account is missing, not active, or has
     *                     no password yet (nothing to tie the link to).
     */
    public function passwordResetToken($accountId) {
        $expires = time() + self::RESET_LINK_HOURS * 3600;
        $sig = $this->resetSignature((int)$accountId, $expires);
        return $sig === null ? null : (int)$accountId . ".$expires.$sig";
    }

    /** The account a reset token is good for, or null if invalid, used or expired. */
    public function accountForResetToken($token) {
        if (!is_string($token) || !preg_match('/^([0-9]{1,10})\.([0-9]{1,12})\.([0-9a-f]{64})$/D', $token, $m)) {
            return null;
        }
        if ((int)$m[2] < time()) {
            return null;
        }
        $sig = $this->resetSignature((int)$m[1], (int)$m[2]);
        return ($sig !== null && hash_equals($sig, $m[3])) ? $this->findById($m[1]) : null;
    }

    private function resetSignature(int $accountId, int $expires) {
        $stmt = $this->db->prepare("SELECT password_hash, status FROM accounts WHERE id = ?");
        $stmt->execute([$accountId]);
        $row = $stmt->fetch();
        if (!$row || $row['status'] !== 'active' || empty($row['password_hash'])) {
            return null;
        }
        // db_pass is mixed in so a leaked database dump isn't enough to forge links.
        $config = include __DIR__ . '/../WebService/config.php';
        $key    = hash_hmac('sha256', $row['password_hash'], 'password-reset|' . ($config['db_pass'] ?? ''), true);
        $roles  = implode(',', $this->getRoleNames($accountId));
        return hash_hmac('sha256', "$accountId|$expires|$roles", $key);
    }

    /**
     * Update the self-service profile fields (username, email, display_name).
     * Only the keys present in $fields are touched. Uniqueness is the caller's
     * job (see usernameTaken()/emailTaken()); a race still hits the UNIQUE
     * indexes on accounts.username/email and throws.
     *
     * @return bool false when $fields contained nothing updatable.
     */
    public function updateProfile($accountId, array $fields) {
        $allowed = ['username', 'email', 'display_name'];
        $set     = [];
        $args    = [];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $fields)) {
                $set[]  = "$col = ?";
                $args[] = $fields[$col];
            }
        }
        if (!$set) {
            return false;
        }
        $args[] = (int)$accountId;
        $stmt = $this->db->prepare("UPDATE accounts SET " . implode(', ', $set) . " WHERE id = ?");
        return $stmt->execute($args);
    }

    /**
     * Username rules, shared by every place an account can change its own
     * username (device.php's updateUsername, admin/account.php). Deliberately
     * narrower than accounts.username's VARCHAR(64): this is a public handle,
     * so keep it short, typeable and free of the '@' that would make it
     * ambiguous with an email at sign-in (verifyLogin matches username OR
     * email). Uniqueness is case-insensitive via the column collation.
     *
     * It must start with a letter: the username is also the account's webOS
     * Chat screen name, and AIM clients take a name starting with a digit for
     * an ICQ number. An account whose username fails these rules (a device
     * account still named after its email) can't use webOS Chat until it picks
     * one.
     *
     * @return string|null error code, or null when acceptable.
     */
    public static function usernameError($username) {
        static $reserved = ['admin', 'administrator', 'root', 'system', 'support', 'help',
                            'moderator', 'webos', 'webosarchive', 'museum', 'palm', 'hp', 'null'];
        if (!preg_match('/^[A-Za-z][A-Za-z0-9._-]{2,31}$/', $username)) {
            return 'USERNAME_INVALID';
        }
        if (in_array(strtolower($username), $reserved, true)) {
            return 'USERNAME_RESERVED';
        }
        return null;
    }

    /** Is $username already used by an account other than $exceptAccountId? */
    public function usernameTaken($username, $exceptAccountId = null) {
        $stmt = $this->db->prepare("SELECT id FROM accounts WHERE username = ? LIMIT 1");
        $stmt->execute([$username]);
        $id = $stmt->fetchColumn();
        return $id !== false && (int)$id !== (int)$exceptAccountId;
    }

    /** Is $email already used by an account other than $exceptAccountId? */
    public function emailTaken($email, $exceptAccountId = null) {
        $stmt = $this->db->prepare("SELECT id FROM accounts WHERE email = ? LIMIT 1");
        $stmt->execute([$email]);
        $id = $stmt->fetchColumn();
        return $id !== false && (int)$id !== (int)$exceptAccountId;
    }

    public function setStatus($accountId, $status) {
        $stmt = $this->db->prepare("UPDATE accounts SET status = ? WHERE id = ?");
        return $stmt->execute([$status, (int)$accountId]);
    }

    /**
     * Permanently delete an account. account_roles / account_tokens cascade;
     * apps.owner_account_id / app_reviews.author_account_id are set NULL (FKs).
     * Callers should require the account be disabled first (see accounts.php).
     */
    public function deleteAccount($accountId) {
        $stmt = $this->db->prepare("DELETE FROM accounts WHERE id = ?");
        return $stmt->execute([(int)$accountId]);
    }

    // -- webOS Chat -----------------------------------------------------------

    /**
     * The account's webOS Chat pass phrase, or null if it has none yet.
     *
     * Stored as is, not hashed: AIM's sign-in (BUCP) only ever needs
     * MD5(phrase), so a stored hash would sign in just as well and protect
     * nothing, while the plain phrase can be shown again on My Account and
     * handed to webOS CE / Lunacy by device.php's getChatCredentials. It is
     * a chat-only secret, never the account password (stock devices sign in
     * over plain TCP). Not in PUBLIC_COLS, so find*() never returns it.
     */
    public function chatKey($accountId) {
        $stmt = $this->db->prepare("SELECT chat_key FROM accounts WHERE id = ?");
        $stmt->execute([(int)$accountId]);
        $key = $stmt->fetchColumn();
        return ($key === false || $key === null || $key === '') ? null : $key;
    }

    /** Give the account a new pass phrase (replacing any old one) and return it. */
    public function newChatKey($accountId) {
        $key  = self::generateChatKey();
        $stmt = $this->db->prepare("UPDATE accounts SET chat_key = ? WHERE id = ?");
        $stmt->execute([$key, (int)$accountId]);
        return $key;
    }

    /**
     * Three short lowercase words, e.g. "maple river lamp": easy to type on a
     * Pre's or Veer's keyboard, about 31 bits. Words from includes/chat-words.txt
     * (the EFF short word list), picked with random_int().
     */
    public static function generateChatKey() {
        static $words = null;
        if ($words === null) {
            $words = array_values(array_filter(
                array_map('trim', file(__DIR__ . '/chat-words.txt')),
                fn($w) => $w !== '' && $w[0] !== '#'
            ));
        }
        $picked = [];
        for ($i = 0; $i < 3; $i++) {
            $picked[] = $words[random_int(0, count($words) - 1)];
        }
        return implode(' ', $picked);
    }

    public function updateLastLogin($accountId) {
        $stmt = $this->db->prepare("UPDATE accounts SET last_login_at = CURRENT_TIMESTAMP WHERE id = ?");
        return $stmt->execute([(int)$accountId]);
    }

    // -- Authentication (consumed by Phase 1 admin login) ---------------------

    /**
     * Verify a username/password. Returns the public account row on success
     * (only for active accounts with a password set), or null.
     */
    public function verifyLogin($username, $password) {
        $stmt = $this->db->prepare("SELECT id, password_hash, status FROM accounts WHERE username = ?");
        $stmt->execute([$username]);
        $row = $stmt->fetch();
        // Always run exactly one password_verify (constant-time-ish) so a missing
        // or password-less account is indistinguishable from a wrong password.
        $hash = (!empty($row['password_hash'])) ? $row['password_hash'] : self::DUMMY_HASH;
        $passwordOk = password_verify($password, $hash);
        if (!$row || $row['status'] !== 'active' || empty($row['password_hash']) || !$passwordOk) {
            return null;
        }
        return $this->findById($row['id']);
    }

    // -- Device / legacy-client auth (Phase 4) --------------------------------

    /**
     * Verify a device-client login. Device clients send an "accountAlias" that is
     * usually the email, so we match username OR email (preferring an exact
     * username match). Runs exactly one password_verify() like verifyLogin() so a
     * missing/password-less account is indistinguishable from a wrong password.
     * Returns the public account row on success, or null.
     */
    public function verifyDeviceLogin($alias, $password) {
        $stmt = $this->db->prepare(
            "SELECT id, password_hash, status FROM accounts
             WHERE username = ? OR email = ?
             ORDER BY (username = ?) DESC LIMIT 1"
        );
        $stmt->execute([$alias, $alias, $alias]);
        $row = $stmt->fetch();
        $hash = (!empty($row['password_hash'])) ? $row['password_hash'] : self::DUMMY_HASH;
        $passwordOk = password_verify($password, $hash);
        if (!$row || $row['status'] !== 'active' || empty($row['password_hash']) || !$passwordOk) {
            return null;
        }
        return $this->findById($row['id']);
    }

    /**
     * Verify a password against one known account, WITHOUT minting a token.
     *
     * This is the re-authentication check ("confirm your password to do X"), not
     * a sign-in. Deliberately separate from verifyDeviceLogin(): issuing a token
     * here would overwrite the caller's own uq_tokens_device row and silently
     * invalidate the token it is currently authenticating with. Runs exactly one
     * password_verify() like the other verify* methods.
     *
     * Currently uncalled: the device profile editor dropped its re-auth prompt in
     * favour of the per-device token. Kept because any future step-up check (a
     * destructive action, an admin confirm) needs exactly this and must not be
     * tempted to reach for verifyDeviceLogin(), which has the token side effect.
     */
    public function verifyAccountPassword($accountId, $password) {
        $stmt = $this->db->prepare("SELECT password_hash, status FROM accounts WHERE id = ?");
        $stmt->execute([(int)$accountId]);
        $row  = $stmt->fetch();
        $hash = (!empty($row['password_hash'])) ? $row['password_hash'] : self::DUMMY_HASH;
        $ok   = password_verify($password, $hash);
        return (bool)($row && $row['status'] === 'active' && !empty($row['password_hash']) && $ok);
    }

    /**
     * Issue a device auth token for an account. Returns the RAW token once (to
     * hand to the client); only its sha256 hash is stored. $deviceId is the
     * client's nduid/device id. $ttlDays null => no expiry. $deviceMeta may carry
     * name/model/os for the account's device list (see 0005_device_profile_meta).
     */
    public function issueDeviceToken($accountId, $deviceId = null, $userAgent = null, $ttlDays = 365, array $deviceMeta = []) {
        $raw     = bin2hex(random_bytes(32));
        $hash    = hash('sha256', $raw);
        $expires = ($ttlDays === null) ? null : date('Y-m-d H:i:s', time() + ((int)$ttlDays * 86400));
        // One row per physical device (uq_tokens_device): a re-register or
        // re-sign-in overwrites that device's row — the device only holds its
        // latest token, so the replaced row was unusable anyway. created_at is
        // preserved as "first seen". Tokens without a device id just insert
        // (unique index ignores NULLs).
        // COALESCE on the metadata columns so a caller that knows nothing about
        // the device (refreshDeviceToken, authenticateWeb) keeps whatever the
        // sign-in captured instead of blanking the device list.
        $stmt = $this->db->prepare(
            "INSERT INTO account_tokens
                (account_id, token_hash, device_id, device_name, device_model, device_os, user_agent, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                account_id   = VALUES(account_id),
                token_hash   = VALUES(token_hash),
                device_name  = COALESCE(VALUES(device_name),  device_name),
                device_model = COALESCE(VALUES(device_model), device_model),
                device_os    = COALESCE(VALUES(device_os),    device_os),
                user_agent   = VALUES(user_agent),
                expires_at   = VALUES(expires_at),
                last_seen_at = NOW()"
        );
        $clip = function ($v, $n) {
            $v = ($v === null) ? null : trim((string)$v);
            return ($v === null || $v === '') ? null : substr($v, 0, $n);
        };
        $stmt->execute([
            (int)$accountId,
            $hash,
            $deviceId  !== null ? substr((string)$deviceId, 0, 128)  : null,
            $clip($deviceMeta['name']  ?? null, 64),
            $clip($deviceMeta['model'] ?? null, 64),
            $clip($deviceMeta['os']    ?? null, 64),
            $userAgent !== null ? substr((string)$userAgent, 0, 255) : null,
            $expires,
        ]);
        return $raw;
    }

    /** Devices registered to an account (Q: "how many devices does an account have?"). */
    public function devicesForAccount($accountId) {
        $stmt = $this->db->prepare(
            "SELECT device_id, device_name, device_model, device_os, user_agent,
                    created_at, last_seen_at, expires_at
               FROM account_tokens
              WHERE account_id = ? AND device_id IS NOT NULL
              ORDER BY created_at"
        );
        $stmt->execute([(int)$accountId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Set the friendly name of one of an account's devices (the device names
     * itself via assignDeviceName after sign-in). Scoped by account_id so a
     * token can only rename devices on its own account.
     */
    public function setDeviceName($accountId, $deviceId, $name) {
        if ($deviceId === null || $deviceId === '') {
            return false;
        }
        $stmt = $this->db->prepare(
            "UPDATE account_tokens SET device_name = ? WHERE account_id = ? AND device_id = ?"
        );
        $name = trim((string)$name);
        return $stmt->execute([
            $name === '' ? null : substr($name, 0, 64),
            (int)$accountId,
            substr((string)$deviceId, 0, 128),
        ]);
    }

    /**
     * Sign one of an account's devices out by deleting its token row; the
     * device has to sign in again. Scoped by account_id so an account can only
     * sign out its own devices. Returns true when a row was removed.
     */
    public function revokeDevice($accountId, $deviceId) {
        if ($deviceId === null || $deviceId === '') {
            return false;
        }
        $stmt = $this->db->prepare("DELETE FROM account_tokens WHERE account_id = ? AND device_id = ?");
        $stmt->execute([(int)$accountId, substr((string)$deviceId, 0, 128)]);
        return $stmt->rowCount() > 0;
    }

    /** Sign out every device and browser on an account (all its tokens). Returns the count removed. */
    public function revokeAllDevices($accountId) {
        $stmt = $this->db->prepare("DELETE FROM account_tokens WHERE account_id = ?");
        $stmt->execute([(int)$accountId]);
        return $stmt->rowCount();
    }

    /** Resolve a device id (nduid) to the account currently signed in on it, or null. */
    public function accountIdForDevice($deviceId) {
        if ($deviceId === null || $deviceId === '') {
            return null;
        }
        $stmt = $this->db->prepare(
            "SELECT account_id FROM account_tokens
              WHERE device_id = ? AND (expires_at IS NULL OR expires_at > NOW())"
        );
        $stmt->execute([substr((string)$deviceId, 0, 128)]);
        $id = $stmt->fetchColumn();
        return $id !== false ? (int)$id : null;
    }

    /**
     * Resolve a raw device token to its account (active, unexpired) and bump
     * last_seen_at. Returns the public account row, or null.
     */
    public function verifyDeviceToken($rawToken) {
        if (!is_string($rawToken) || $rawToken === '') {
            return null;
        }
        $hash = hash('sha256', $rawToken);
        $stmt = $this->db->prepare(
            "SELECT t.id AS token_id, t.account_id, t.expires_at, a.status
             FROM account_tokens t JOIN accounts a ON a.id = t.account_id
             WHERE t.token_hash = ? LIMIT 1"
        );
        $stmt->execute([$hash]);
        $row = $stmt->fetch();
        if (!$row || $row['status'] !== 'active') {
            return null;
        }
        if (!empty($row['expires_at']) && strtotime($row['expires_at']) < time()) {
            return null;
        }
        $upd = $this->db->prepare("UPDATE account_tokens SET last_seen_at = CURRENT_TIMESTAMP WHERE id = ?");
        $upd->execute([(int)$row['token_id']]);
        return $this->findById($row['account_id']);
    }

    /** The device id a raw token was issued to (nduid), or null. */
    public function deviceIdForToken($rawToken) {
        $stmt = $this->db->prepare("SELECT device_id FROM account_tokens WHERE token_hash = ? LIMIT 1");
        $stmt->execute([hash('sha256', (string)$rawToken)]);
        $id = $stmt->fetchColumn();
        return ($id === false || $id === '') ? null : (string)$id;
    }

    /** Revoke a single device token by its raw value. */
    public function revokeDeviceToken($rawToken) {
        $stmt = $this->db->prepare("DELETE FROM account_tokens WHERE token_hash = ?");
        return $stmt->execute([hash('sha256', (string)$rawToken)]);
    }

    /**
     * Trade a valid raw token for a fresh one on the same account + device,
     * invalidating the old token. Returns the new raw token, or null when the
     * presented token is invalid/expired or the account isn't active.
     */
    public function refreshDeviceToken($rawToken, $userAgent = null, $ttlDays = 365) {
        if (!is_string($rawToken) || $rawToken === '') {
            return null;
        }
        $stmt = $this->db->prepare(
            "SELECT t.id, t.account_id, t.device_id, t.expires_at, a.status
             FROM account_tokens t JOIN accounts a ON a.id = t.account_id
             WHERE t.token_hash = ? LIMIT 1"
        );
        $stmt->execute([hash('sha256', $rawToken)]);
        $row = $stmt->fetch();
        if (!$row || $row['status'] !== 'active') {
            return null;
        }
        if (!empty($row['expires_at']) && strtotime($row['expires_at']) < time()) {
            return null;
        }
        if ($row['device_id'] === null) {
            // No device id means no uq_tokens_device row to overwrite — delete
            // the old row explicitly so refreshes don't pile up dead tokens.
            $del = $this->db->prepare("DELETE FROM account_tokens WHERE id = ?");
            $del->execute([(int)$row['id']]);
        }
        return $this->issueDeviceToken((int)$row['account_id'], $row['device_id'], $userAgent, $ttlDays);
    }

    // -- Roles & capabilities -------------------------------------------------

    /** @return string[] role names assigned to the account */
    public function getRoleNames($accountId) {
        $stmt = $this->db->prepare("
            SELECT r.name
            FROM account_roles ar
            JOIN roles r ON r.id = ar.role_id
            WHERE ar.account_id = ?
            ORDER BY r.name
        ");
        $stmt->execute([(int)$accountId]);
        return array_map(function ($r) { return $r['name']; }, $stmt->fetchAll());
    }

    public function assignRole($accountId, $roleName) {
        $roleId = $this->roleIdByName($roleName);
        if ($roleId === null) {
            return false;
        }
        $stmt = $this->db->prepare("INSERT IGNORE INTO account_roles (account_id, role_id) VALUES (?, ?)");
        return $stmt->execute([(int)$accountId, $roleId]);
    }

    public function removeRole($accountId, $roleName) {
        $roleId = $this->roleIdByName($roleName);
        if ($roleId === null) {
            return false;
        }
        $stmt = $this->db->prepare("DELETE FROM account_roles WHERE account_id = ? AND role_id = ?");
        return $stmt->execute([(int)$accountId, $roleId]);
    }

    /** @return string[] capabilities granted to the account via its roles */
    public function getCapabilities($accountId) {
        return Capabilities::forRoles($this->getRoleNames($accountId));
    }

    /** Does the account have $capability (directly or via '*')? */
    public function hasCapability($accountId, $capability) {
        return Capabilities::roleListGrants($this->getRoleNames($accountId), $capability);
    }

    private function roleIdByName($roleName) {
        $stmt = $this->db->prepare("SELECT id FROM roles WHERE name = ?");
        $stmt->execute([$roleName]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int)$id;
    }
}
