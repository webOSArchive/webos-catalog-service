<?php
/**
 * Accounts Management (Phase 1)
 *
 * Create/provision accounts, assign roles, enable/disable, reset passwords.
 * Requires the 'accounts.manage' capability (superadmin). Accounts are
 * admin-provisioned only - there is no web self-signup.
 *
 * 'roles.assign' (admin) opens a reduced version: the account list plus
 * adding/removing the roles below admin (Capabilities::ASSIGNABLE_ROLES).
 * 'accounts.resetlink' (admin) adds password reset links for those accounts.
 */
require_once __DIR__ . '/includes/security.php';
$pageTitle = 'Accounts';
admin_require_any(['accounts.manage', 'roles.assign']);

$repo   = new AccountRepository();
$me     = current_account();
$canManage = admin_has_capability('accounts.manage');
$myRoles   = $repo->getRoleNames($me['id']);
$roles     = Capabilities::assignableRoles($myRoles);
$errors = [];
$success = '';
$resetLink = '';

// What accounts without 'accounts.manage' may do, on accounts below their own.
$limitedActions = [];
if (admin_has_capability('roles.assign')) {
    array_push($limitedActions, 'add_role', 'remove_role');
}
if (admin_has_capability('accounts.resetlink')) {
    $limitedActions[] = 'reset_link';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!csrf_validate()) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        $action = $_POST['action'];
        $targetId = (int)($_POST['account_id'] ?? 0);

        if (!$canManage && !in_array($action, $limitedActions, true)) {
            $errors[] = 'Only a superadmin can do that.';
        } elseif (!$canManage && !$repo->findById($targetId)) {
            $errors[] = 'Account not found.';
        } elseif (!$canManage && !Capabilities::canManageAccount($myRoles, $repo->getRoleNames($targetId))) {
            $errors[] = "Only a superadmin can change this account.";
        } elseif ($action === 'create') {
            $username = trim($_POST['username'] ?? '');
            $email    = trim($_POST['email'] ?? '');
            $password = (string)($_POST['password'] ?? '');
            $role     = $_POST['role'] ?? '';

            if ($username === '') {
                $errors[] = 'Username is required.';
            } elseif ($err = AccountRepository::usernameError($username)) {
                $errors[] = ($err === 'USERNAME_RESERVED')
                    ? 'That username is reserved.'
                    : 'Usernames must be 3-32 characters: letters, numbers, ".", "_" or "-", starting with a letter.';
            }
            if (strlen($password) < 8) {
                $errors[] = 'Password must be at least 8 characters.';
            }
            if (!in_array($role, $roles, true)) {
                $errors[] = 'Please choose a valid role.';
            }
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'Email address is not valid.';
            }
            if (empty($errors)) {
                try {
                    $id = $repo->create([
                        'username'     => $username,
                        'password'     => $password,
                        'email'        => $email !== '' ? $email : null,
                        'display_name' => $username,
                        'status'       => 'active',
                    ]);
                    // create() already added the baseline 'viewer' role.
                    $repo->assignRole($id, $role);
                    $success = "Created account '{$username}'.";
                } catch (PDOException $e) {
                    $errors[] = ($e->getCode() == 23000)
                        ? 'That username or email already exists.'
                        : 'Database error: ' . $e->getMessage();
                }
            }
        } elseif ($action === 'set_status') {
            $status = $_POST['status'] ?? '';
            if (!in_array($status, ['active', 'disabled'], true)) {
                $errors[] = 'Invalid status.';
            } elseif ($targetId === (int)$me['id']) {
                $errors[] = 'You cannot change your own account status.';
            } else {
                $repo->setStatus($targetId, $status);
                $success = 'Account status updated.';
            }
        } elseif ($action === 'reset_password') {
            $password = (string)($_POST['password'] ?? '');
            if (strlen($password) < 8) {
                $errors[] = 'Password must be at least 8 characters.';
            } else {
                $repo->setPassword($targetId, $password);
                $success = 'Password reset.';
            }
        } elseif ($action === 'reset_link') {
            $target = $repo->findById($targetId);
            $token  = $target ? $repo->passwordResetToken($targetId) : null;
            if (!$target) {
                $errors[] = 'Account not found.';
            } elseif ($token === null) {
                $errors[] = 'Reset links only work for active accounts that already have a password.';
            } else {
                // security.php marks the cookie secure on HTTPS, including behind a proxy.
                $resetLink = (session_get_cookie_params()['secure'] ? 'https' : 'http') . '://'
                    . $_SERVER['HTTP_HOST'] . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/')
                    . '/reset-password.php?token=' . $token;
                $resetLinkFor = $target['username'];
            }
        } elseif ($action === 'add_role') {
            $role = $_POST['role'] ?? '';
            if (!in_array($role, $roles, true)) {
                $errors[] = 'Invalid role.';
            } else {
                $repo->assignRole($targetId, $role);
                $success = 'Role added.';
            }
        } elseif ($action === 'remove_role') {
            $role = $_POST['role'] ?? '';
            if ($targetId === (int)$me['id']) {
                $errors[] = 'You cannot change your own roles (ask another superadmin).';
            } elseif (!in_array($role, $roles, true)) {
                $errors[] = 'Invalid role.';
            } else {
                $repo->removeRole($targetId, $role);
                $success = 'Role removed.';
            }
        } elseif ($action === 'delete') {
            // Two-step safety: an account must be disabled before it can be deleted.
            $target = $repo->findById($targetId);
            if ($targetId === (int)$me['id']) {
                $errors[] = 'You cannot delete your own account.';
            } elseif (!$target) {
                $errors[] = 'Account not found.';
            } elseif ($target['status'] !== 'disabled') {
                $errors[] = 'Disable the account before deleting it.';
            } else {
                $repo->deleteAccount($targetId);
                $success = "Deleted account '" . $target['username'] . "'.";
            }
        }
    }
}

