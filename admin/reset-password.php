<?php
/**
 * Set a new password from a reset link (made on accounts.php). Public: the
 * signed token in the link is the only credential. It expires, and stops
 * working once used; see AccountRepository::passwordResetToken().
 */
require_once __DIR__ . '/includes/security.php';

// The link is a credential: keep it out of caches and other sites' logs.
// Not 'no-referrer', since security.php's CSRF check needs our own Referer.
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

$repo    = new AccountRepository();
$token   = $_POST['token'] ?? $_GET['token'] ?? '';
$account = $repo->accountForResetToken($token);
$error   = '';
$done    = false;

if ($account && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $new     = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');
    if (!csrf_validate()) {
        $error = 'Your session expired. Please try again.';
    } elseif (strlen($new) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif ($new !== $confirm) {
        $error = 'Passwords do not match.';
    } else {
        $repo->setPassword($account['id'], $new);
        $done = true;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset password - webOS Catalog</title>
    <link rel="stylesheet" href="assets/admin.css">
</head>
<body>
    <div style="max-width:380px;margin:8vh auto;padding:0 16px;">
        <div class="card">
            <div class="card-header"><h2>Reset password</h2></div>
            <div class="card-body">
                <?php if ($done): ?>
                <div class="alert alert-success">Your password has been changed.</div>
                <p>Use it the next time you sign in on a device or <a href="login.php">on this site</a>.</p>
                <?php elseif (!$account): ?>
                <div class="alert alert-error">This link has expired or has already been used.</div>
                <p>Ask an admin for a new one.</p>
                <?php else: ?>
                <?php if ($error): ?><div class="alert alert-error"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
                <p>Choose a new password for <strong><?php echo htmlspecialchars($account['username']); ?></strong>.</p>
                <form method="post" action="reset-password.php">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="token" value="<?php echo htmlspecialchars($token, ENT_QUOTES); ?>">
                    <input type="hidden" autocomplete="username" value="<?php echo htmlspecialchars($account['username'], ENT_QUOTES); ?>">
                    <div class="form-group">
                        <label for="new_password">New password</label>
                        <input type="password" id="new_password" name="new_password" minlength="8" required autofocus autocomplete="new-password">
                    </div>
                    <div class="form-group">
                        <label for="confirm_password">Confirm new password</label>
                        <input type="password" id="confirm_password" name="confirm_password" minlength="8" required autocomplete="new-password">
                    </div>
                    <button type="submit" class="btn btn-primary">Set password</button>
                </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</body>
</html>
