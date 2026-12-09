<?php
/**
 * My Account — self-service password change for the signed-in user.
 * Any logged-in account may change its own password (no special capability),
 * see or replace its webOS Chat pass phrase, and opt in to the webOS user map.
 */
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/../includes/StorageRepository.php';
require_once __DIR__ . '/../includes/UserMapRepository.php';
require_once __DIR__ . '/../includes/ReviewRepository.php';
$pageTitle = 'My Account';

$repo        = new AccountRepository();
$storageRepo = new StorageRepository();
$mapRepo     = new UserMapRepository(include __DIR__ . '/../WebService/config.php');
$me      = current_account();
$errors  = [];
$usernameErrors = [];
$storageErrors = [];
$chatErrors = [];
$mapErrors = [];
$success = '';
$usernameSuccess = '';
$storageSuccess = '';
$chatSuccess = '';
$mapSuccess = '';

// Self-service data export (app storage is opaque, client-scrambled blobs -
// see StorageRepository's docblock - so this hands back exactly what's
// stored, not human-readable values). Handled before any HTML output so the
// response can be a raw file download instead of a page render.
if (isset($_GET['export_storage'])) {
    $safeUsername = preg_replace('/[^A-Za-z0-9._-]/', '_', $me['username']);
    header('Content-Type: application/json');
    header('Content-Disposition: attachment; filename="app-storage-' . $safeUsername . '.json"');
    echo json_encode([
        'account'     => $me['username'],
        'exported_at' => date('c'),
        'apps'        => $storageRepo->getAllForAccount($me['id']),
    ], JSON_PRETTY_PRINT);
    exit;
}

$storageUsage = $storageRepo->usage($me['id'])['account'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'change_username') {
    if (!csrf_validate()) {
        $usernameErrors[] = 'Your session expired. Please try again.';
    } else {
        $newUsername = trim((string)($_POST['username'] ?? ''));

        if ($newUsername === (string)$me['username']) {
            $usernameErrors[] = 'That is already your username.';
        } elseif ($err = AccountRepository::usernameError($newUsername)) {
            $usernameErrors[] = ($err === 'USERNAME_RESERVED')
                ? 'That username is reserved.'
                : 'Usernames must be 3-32 characters: letters, numbers, ".", "_" or "-", starting with a letter.';
        } elseif ($repo->usernameTaken($newUsername, $me['id'])) {
            $usernameErrors[] = 'That username is already taken.';
        } else {
            $repo->updateProfile($me['id'], ['username' => $newUsername]);
            // Redirect (rather than re-render) so header.php's separate
            // current_account() call re-reads the new username instead of
            // returning its already-cached (stale) copy for this request.
            header('Location: account.php?username_changed=1');
            exit;
        }
    }
}

if (isset($_GET['username_changed'])) {
    $usernameSuccess = 'Your username has been changed.';
}

// webOS Chat: the username is the screen name, so an account whose username
// fails the rules (a device account still named after its email) has to pick
// one first; usernameError() is the same check the OSCAR server relies on.
$chatReady = AccountRepository::usernameError($me['username']) === null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'new_chat_key') {
    if (!csrf_validate()) {
        $chatErrors[] = 'Your session expired. Please try again.';
    } elseif (!$chatReady) {
        $chatErrors[] = 'Choose a username first.';
    } else {
        $repo->newChatKey($me['id']);
        header('Location: account.php?chat_key_changed=1');
        exit;
    }
}

if (isset($_GET['chat_key_changed'])) {
    $chatSuccess = 'You have a new pass phrase. Devices signed in with the old one need the new one.';
}

$chatKey = $chatReady ? $repo->chatKey($me['id']) : null;

// webOS user map: the map shows the username, so (as with chat) an account
// still named after its email has to pick a username before it can opt in.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'user_map') {
    $optIn     = !empty($_POST['map_opt_in']);
    $precision = (string)($_POST['map_precision'] ?? '');
    if (!csrf_validate()) {
        $mapErrors[] = 'Your session expired. Please try again.';
    } elseif ($optIn && !$chatReady) {
        $mapErrors[] = 'Choose a username first.';
    } elseif (!in_array($precision, UserMapRepository::PRECISIONS, true)) {
        $mapErrors[] = 'Choose how precise your location should be.';
    } else {
        $mapRepo->saveSettings($me['id'], $optIn, $precision);
        header('Location: account.php?map_saved=1');
        exit;
    }
}

if (isset($_GET['map_saved'])) {
    $mapSuccess = 'Your user map settings have been saved.';
}