$accounts  = $repo->listAccounts();
$signupIps = $canManage ? $repo->signupIps() : [];

include 'includes/header.php';
?>

<div class="page-header">
    <h1>Accounts</h1>
</div>

<?php if ($success): ?>
<div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
<?php endif; ?>
<?php if ($resetLink): ?>
<!-- A card, not an .alert: admin.js removes alerts after 5 seconds. -->
<div class="card">
    <div class="card-header"><h2>Password reset link for <?php echo htmlspecialchars($resetLinkFor); ?></h2></div>
    <div class="card-body">
        <p style="margin-top:0;">It works once and expires in <?php echo AccountRepository::RESET_LINK_HOURS; ?> hours. Anyone who has it can set this account's password, so send it privately.</p>
        <input type="text" readonly aria-label="Password reset link" onfocus="this.select()" style="width:100%;padding:6px;box-sizing:border-box;" value="<?php echo htmlspecialchars($resetLink, ENT_QUOTES); ?>">
    </div>
</div>
<?php endif; ?>
<?php if (!empty($errors)): ?>
<div class="alert alert-error">
    <?php foreach ($errors as $e): ?><?php echo htmlspecialchars($e); ?><br><?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($canManage): ?>
<div class="card">
    <div class="card-header"><h2>Create Account</h2></div>
    <div class="card-body">
        <p style="color:#777;font-size:13px;margin-top:0;">Accounts are provisioned here or via <code>scripts/create-account.php</code>. There is no public sign-up.</p>
        <form method="post" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="create">
            <div class="form-group" style="margin:0;flex:1;min-width:140px;">
                <label>Username</label>
                <input type="text" name="username" required autocomplete="off">
            </div>
            <div class="form-group" style="margin:0;flex:1;min-width:160px;">
                <label>Email (optional)</label>
                <input type="text" name="email" autocomplete="off">
            </div>
            <div class="form-group" style="margin:0;flex:1;min-width:140px;">
                <label>Password</label>
                <input type="password" name="password" autocomplete="new-password" required>
            </div>
            <div class="form-group" style="margin:0;width:150px;">
                <label>Role</label>
                <select name="role">
                    <?php foreach ($roles as $r): ?>
                    <option value="<?php echo htmlspecialchars($r); ?>"<?php echo $r === 'developer' ? ' selected' : ''; ?>><?php echo htmlspecialchars($r); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">Create</button>
        </form>
    </div>
</div>
<?php endif; ?>

