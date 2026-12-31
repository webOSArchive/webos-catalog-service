-- 0019: the IP address an account signed up from.
--
-- Set by device.php's createDeviceAccount, the public sign-up, and used to cap
-- accounts per IP (AccountRepository::MAX_SIGNUPS_PER_IP). NULL for accounts
-- made before this migration, or by an admin (accounts.php, create-account.php);
-- those don't count toward the cap. Shown to superadmins on accounts.php.
--
-- Apply BEFORE deploying the code that goes with it: without the column,
-- creating an account fails and the Accounts page doesn't load.

ALTER TABLE accounts
    ADD COLUMN created_ip VARCHAR(45) NULL DEFAULT NULL AFTER created_at,
    ADD INDEX idx_accounts_created_ip (created_ip);

-- Verify after applying:
--   SHOW COLUMNS FROM accounts LIKE 'created_ip';