$mapSettings = $mapRepo->settings($me['id']);
$mapLocation = $mapSettings['opted_in'] ? $mapRepo->locate($me['id']) : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'change_password') {
    if (!csrf_validate()) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        $current = (string)($_POST['current_password'] ?? '');
        $new     = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');

        if (!$repo->verifyLogin($me['username'], $current)) {
            $errors[] = 'Your current password is incorrect.';
        }
        if (strlen($new) < 8) {
            $errors[] = 'New password must be at least 8 characters.';
        }
        if ($new !== $confirm) {
            $errors[] = 'New passwords do not match.';
        }
        if ($new === $current && empty($errors)) {
            $errors[] = 'New password must be different from your current one.';
        }
        if (empty($errors)) {
            $repo->setPassword($me['id'], $new);
            $success = 'Your password has been changed.';
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_storage') {
    if (!csrf_validate()) {
        $storageErrors[] = 'Your session expired. Please try again.';
    } else {
        // deleteAccount() here just means "every account_app_storage row for
        // this account_id" - it's the same method AccountRepository::deleteAccount()
        // calls as part of a full account deletion; the account itself is untouched.
        $storageRepo->deleteAccount($me['id']);
        header('Location: account.php?storage_deleted=1');
        exit;
    }
}

if (isset($_GET['storage_deleted'])) {
    $storageSuccess = 'Your app storage data has been deleted.';
}

// My reviews: ratings/reviews posted from devices. Delete is scoped to this
// account in the repository, so a posted id can't reach anyone else's review.
$reviewRepo    = new ReviewRepository();
$reviewErrors  = [];
$reviewSuccess = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_review') {
    if (!csrf_validate()) {
        $reviewErrors[] = 'Your session expired. Please try again.';
    } elseif (!$reviewRepo->deleteOwnById((int)($_POST['review_id'] ?? 0), $me['id'])) {
        $reviewErrors[] = 'That review no longer exists.';
    } else {
        header('Location: account.php?review_deleted=1#reviews');
        exit;
    }
}
if (isset($_GET['review_deleted'])) {
    $reviewSuccess = 'Your review has been deleted.';
}
$myReviews = $reviewRepo->listByAccount($me['id']);

// Signed-in devices: one account_tokens row per device or browser (see
// AccountRepository::issueDeviceToken). Names come from the device itself
// (assignDeviceName), so they aren't editable here. Every action is scoped to
// this account in the repository, so a posted device_id can't reach another's.
$deviceErrors  = [];
$deviceSuccess = '';
$deviceAction  = $_POST['action'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array($deviceAction, ['revoke_device', 'revoke_all_devices'], true)) {
    $deviceId = (string)($_POST['device_id'] ?? '');
    if (!csrf_validate()) {
        $deviceErrors[] = 'Your session expired. Please try again.';
    } elseif ($deviceAction === 'revoke_device') {
        if (!$repo->revokeDevice($me['id'], $deviceId)) {
            $deviceErrors[] = 'That device is no longer signed in.';
        } else {
            header('Location: account.php?device_revoked=1#devices');
            exit;
        }
    } else {
        $repo->revokeAllDevices($me['id']);
        header('Location: account.php?devices_revoked=1#devices');
        exit;
    }
}

if (isset($_GET['device_revoked'])) {
    $deviceSuccess = 'The device has been signed out. It will need to sign in again to use your webOS Account.';
} elseif (isset($_GET['devices_revoked'])) {
    $deviceSuccess = 'All devices and browsers have been signed out.';
}

$devices = $repo->devicesForAccount($me['id']);

include 'includes/header.php';
?>

<div class="page-header">
    <h1>My Account</h1>
</div>

<p style="color:#777;font-size:13px;">Signed in as <strong><?php echo htmlspecialchars($me['username']); ?></strong>.</p>

<div class="card-grid">