<style>
.accounts-table th, .accounts-table td { padding-left: 10px; padding-right: 10px; }
.accounts-table th:first-child, .accounts-table td:first-child { padding-left: 20px; }
.accounts-table td { vertical-align: top; }
.accounts-table .account { min-width: 280px; }
.accounts-table .sub { display: block; color: #777; font-size: 0.85em; }
.accounts-table .wrap { overflow-wrap: anywhere; }
.accounts-table .when { white-space: nowrap; }
/* Caps, so a long IPv6 address or the row of buttons doesn't claim width the
   account name needs. The buttons fit in two rows. */
.accounts-table .wrap:not(.account) .sub { max-width: 160px; }
.accounts-table .manage { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; max-width: 330px; }
.accounts-table .manage form { display: flex; gap: 3px; }
.accounts-table .manage .btn { white-space: nowrap; }

/* Not enough room for the columns: each account becomes a labelled block. */
@media (max-width: 1290px) {
    .accounts-table, .accounts-table tbody { display: block; }
    .accounts-table thead { display: none; }
    .accounts-table tr {
        display: grid; grid-template-columns: repeat(auto-fit, minmax(125px, 1fr)); gap: 10px 12px;
        padding: 15px 20px; border-bottom: 1px solid #ddd;
    }
    .accounts-table td, .accounts-table td:first-child { display: block; padding: 0; border: 0; min-width: 0; }
    .accounts-table td::before {
        content: attr(data-label); display: block; color: #777; font-size: 0.75rem; font-weight: 600;
    }
    .accounts-table .account, .accounts-table .actions { grid-column: 1 / -1; }
    .accounts-table .when { white-space: normal; }
    .accounts-table .account { font-weight: 600; min-width: 0; }
    .accounts-table .manage { max-width: none; }
    .accounts-table .account .sub { font-weight: normal; }
    .accounts-table .account::before, .accounts-table .actions::before { display: none; }
}
</style>
<div class="card">
    <div class="card-header"><h2>All Accounts</h2></div>
    <div class="card-body" style="padding:0;">
        <table class="admin-table accounts-table">
            <thead>
                <tr>
                    <th>Account</th><th>ID</th><?php if ($canManage): ?><th>Created</th><?php endif; ?><th>Status</th>
                    <th>Roles</th><th>Last login</th><th>Manage</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($accounts as $a): ?>
                <?php $isMe = ((int)$a['id'] === (int)$me['id']); ?>
                <tr>
                    <td class="account wrap">
                        <?php echo htmlspecialchars($a['username']); ?><?php echo $isMe ? ' <small>(you)</small>' : ''; ?>
                        <?php // Device accounts start out named after their email; don't show it twice. ?>
                        <?php if ($canManage && ($a['email'] ?? '') !== '' && strcasecmp($a['email'], $a['username']) !== 0): ?>
                        <span class="sub"><?php echo htmlspecialchars($a['email']); ?></span>
                        <?php endif; ?>
                    </td>
                    <td data-label="ID"><?php echo (int)$a['id']; ?></td>
                    <?php if ($canManage): ?>
                    <td data-label="Created" class="wrap">
                        <span class="when"><?php echo htmlspecialchars($a['created_at'] ?? ''); ?></span>
                        <?php if (isset($signupIps[(int)$a['id']])): ?>
                        <span class="sub" title="Sign-up IP">IP <?php echo htmlspecialchars($signupIps[(int)$a['id']]); ?></span>
                        <?php endif; ?>
                    </td>
                    <?php endif; ?>
                    <td data-label="Status"><?php echo htmlspecialchars($a['status']); ?></td>
                    <td data-label="Roles">
                        <?php echo implode(', ', array_map('htmlspecialchars', $a['roles'])); ?>
                        <?php if (empty($a['roles'])): ?><em>none</em><?php endif; ?>
                    </td>
                    <td data-label="Last login" class="when"><?php echo $a['last_login_at'] ? htmlspecialchars($a['last_login_at']) : '<span style="color:#aaa;">never</span>'; ?></td>
                    <td class="actions">
                        <div class="manage">
                            <?php if ($canManage || Capabilities::canManageAccount($myRoles, $a['roles'])): ?>
                            <!-- add/remove role: picking a role the account already has flips
                                 this to a removal instead of erroring on the duplicate add -->
                            <form method="post" class="role-toggle-form" data-roles="<?php echo htmlspecialchars(json_encode($a['roles']), ENT_QUOTES); ?>">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="action" value="add_role" class="role-toggle-action">
                                <input type="hidden" name="account_id" value="<?php echo (int)$a['id']; ?>">
                                <select name="role" class="role-toggle-select" style="padding:3px;">
                                    <?php foreach ($roles as $r): ?><option value="<?php echo htmlspecialchars($r); ?>"><?php echo htmlspecialchars($r); ?></option><?php endforeach; ?>
                                </select>
                                <button type="submit" class="btn btn-sm role-toggle-btn">+ Role</button>
                            </form>
                            <?php if ($a['status'] === 'active'): ?>
                            <form method="post">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="action" value="reset_link">
                                <input type="hidden" name="account_id" value="<?php echo (int)$a['id']; ?>">
                                <button type="submit" class="btn btn-sm">Reset link</button>
                            </form>
                            <?php endif; ?>
                            <?php else: ?>
                            <small style="color:#aaa;">superadmin only</small>
                            <?php endif; ?>
                            <?php if ($canManage && !$isMe): ?>
                            <!-- enable/disable -->
                            <form method="post">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="action" value="set_status">
                                <input type="hidden" name="account_id" value="<?php echo (int)$a['id']; ?>">
                                <input type="hidden" name="status" value="<?php echo $a['status'] === 'active' ? 'disabled' : 'active'; ?>">
                                <button type="submit" class="btn btn-sm"><?php echo $a['status'] === 'active' ? 'Disable' : 'Enable'; ?></button>
                            </form>
                            <?php endif; ?>
                            <?php if ($canManage): ?>
                            <!-- reset password -->
                            <form method="post" onsubmit="return this.password.value.length>=8 || (alert('Password must be at least 8 characters.'),false);">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="action" value="reset_password">
                                <input type="hidden" name="account_id" value="<?php echo (int)$a['id']; ?>">
                                <input type="password" name="password" placeholder="new password" style="width:120px;padding:3px;" autocomplete="new-password">
                                <button type="submit" class="btn btn-sm">Set PW</button>
                            </form>
                            <?php endif; ?>
                            <?php if ($canManage && !$isMe && $a['status'] === 'disabled'): ?>
                            <!-- delete: only offered once an account is disabled (two-step safety) -->
                            <form method="post" onsubmit="return confirm('Permanently delete this account? This cannot be undone.');">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="account_id" value="<?php echo (int)$a['id']; ?>">
                                <button type="submit" class="btn btn-sm" style="color:#a12;border-color:#e0a0a0;">Delete</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php include 'includes/footer.php'; ?>
