<?php
if (!defined('ADMIN_BOOTSTRAP')) { http_response_code(403); exit('Forbidden'); }
/**
 * Admin UI Header
 *
 * Security: app-level login + capability gating (includes/security.php) is
 * the actual boundary. nginx basic auth in front of this folder is an
 * optional extra layer, not required — add it to your nginx server block if
 * wanted:
 *
 * location /admin {
 *     auth_basic "webOS Catalog Admin";
 *     auth_basic_user_file /path/to/.htpasswd;
 * }
 *
 * Create password file: htpasswd -c /path/to/.htpasswd username
 */

// Get current page for navigation highlighting
$currentPage = basename($_SERVER['PHP_SELF'], '.php');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>webOS Catalog Admin<?php echo isset($pageTitle) ? ' - ' . htmlspecialchars($pageTitle) : ''; ?></title>
    <link rel="stylesheet" href="assets/admin.css">
</head>
<body>
    <nav class="admin-nav" id="adminNav">
        <div class="nav-brand">webOS Catalog Admin</div>
        <button type="button" class="nav-toggle" id="navToggle" aria-label="Menu" aria-controls="navMenu" aria-expanded="false">
            <span class="nav-toggle-bar"></span><span class="nav-toggle-bar"></span><span class="nav-toggle-bar"></span>
        </button>
        <div class="nav-menu" id="navMenu">
        <ul class="nav-links">
            <li><a href="index.php" class="<?php echo in_array($currentPage, ['index', 'stats'], true) ? 'active' : ''; ?>"><?php echo admin_has_capability('apps.edit') ? 'Dashboard' : 'Stats'; ?></a></li>
            <?php if (admin_has_capability('apps.edit') || admin_has_capability('apps.own')): ?>
            <li><a href="apps.php" class="<?php echo $currentPage === 'apps' ? 'active' : ''; ?>">Apps</a></li>
            <?php endif; ?>
            <?php if (admin_has_capability('categories.manage')): ?>
            <li><a href="categories.php" class="<?php echo $currentPage === 'categories' ? 'active' : ''; ?>">Categories</a></li>
            <?php endif; ?>
            <?php if (admin_has_capability('authors.manage')): ?>
            <li><a href="vendors.php" class="<?php echo $currentPage === 'vendors' ? 'active' : ''; ?>">Vendors</a></li>
            <?php endif; ?>
            <?php if (admin_has_capability('ipk.manage') || admin_has_capability('ipk.view')): ?>
            <li><a href="ipk-manager.php" class="<?php echo $currentPage === 'ipk-manager' ? 'active' : ''; ?>">IPKs</a></li>
            <?php endif; ?>
            <li><a href="logs.php" class="<?php echo in_array($currentPage, ['logs', 'logs-basic'], true) ? 'active' : ''; ?>">Logs</a></li>
            <?php if (admin_has_capability('secrets.view')): ?>
            <li><a href="secrets.php" class="<?php echo $currentPage === 'secrets' ? 'active' : ''; ?>">Secrets</a></li>
            <?php endif; ?>
            <?php if (admin_has_capability('accounts.manage') || admin_has_capability('roles.assign')): ?>
            <li><a href="accounts.php" class="<?php echo $currentPage === 'accounts' ? 'active' : ''; ?>">Accounts</a></li>
            <?php endif; ?>
        </ul>
        <div class="nav-actions">
            <a href="../" target="_blank">View Site</a>
            <?php if (function_exists('current_account') && ($__acct = current_account())): ?>
            <a href="account.php" class="nav-user" title="My account &amp; password"><?php echo htmlspecialchars($__acct['username']); ?></a>
            <a href="logout.php">Log out</a>
            <?php endif; ?>
        </div>
        </div>
    </nav>
    <main class="admin-content">
        <?php if (CatalogLock::isActive()): ?>
        <div class="alert alert-warning alert-sticky">
            <?php if (admin_has_capability('catalog.readonly')): ?>
            <strong>Catalog read-only mode is on.</strong> Other accounts can't change the catalog. Your edits as a superadmin still save.
            <?php else: ?>
            <strong>The catalog is read-only for maintenance.</strong> You can browse it, but changes to apps, metadata, images, categories, vendors and IPKs won't be saved until maintenance ends.
            <?php endif; ?>
        </div>
        <?php endif; ?>
