<?php
/**
 * Capabilities - role -> capability map for the accounts system (Phase 0).
 *
 * Capabilities are defined in code (not the database) so the permission model
 * stays reviewable in git and simple to reason about. Roles live in the `roles`
 * table and are assigned via `account_roles`; this class turns a set of role
 * names into the capabilities they grant.
 *
 * 'superadmin' holds the wildcard '*', which grants every capability.
 *
 * Nothing enforces these yet - Phase 1 (admin login) will gate pages with
 * AccountRepository::hasCapability($accountId, 'admin.access') and friends.
 */
class Capabilities {

    /** Every capability the app knows about (documentation + validation). */
    const ALL = [
        'admin.access',       // may reach the /admin portal at all
        'accounts.manage',    // create/edit accounts and role assignments
        'roles.assign',       // add/remove the roles in ASSIGNABLE_ROLES, nothing else on accounts
        'accounts.resetlink', // make password reset links for accounts canManageAccount() allows
        'apps.edit',          // edit any app / metadata
        'apps.submit',        // submit new apps
        'apps.own',           // manage apps this account owns (owner_account_id)
        'reviews.moderate',   // moderate/flag reviews
        'ipk.manage',         // upload/manage IPK packages
        'ipk.view',           // view + download IPKs (no upload)
        'categories.manage',  // manage categories
        'authors.manage',     // manage authors/vendors
        'logs.view',          // view logs / reports
        'catalog.readonly',   // switch catalog read-only mode, and edit while it's on
        'secrets.view',       // unlock the secrets vault, view + download entries
        'secrets.manage',     // add/change/delete vault entries, set the vault password
    ];

    /** Role name -> capabilities granted. '*' means all capabilities. */
    const ROLE_CAPS = [
        'superadmin' => ['*'],
        'admin'      => [
            'admin.access', 'apps.edit', 'apps.submit', 'reviews.moderate',
            'ipk.manage', 'categories.manage', 'authors.manage', 'logs.view',
            'roles.assign', 'accounts.resetlink',
        ],
        'curator'    => [
            'admin.access', 'apps.edit', 'categories.manage',
            'authors.manage', 'reviews.moderate', 'logs.view', 'ipk.manage',
        ],
        'developer'  => ['admin.access', 'apps.submit', 'apps.own', 'logs.view', 'ipk.manage'],
        // Read-only: can sign into /admin but holds no other capability, so
        // every gated page (Apps, Categories, Vendors, IPKs, Logs, Accounts)
        // stays hidden/forbidden and admin/index.php redirects them to the
        // read-only admin/stats.php dashboard.
        'viewer'     => ['admin.access'],
        // Community leaders trusted with the secrets vault (admin/secrets.php):
        // signing keys, client IDs etc., for carrying on without the founder.
        // Assigned alongside another role; opening the vault still needs the
        // shared vault password. secrets.manage stays superadmin-only.
        'trustee'    => ['admin.access', 'secrets.view'],
    ];

    /**
     * Role name -> roles its holders may give to or take from other accounts.
     * Spelled out rather than derived from ROLE_CAPS, because roles aren't a
     * strict ladder (developer has apps.own, which admin lacks). 'trustee' is
     * left out for admins since it opens the secrets vault, which they can't.
     * '*' means every role.
     */
    const ASSIGNABLE_ROLES = [
        'superadmin' => ['*'],
        'admin'      => ['curator', 'developer', 'viewer'],
    ];

    /**
     * Roles that an account holding $roleNames may assign or remove.
     *
     * @param string[] $roleNames
     * @return string[]
     */
    public static function assignableRoles(array $roleNames): array {
        $out = [];
        foreach ($roleNames as $role) {
            $granted = self::ASSIGNABLE_ROLES[$role] ?? [];
            if (in_array('*', $granted, true)) {
                return self::roleNames();
            }
            $out = array_merge($out, $granted);
        }
        return array_values(array_unique($out));
    }

    /**
     * May an account holding $actorRoles change the roles of, or make a
     * password reset link for, one holding $targetRoles? Only when every role the target has is one the actor could
     * assign, so admins can't touch superadmins, trustees or other admins.
     *
     * @param string[] $actorRoles
     * @param string[] $targetRoles
     */
    public static function canManageAccount(array $actorRoles, array $targetRoles): bool {
        $assignable = self::assignableRoles($actorRoles);
        return $assignable !== [] && array_diff($targetRoles, $assignable) === [];
    }

    /**
     * Resolve a set of role names to the flat list of capabilities they grant.
     * If any role holds the wildcard, returns the full capability list.
     *
     * @param string[] $roleNames
     * @return string[]
     */
    public static function forRoles(array $roleNames): array {
        $caps = [];
        foreach ($roleNames as $role) {
            $granted = self::ROLE_CAPS[$role] ?? [];
            if (in_array('*', $granted, true)) {
                return self::ALL;
            }
            foreach ($granted as $c) {
                $caps[$c] = true;
            }
        }
        return array_keys($caps);
    }

    /**
     * Does any of the given roles grant $capability (directly or via '*')?
     *
     * @param string[] $roleNames
     * @param string   $capability
     * @return bool
     */
    public static function roleListGrants(array $roleNames, string $capability): bool {
        foreach ($roleNames as $role) {
            $granted = self::ROLE_CAPS[$role] ?? [];
            if (in_array('*', $granted, true) || in_array($capability, $granted, true)) {
                return true;
            }
        }
        return false;
    }

    /** Known role names (matches the seed rows in 0001_accounts.sql). */
    public static function roleNames(): array {
        return array_keys(self::ROLE_CAPS);
    }
}
