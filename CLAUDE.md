# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

webOS App Museum II - A PHP backend and web interface serving as a historical archive of Palm/HP webOS mobile applications. The project preserves apps from the defunct HP/Palm App Catalog (shutdown January 2015).

**Live site:** https://appcatalog.webosarchive.org

## Development Setup

**Requirements:**
- nginx with PHP-FPM
- PHP with PDO MySQL extension
- MySQL/MariaDB database

**Configuration:**
1. Copy `WebService/config-example.php` to `WebService/config.php`
2. Configure database credentials (db_host, db_name, db_user, db_pass)
3. Configure external hosts (image_host, package_host)

**No build system or package manager** - Pure PHP.

**No automated tests** - Manual testing via browser or direct API calls.

## Architecture

### Database Schema

App data is stored in MySQL. Key tables:

| Table | Purpose |
|-------|---------|
| `apps` | Core app data (title, author, category, device flags) |
| `app_metadata` | Extended metadata (description, version, pricing) |
| `app_images` | Screenshots and thumbnails |
| `app_relationships` | Bidirectional related apps links |
| `categories` | Category definitions with display order |
| `authors` | Vendor/author information |
| `download_logs` | Download tracking |
| `update_check_logs` | Update check tracking |

**App Status Values:**
- `active` - Main catalog (includes all available apps)
- `missing` - Apps needing IPKs
- `archived` - Historical reference only

**Content Flags:**
- `post_shutdown` - Community-created apps after platform EOL
- `adult` - Adult content

### Repository Layer (includes/)

| File | Purpose |
|------|---------|
| `Database.php` | PDO singleton connection |
| `AppRepository.php` | App queries (search, filter, CRUD, related apps) |
| `MetadataRepository.php` | Detailed app metadata and images |
| `LogRepository.php` | Download/update logging and reports |
| `AccountRepository.php` | Accounts, roles, and device/web tokens (issue, verify, refresh, revoke); the username rules (`usernameError()`: 3-32 characters, starting with a letter, since the username is also the webOS Chat screen name); webOS Chat pass phrases (`chatKey()`, `newChatKey()`: three words from `chat-words.txt`, the EFF short word list, stored as is in `accounts.chat_key`, migration 0012); sign-up limits per IP (`MAX_SIGNUP_ATTEMPTS_PER_HOUR`, `MAX_SIGNUPS_PER_IP`; IPv6 counts per /64), backed by `accounts.created_ip` (migration 0019; NULL for older and admin-made accounts) |
| `CatalogLock.php` | Catalog read-only mode for maintenance: an empty flag file at `WebService/__rateLimit/catalog-read-only`, not a database row, so it survives a restore. See Admin UI |
| `SecretsRepository.php` | Secrets vault (migration 0016) behind `admin/secrets.php`: signing keys, client IDs etc. for trusted community leaders to carry on the project. Each entry (name, notes, file up to 1 MB) is encrypted with a key derived from a shared vault password (Argon2id + secretbox); neither the password nor the key is stored, `secrets_vault.verifier` proves a password right. `rekey()` re-encrypts everything under a new password. Writes re-check the key with the vault row locked. Every unlock/view/download/change goes to `secrets_access_log` |
| `StorageRepository.php` | Per-account app KV storage backing `storage.php` (revisions, quota enforcement, account-deletion cascade via `deleteAccount()`) |
| `UserMapRepository.php` | Opt-in webOS user map (migration 0013: `accounts.map_opt_in_at` / `map_precision`, `geo_ip_cache`, `geo_place_cache`). An account's location is the IP of its devices' newest update check since opting in (`update_check_logs.client_id` = nduid = `account_tokens.device_id`, last 12 months), geolocated by the same service as `reports/getgeodata.php`, then published only as a named place: the nearest large city from `large-cities.tsv` (GeoNames 100k+, rebuilt by `scripts/build-large-cities.php`), or a state/country center from OSM Nominatim. Never the IP's own coordinates |

### API Endpoints (WebService/)