<div class="card">
    <div class="card-header"><h2>Change Username</h2></div>
    <div class="card-body">
        <?php if ($usernameSuccess): ?>
        <div class="alert alert-success"><?php echo htmlspecialchars($usernameSuccess); ?></div>
        <?php endif; ?>
        <?php if (!empty($usernameErrors)): ?>
        <div class="alert alert-error">
            <?php foreach ($usernameErrors as $e): ?><?php echo htmlspecialchars($e); ?><br><?php endforeach; ?>
        </div>
        <?php endif; ?>
        <form method="post" autocomplete="off">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="change_username">
            <div class="form-group">
                <label>Username</label>
                <input type="text" name="username" value="<?php echo htmlspecialchars($me['username']); ?>" required minlength="3" maxlength="32">
                <small>3-32 letters, numbers, ".", "_" or "-", starting with a letter. It is also your webOS Chat screen name. NOTE: this will not take effect on-device until you open the Accounts app, then edit and save your account.</small>
            </div>
            <button type="submit" class="btn btn-primary">Change Username</button>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header"><h2>webOS Chat</h2></div>
    <div class="card-body">
        <?php if ($chatSuccess): ?>
        <div class="alert alert-success"><?php echo htmlspecialchars($chatSuccess); ?></div>
        <?php endif; ?>
        <?php if (!empty($chatErrors)): ?>
        <div class="alert alert-error">
            <?php foreach ($chatErrors as $e): ?><?php echo htmlspecialchars($e); ?><br><?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php if (!$chatReady): ?>
        <p style="font-size:13px;margin-top:0;">To use webOS Chat, choose a username above. Your username is your chat screen name, so it can't be your email address.</p>
        <?php else: ?>
        <p style="font-size:13px;margin-top:0;"><strong>webOS CE and Lunacy:</strong> nothing to set up. Your device signs in to chat with your webOS Account.</p>
        <p style="font-size:13px;"><strong>Older webOS devices:</strong> in Accounts, add an AOL account with your screen name and pass phrase.</p>
        <div class="form-group">
            <label>Screen name</label>
            <div style="font-size:16px;"><code><?php echo htmlspecialchars($me['username']); ?></code></div>
        </div>
        <?php if ($chatKey !== null): ?>
        <div class="form-group">
            <label>Pass phrase</label>
            <div style="font-size:16px;"><code><?php echo htmlspecialchars($chatKey); ?></code></div>
            <small>Spaces are optional, and capital letters at the start of words are fine. It's only for chat and is never your account password, so it's safe to keep on an old device.</small>
        </div>
        <?php endif; ?>
        <form method="post"<?php echo $chatKey !== null ? " onsubmit=\"return confirm('Make a new pass phrase? Devices signed in with the old one will need the new one.');\"" : ''; ?>>
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="new_chat_key">
            <button type="submit" class="btn btn-primary"><?php echo $chatKey !== null ? 'New Pass Phrase' : 'Create Pass Phrase'; ?></button>
        </form>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <div class="card-header"><h2>webOS User Map</h2></div>
    <div class="card-body">
        <?php if ($mapSuccess): ?>
        <div class="alert alert-success"><?php echo htmlspecialchars($mapSuccess); ?></div>
        <?php endif; ?>
        <?php if (!empty($mapErrors)): ?>
        <div class="alert alert-error">
            <?php foreach ($mapErrors as $e): ?><?php echo htmlspecialchars($e); ?><br><?php endforeach; ?>
        </div>
        <?php endif; ?>
        <p style="font-size:13px;margin-top:0;">Put yourself on a community map of webOS users around the world. The map shows your username and the place below, never your exact location. Your location is estimated from your internet address when a device signed in to your webOS Account checks for app updates, and only checks made after you opt in are used.</p>
        <?php if (!$chatReady): ?>
        <p style="font-size:13px;">To join the map, choose a username above. The map shows your username, so it can't be your email address.</p>
        <?php endif; ?>
        <form method="post">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="user_map">
            <div class="form-group">
                <label style="font-weight:normal;">
                    <input type="checkbox" name="map_opt_in" value="1"<?php echo $mapSettings['opted_in'] ? ' checked' : ''; ?><?php echo $chatReady ? '' : ' disabled'; ?>>
                    Show me on the webOS user map
                </label>
            </div>
            <div class="form-group">
                <label>Show my location as</label>
                <?php foreach (['city' => 'Nearest large city', 'state' => 'State or province only', 'country' => 'Country only'] as $value => $text): ?>
                <label style="font-weight:normal;display:block;">
                    <input type="radio" name="map_precision" value="<?php echo $value; ?>"<?php echo $mapSettings['precision'] === $value ? ' checked' : ''; ?>>
                    <?php echo $text; ?>
                </label>
                <?php endforeach; ?>
            </div>
            <?php if ($mapSettings['opted_in']): ?>
            <p style="color:#777;font-size:13px;">
                <?php if ($mapLocation): ?>
                Currently shown at <strong><?php echo htmlspecialchars($mapLocation['place']); ?></strong> (as of <?php echo htmlspecialchars($mapLocation['last_seen']); ?>).
                <?php if ($mapLocation['precision'] !== $mapSettings['precision']): ?>
                Your <?php echo $mapSettings['precision'] === 'city' ? 'city' : 'state'; ?> couldn't be worked out, so a less precise location is used.
                <?php endif; ?>
                <?php else: ?>
                Not on the map yet. You'll appear after a device signed in to your webOS Account checks for app updates.
                <?php endif; ?>
            </p>
            <?php endif; ?>
            <button type="submit" class="btn btn-primary">Save</button>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-header"><h2>Change Password</h2></div>
    <div class="card-body">
        <?php if ($success): ?>
        <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>
        <?php if (!empty($errors)): ?>
        <div class="alert alert-error">
            <?php foreach ($errors as $e): ?><?php echo htmlspecialchars($e); ?><br><?php endforeach; ?>
        </div>
        <?php endif; ?>
        <form method="post" autocomplete="off">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="change_password">
            <div class="form-group">
                <label>Current Password</label>
                <input type="password" name="current_password" autocomplete="current-password" required>
            </div>
            <div class="form-group">
                <label>New Password</label>
                <input type="password" name="new_password" autocomplete="new-password" required minlength="8">
                <small>At least 8 characters.</small>
            </div>
            <div class="form-group">
                <label>Confirm New Password</label>
                <input type="password" name="confirm_password" autocomplete="new-password" required minlength="8">
            </div>
            <button type="submit" class="btn btn-primary">Change Password</button>
        </form>
    </div>
