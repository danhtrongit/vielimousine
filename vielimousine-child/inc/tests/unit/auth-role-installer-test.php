<?php
declare(strict_types=1);

/**
 * Unit tests for RoleInstaller version gating (AUTH-4) and hook bootstrap.
 */

final class WP_Role_Stub
{
    public array $capabilities = [];

    public function __construct(public string $name, array $capabilities = [])
    {
        $this->capabilities = $capabilities;
    }

    public function add_cap(string $cap, bool $grant = true): void
    {
        $GLOBALS['role_test_spy']['add_cap']++;
        $this->capabilities[$cap] = $grant;
    }

    public function remove_cap(string $cap): void
    {
        $GLOBALS['role_test_spy']['remove_cap']++;
        unset($this->capabilities[$cap]);
    }
}

class WP_User
{
    public int $ID;
    public array $roles = [];

    public function __construct(int $id)
    {
        $this->ID    = $id;
        $this->roles = $GLOBALS['role_test_users'][$id]['roles'] ?? [];
    }

    public function remove_role(string $role): void
    {
        $this->roles = array_values(array_filter($this->roles, static fn($r) => $r !== $role));
        $GLOBALS['role_test_users'][$this->ID]['roles'] = $this->roles;
    }

    public function add_role(string $role): void
    {
        if (!in_array($role, $this->roles, true)) {
            $this->roles[] = $role;
        }
        $GLOBALS['role_test_users'][$this->ID]['roles'] = $this->roles;
    }
}

$GLOBALS['role_test_options'] = [];
$GLOBALS['role_test_roles']   = [];
$GLOBALS['role_test_users']   = [];
$GLOBALS['role_test_hooks']   = [];
$GLOBALS['role_test_doing']   = [];
$GLOBALS['role_test_spy']     = [
    'get_role'   => 0,
    'add_cap'    => 0,
    'remove_cap' => 0,
    'get_users'  => 0,
];

function get_option(string $name, mixed $default = false): mixed
{
    return array_key_exists($name, $GLOBALS['role_test_options'])
        ? $GLOBALS['role_test_options'][$name]
        : $default;
}

function update_option(string $name, mixed $value, bool $autoload = true): bool
{
    $GLOBALS['role_test_options'][$name] = $value;
    return true;
}

function get_role(string $slug): ?WP_Role_Stub
{
    $GLOBALS['role_test_spy']['get_role']++;
    return $GLOBALS['role_test_roles'][$slug] ?? null;
}

function add_role(string $slug, string $displayName, array $caps = []): WP_Role_Stub
{
    $role = new WP_Role_Stub($slug, $caps);
    $GLOBALS['role_test_roles'][$slug] = $role;
    return $role;
}

function remove_role(string $slug): void
{
    unset($GLOBALS['role_test_roles'][$slug]);
}

function get_users(array $args = []): array
{
    $GLOBALS['role_test_spy']['get_users']++;
    $role = $args['role'] ?? '';
    $out  = [];
    foreach ($GLOBALS['role_test_users'] as $id => $u) {
        if (in_array($role, $u['roles'], true)) {
            $out[] = (object) ['ID' => (int) $id];
        }
    }
    return $out;
}

function add_action(string $tag, callable|array $callback, int $priority = 10, int $acceptedArgs = 1): bool
{
    $GLOBALS['role_test_hooks'][$tag][] = $callback;
    return true;
}

function has_action(string $tag, callable|array|false $callback = false): bool|int
{
    if (empty($GLOBALS['role_test_hooks'][$tag])) {
        return false;
    }
    if ($callback === false) {
        return true;
    }
    foreach ($GLOBALS['role_test_hooks'][$tag] as $cb) {
        if ($cb === $callback) {
            return 10;
        }
    }
    return false;
}

function doing_action(?string $action = null): bool
{
    return $action !== null && !empty($GLOBALS['role_test_doing'][$action]);
}

require __DIR__ . '/../../bootstrap.php';

use Vie\Service\Auth\RoleInstaller;
use Vie\Service\Auth\TokenService;

$pass = 0;
$fail = 0;
$assert = static function (string $name, bool $cond, string $detail = '') use (&$pass, &$fail): void {
    if ($cond) {
        echo "  ✓ {$name}\n";
        $pass++;
        return;
    }
    echo "  ✗ {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    $fail++;
};

$resetSpy = static function (): void {
    $GLOBALS['role_test_spy'] = [
        'get_role'   => 0,
        'add_cap'    => 0,
        'remove_cap' => 0,
        'get_users'  => 0,
    ];
};