| Endpoint | Rate Limit | Purpose |
|----------|------------|---------|
| `getSearchResults.php` | 300/hour | App/author search |
| `getMuseumMaster.php` | 120/hour | Catalog listing. `provides=` filters by app feature for the App Catalog "Find More…" searches (Exhibition → `dockMode`, Just Type → `universalSearch`, Accounts → `connector/<CAPABILITY>`, e.g. `connector/CONTACTS`); comma-separated, an app matches any of them. Backed by `app_metadata.dock_mode` / `universal_search` / `connectors` (migration 0010), curated in `metadata-edit.php` under "Features"; `getMuseumDetails.php` composes `attributes.provides.{dockMode,universalSearch,connectors}` from the same columns, so the imported `attributes` JSON blob is no longer authoritative for those |
| `getMuseumDetails.php` | 200/hour | App details with related apps |
| `countAppDownload.php` | — | Logs a download to `download_logs` (no body returned). Accepts a numeric Museum ID (web) or a package Application ID (device clients); anything that doesn't resolve to a catalog app is dropped, which is what keeps scanner probes (`?appid=.env.local`) out of the logs |
| `getLatestVersionInfo.php` | — | Update check; museum app reads `0.json`, other apps read `getMuseumDetails.php` |
| `device.php` | 240/hour; `createDeviceAccount` also 4 attempts/hour and 5 accounts per IP | webOS Account backend: HP-shaped device methods (`createDeviceAccount`, `authenticateFromDevice`, …), the token-authenticated profile-editor surface (`getAccountInfoAggregate`, `isUserValid`, `updateAccountInfo`, `changeEmailAddress`, `changePassword`, `assignDeviceName`, `updateUsername`) behind Settings → Accounts, plus plain-JSON web/PWA auth (`authenticateWeb` — takes an optional `device_name` so a browser session reads as `PWA-<name>` rather than a phantom device, `refreshToken`, `deauthenticate`), `getChatCredentials` (webOS Chat sign-in for webOS CE / Lunacy: `{screenName, chatKey, server, port}`, making the pass phrase on first call; 409 `username_required` while the username fails `usernameError()`, e.g. a device account still named after its email; bearer token like `getAccountInfo`) and `getAccountInfo` (live `{username, email, display_name}` for SDK clients — bearer token via `Authorization: PalmAuth token=…`, same convention as `storage.php`; bypasses the on-device db8 profile cache, see `webos-common/AppStorage`'s `useDeviceAccount`/`getAccountInfo`). Sets its own CORS headers — see README "CORS" for the required nginx exemption |
| `getUserMap.php` | 120/hour | Opted-in users as a GeoJSON FeatureCollection (`username`, `place`, `precision`, `last_seen`) for a community user map. Requires `user_map_api_key` from config (`X-Api-Key` header or `?key=`); off (503) when that key is empty |
| `storage.php` | 600/hour + per-account | Cloud app storage: per-account, per-app KV sync (`?m=get/getAll/list/set/setMany/delete/usage`). Auth via `Authorization: PalmAuth token=…` resolved by `AccountRepository::verifyDeviceToken()`; quotas from `storage_*` config keys; values are opaque client-scrambled blobs. Client SDK: `webos-common/AppStorage`. Sets its own CORS headers |

**`download_logs.source`** identifies the client: web frontend (unset/`app`), on-device Museum app (`webos` / `luneos`), and the patched HP first-party clients (`webos-appcatalog-enyo` for TouchPad, `webos-appcatalog-mojo` for phones). Use these to separate device installs from web in most-downloaded reports.

The patched HP clients also self-update from static manifests at the domain root — `appcatalog-touchpad.json` and `appcatalog-phones.json` (latest `version`, `versionNote`, IPK `filename`) — served over **HTTP** as a compatibility fallback for stock devices that haven't taken the community OTA. Devices running the OTA have TLS 1.3 / full modern HTTPS support.

**Sort Options** (for `getMuseumMaster.php` and web frontend):
- `recent` (default) - By `app_metadata.last_modified_time` descending. This is the date of the app's latest change, including our own fixes; the catalog's historical date is `app_metadata.last_historical_update` (migration 0014, read-only in the admin UI, NULL when unknown, set by `MetadataRepository::upsert()` only when the row is first created)
- `alpha` - Alphabetical by title
- `recommended` - By `apps.recommendation_order` descending

### Admin UI (admin/)

CRUD interface for managing catalog data. Security is app-level: login (`admin/login.php`, rate-limited + generic error message) plus capability gating (`includes/Capabilities.php`) and CSRF protection (Referer header validation in `includes/security.php`, token-based on sensitive forms). nginx basic auth in front of `/admin` is supported (see INSTALL.md) but is an optional extra layer, not assumed active — it's intentionally disabled on the live deployment.

| Page | Purpose |
|------|---------|
| `index.php` | Dashboard with catalog stats + recently updated apps; requires `apps.edit`, otherwise redirects to `stats.php` |
| `stats.php` | Read-only version of the Dashboard (same numbers, no edit links) for logged-in accounts without `apps.edit`, e.g. `developer` or the read-only `viewer` role |
| `apps.php` | App list with search/filter/sort (by title, recommendation, or ID) |
| `app-edit.php` | Create/edit apps (includes recommendation_order) |
| `logs.php` | Download/update-check logs incl. IP address; requires `logs.view`, otherwise redirects to `logs-basic.php` |
| `logs-basic.php` | Same log data minus the IP column, for accounts without `logs.view` (e.g. `viewer`) |
| `metadata-edit.php` | Edit extended metadata, screenshots, lastModifiedTime, and the "Features" flags (dock mode, universal search, Synergy connector capabilities) behind the catalog's "Find More…" searches |
| `account.php` | Self-service for the signed-in account: change username/password, list its signed-in devices and browsers (`account_tokens`) (device ID hidden until revealed) and sign out one or all of them, see or replace the webOS Chat pass phrase (only once the username passes `usernameError()`), download or delete this account's app storage data (see StorageRepository), opt in or out of the webOS user map and pick its precision (nearest large city / state / country; see UserMapRepository) |
| `accounts.php` | Superadmin account management: create accounts, assign/remove roles (`accounts.manage`), enable/disable, reset passwords, delete (once disabled). Admins (`roles.assign`) get a reduced version: they can only add/remove the roles in `Capabilities::ASSIGNABLE_ROLES` (curator, developer, viewer), and make password reset links (`accounts.resetlink`), on accounts holding no other role |
| `reset-password.php` | Public page behind a reset link from `accounts.php`. Links are signed, not stored (`AccountRepository::passwordResetToken()`): they last 24 hours and die on any password or role change |
| `secrets.php` | Secrets vault: needs `secrets.view` (`trustee` role or superadmin) plus the shared vault password to unlock; `secrets.manage` (superadmin) adds/edits/deletes entries and sets or changes the vault password. While unlocked, the session holds the key sealed with a wrapping key that lives only in the `WOSVAULT` cookie (HttpOnly, SameSite=Strict); it locks after 10 idle minutes, on Lock/logout, or when the password changes. Wrong passwords are throttled per account (5 per 15 min) |
| `vendors.php` | Manage vendors (`authors.manage`); underlying table is still `authors` |

**Catalog read-only mode:** a superadmin switches it on the Dashboard (`catalog.readonly` capability). While on, `admin_block_catalog_writes()` rejects POSTs and `?action=` GETs for everyone else on `app-edit.php`, `metadata-edit.php`, `app-images.php`, `app-claim.php`, `categories.php`, `vendors.php` and `ipk-manager.php`; any new page that changes catalog data must call it too. Accounts, app storage and logs are not affected, and superadmins can still edit.

### Web Interface

- `showMuseum.php` - Browsable catalog with categories/search
- `showMuseumDetails.php` - App detail page with lightbox screenshots
- `app/index.php` - `/app/<title>` search redirect
- `author/index.php` - `/author/<name>` profile page
- `downloadProxy.php` - HTTPS proxy for HTTP package downloads
- `feed.php` - RSS 2.0 "What's New" feed: apps in `recent` order (`app_metadata.last_modified_time`), so new and updated apps both appear; `?count=` (max 100), `?adult=1`. Backed by `AppRepository::getRecentChanges()`

### Public Archive Export

`scripts/export-archive.php <output-dir>` writes a dated bundle of the app records for preservation (one JSON file per app, CSV, SQLite, README, manifest), run from cron and uploaded to archive.org by hand. It holds no user data: only the tables and columns named in its `$EXPORT` list leave the database. A new column on an exported table raises a warning until it's added to `$EXPORT` or `$EXCLUDED_COLUMNS`, but a new table of app records must be added by hand. The bundle's README, which explains the fields, is written by the script, so update it there.

### Rate Limiting

File-based tracking per IP *per endpoint* in `__rateLimit/` (`<ip>.<script>.json`), so one endpoint's traffic never counts against another's cap.

```php
checkRateLimit(60, 3600);  // 60 requests per hour
```

### Protocol Handling

Devices running the community OTA have TLS 1.3 / full modern HTTPS support; new APIs should be HTTPS-only. HTTP serving of packages/manifests is retained only as a compatibility fallback for stock devices without the OTA. Downloads are proxied through `downloadProxy.php` to serve HTTP-hosted content to HTTPS web users.

## External Dependencies (configured in config.php)

- **image_host** - Icons and screenshots
- **package_host** - IPK packages (served over HTTP for stock pre-OTA devices)
- **storage_host** - Base URL for the app-storage + web-auth endpoints (public via `getConfig.php`)
- **user_map_api_key** - Secret key for `getUserMap.php`; empty disables it
- **signup_unlimited_ips** - Dev/test IPs exempt from the sign-up limits in `device.php`
- **storage_**\* - App-storage quota/throttle keys enforced by `storage.php` (see `config-example.php`; omitted keys fall back to built-in defaults)