</div>

<div class="card" id="devices">
    <div class="card-header"><h2>Signed-in Devices</h2></div>
    <div class="card-body">
        <?php if ($deviceSuccess): ?>
        <div class="alert alert-success"><?php echo htmlspecialchars($deviceSuccess); ?></div>
        <?php endif; ?>
        <?php if (!empty($deviceErrors)): ?>
        <div class="alert alert-error">
            <?php foreach ($deviceErrors as $e): ?><?php echo htmlspecialchars($e); ?><br><?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php if (empty($devices)): ?>
        <p style="color:#777;font-size:13px;margin-top:0;">No devices or browsers are signed in to your webOS Account.</p>
        <?php else: ?>
        <p style="color:#777;font-size:13px;margin-top:0;">Devices and browsers signed in to your webOS Account. Sign out any you no longer use or don't recognize; a signed-out device has to sign in again with your password.</p>
        <?php foreach ($devices as $d): ?>
        <?php
            $model   = (string)($d['device_model'] ?? '');
            $label   = ($d['device_name'] ?? '') ?: ($model ?: 'webOS device');
            $details = array_filter([$model, (string)($d['device_os'] ?? '')]);
            $expired = !empty($d['expires_at']) && strtotime($d['expires_at']) < time();
        ?>
        <div style="padding:12px 0;border-top:1px solid #eee;">
            <div><strong><?php echo htmlspecialchars($label); ?></strong><?php if ($expired): ?> <small style="color:#e74c3c;">(sign-in expired)</small><?php endif; ?></div>
            <?php if ($details): ?>
            <div style="color:#777;font-size:13px;"><?php echo htmlspecialchars(implode(' · ', $details)); ?></div>
            <?php elseif (!empty($d['user_agent'])): ?>
            <div style="color:#777;font-size:12px;word-break:break-word;"><?php echo htmlspecialchars($d['user_agent']); ?></div>
            <?php endif; ?>
            <div style="color:#777;font-size:13px;">
                Signed in <?php echo htmlspecialchars($d['created_at']); ?><?php if (!empty($d['last_seen_at'])): ?>, last seen <?php echo htmlspecialchars($d['last_seen_at']); ?><?php endif; ?>
            </div>
            <details style="font-size:13px;margin-top:4px;">
                <summary style="cursor:pointer;color:#777;">Show device ID</summary>
                <code style="word-break:break-all;"><?php echo htmlspecialchars($d['device_id']); ?></code>
            </details>
            <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px;">
                <form method="post" onsubmit="return confirm(<?php echo htmlspecialchars(json_encode('Sign out ' . $label . '? It will need to sign in again with your password.'), ENT_QUOTES); ?>);">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="revoke_device">
                    <input type="hidden" name="device_id" value="<?php echo htmlspecialchars($d['device_id']); ?>">
                    <button type="submit" class="btn btn-sm btn-danger">Sign Out</button>
                </form>
            </div>
        </div>
        <?php endforeach; ?>
        <?php if (count($devices) > 1): ?>
        <form method="post" style="padding-top:15px;border-top:1px solid #eee;" onsubmit="return confirm('Sign out every device and browser? Each will need to sign in again with your password.');">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="revoke_all_devices">
            <button type="submit" class="btn btn-danger">Sign Out All Devices</button>
        </form>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<div class="card" id="reviews">
    <div class="card-header"><h2>My Reviews</h2></div>
    <div class="card-body">
        <p style="color:#777;font-size:13px;margin-top:0;">
            <?php echo $myReviews ? number_format(count($myReviews)) . ' rating' . (count($myReviews) === 1 ? '' : 's') . ' posted from your devices.' : 'You have not rated any apps yet. Ratings are posted from the App Catalog on a signed-in device.'; ?>
        </p>
        <?php if ($reviewSuccess): ?>
        <div class="alert alert-success"><?php echo htmlspecialchars($reviewSuccess); ?></div>
        <?php endif; ?>
        <?php if (!empty($reviewErrors)): ?>
        <div class="alert alert-error">
            <?php foreach ($reviewErrors as $e): ?><?php echo htmlspecialchars($e); ?><br><?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php foreach ($myReviews as $r): ?>
        <div style="padding:10px 0;border-top:1px solid #eee;">
            <strong><?php echo htmlspecialchars($r['title']); ?></strong>
            &mdash; <?php echo str_repeat('&#9733;', (int)$r['score']) . str_repeat('&#9734;', 5 - (int)$r['score']); ?>
            <span style="color:#999;font-size:12px;">
                <?php echo htmlspecialchars(substr((string)($r['updated'] ?: $r['created']), 0, 10)); ?>
                <?php echo $r['is_anonymous'] ? ' &middot; anonymous' : ''; ?>
                <?php echo $r['status'] !== 'visible' ? ' &middot; ' . htmlspecialchars($r['status']) : ''; ?>
            </span>
            <?php if ((string)$r['comments'] !== ''): ?>
            <p style="margin:6px 0;font-size:13px;"><?php echo nl2br(htmlspecialchars($r['comments'])); ?></p>
            <?php endif; ?>
            <form method="post" style="margin:0;" onsubmit="return confirm('Delete your review of this app?');">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="delete_review">
                <input type="hidden" name="review_id" value="<?php echo (int)$r['id']; ?>">
                <button type="submit" class="btn btn-danger">Delete</button>
            </form>
        </div>
        <?php endforeach; ?>
    </div>