// Seed administrator + pre-existing hotel_manager with rogue caps + obsolete role user
$GLOBALS['role_test_roles']['administrator'] = new WP_Role_Stub('administrator', ['read' => true]);
$GLOBALS['role_test_roles'][RoleInstaller::ROLE_HOTEL_MANAGER] = new WP_Role_Stub(
    RoleInstaller::ROLE_HOTEL_MANAGER,
    ['read' => true, 'vie_manage_orders' => true, 'vie_manage_payments' => true]
);
$GLOBALS['role_test_roles']['vie_manager'] = new WP_Role_Stub('vie_manager', ['read' => true]);
$GLOBALS['role_test_users'][42] = ['roles' => ['vie_manager']];

// 1. Initial install runs full setup, migrates obsolete roles, and stamps option.
$resetSpy();
RoleInstaller::install();

$assert(
    'initial install stamps vie_roles_version option',
    get_option(RoleInstaller::OPTION_VERSION) === RoleInstaller::VERSION
);
$assert(
    'hotel_manager keeps allowed caps and loses non-allowed caps',
    !empty($GLOBALS['role_test_roles'][RoleInstaller::ROLE_HOTEL_MANAGER]->capabilities['vie_manage_inventory'])
    && empty($GLOBALS['role_test_roles'][RoleInstaller::ROLE_HOTEL_MANAGER]->capabilities['vie_manage_orders'])
    && empty($GLOBALS['role_test_roles'][RoleInstaller::ROLE_HOTEL_MANAGER]->capabilities['vie_manage_payments'])
);
$assert(
    'obsolete role migrated to vie_hotel_manager and removed',
    $GLOBALS['role_test_users'][42]['roles'] === [RoleInstaller::ROLE_HOTEL_MANAGER]
    && !isset($GLOBALS['role_test_roles']['vie_manager'])
);
$assert(
    'TokenService lifecycle hooks registered during RoleInstaller::install',
    has_action('password_reset', [TokenService::class, 'onPasswordReset']) !== false
    && has_action('profile_update', [TokenService::class, 'onProfileUpdate']) !== false
    && has_action('set_user_role', [TokenService::class, 'onSetUserRole']) !== false
    && has_action('delete_user', [TokenService::class, 'onDeleteUser']) !== false
);

// 2. Subsequent request with matching vie_roles_version exits early with ZERO role/user queries.
$resetSpy();
RoleInstaller::install();

$assert('gated install makes 0 get_role calls', $GLOBALS['role_test_spy']['get_role'] === 0);
$assert('gated install makes 0 add_cap calls', $GLOBALS['role_test_spy']['add_cap'] === 0);
$assert('gated install makes 0 remove_cap calls', $GLOBALS['role_test_spy']['remove_cap'] === 0);
$assert('gated install makes 0 get_users calls', $GLOBALS['role_test_spy']['get_users'] === 0);

// 3. Simulating a VERSION bump (stale stored version) re-runs install and strips rogue caps.
$GLOBALS['role_test_roles'][RoleInstaller::ROLE_HOTEL_MANAGER]->capabilities['vie_manage_coupons'] = true;
$GLOBALS['role_test_options'][RoleInstaller::OPTION_VERSION] = '0.9.0';
$resetSpy();
RoleInstaller::install();

$assert(
    'version mismatch re-runs install and strips non-allowed caps from hotel_manager',
    empty($GLOBALS['role_test_roles'][RoleInstaller::ROLE_HOTEL_MANAGER]->capabilities['vie_manage_coupons'])
    && get_option(RoleInstaller::OPTION_VERSION) === RoleInstaller::VERSION
    && $GLOBALS['role_test_spy']['get_users'] === count(RoleInstaller::OBSOLETE_ROLES)
);

// 4. after_switch_theme passes string $old_name under strict_types=1 and forces install even when version matches.
$GLOBALS['role_test_roles'][RoleInstaller::ROLE_HOTEL_MANAGER]->capabilities['vie_manage_orders'] = true;
$GLOBALS['role_test_doing']['after_switch_theme'] = true;
$resetSpy();
RoleInstaller::install('Previous Theme Name');
$GLOBALS['role_test_doing']['after_switch_theme'] = false;

$assert(
    'after_switch_theme string arg forces install without TypeError and strips rogue cap',
    empty($GLOBALS['role_test_roles'][RoleInstaller::ROLE_HOTEL_MANAGER]->capabilities['vie_manage_orders'])
    && $GLOBALS['role_test_spy']['add_cap'] > 0
);

echo "\n--- Auth RoleInstaller: {$pass} passed, {$fail} failed ---\n";
exit($fail === 0 ? 0 : 1);