</div>

<div class="card">
    <div class="card-header"><h2>My App Storage Data</h2></div>
    <div class="card-body">
        <p style="color:#777;font-size:13px;margin-top:0;">
            <?php if ($storageUsage['keys'] > 0): ?>
            <?php echo number_format($storageUsage['keys']); ?> value<?php echo $storageUsage['keys'] === 1 ? '' : 's'; ?> stored, <?php echo number_format($storageUsage['bytes']); ?> bytes total.
            <?php else: ?>
            No app storage data on this account yet.
            <?php endif; ?>
        </p>
        <p style="color:#777;font-size:13px;">Stored values are client-scrambled blobs (not encrypted, but also not human-readable) — this downloads exactly what's stored, as JSON.</p>
        <a href="account.php?export_storage=1" class="btn btn-primary" <?php echo $storageUsage['keys'] > 0 ? '' : 'aria-disabled="true" style="pointer-events:none;opacity:0.5;"'; ?>>Download My Data</a>
        <?php if ($storageUsage['keys'] === 0): ?>
        <span style="color:#999;font-size:13px;">(No data stored)</span>
        <?php endif; ?>

        <?php if ($storageSuccess): ?>
        <div class="alert alert-success" style="margin-top:15px;"><?php echo htmlspecialchars($storageSuccess); ?></div>
        <?php endif; ?>
        <?php if (!empty($storageErrors)): ?>
        <div class="alert alert-error" style="margin-top:15px;">
            <?php foreach ($storageErrors as $e): ?><?php echo htmlspecialchars($e); ?><br><?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div style="margin-top:20px;padding-top:15px;border-top:1px solid #eee;">
            <p style="font-size:13px;"><strong>Warning:</strong> deleting this data is permanent. All apps that rely on it to sync settings, progress, or other state may misbehave, lose your place, or reset to defaults.</p>
            <form method="post" onsubmit="return confirm('Permanently delete all app storage data for this account? This cannot be undone.');">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="delete_storage">
                <button type="submit" class="btn btn-danger" <?php echo $storageUsage['keys'] > 0 ? '' : 'disabled'; ?>>Delete My Data</button>
                <?php if ($storageUsage['keys'] === 0): ?>
                <span style="color:#999;font-size:13px;">(No data stored)</span>
                <?php endif; ?>
            </form>
        </div>
    </div>
</div>

</div>

<?php include 'includes/footer.php'; ?>
