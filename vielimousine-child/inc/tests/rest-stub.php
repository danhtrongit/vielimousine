<?php
declare(strict_types=1);

/**
 * WordPress REST tối giản cho unit test: hook, user, transient, bảng trong bộ nhớ và vòng đời
 * dispatch giống WP_REST_Server (pre_dispatch, permission_callback, callback, post_dispatch).
 */

define('ARRAY_A', 'ARRAY_A');
define('MINUTE_IN_SECONDS', 60);
define('VIE_API_NAMESPACE', 'vie/v1');

final class WP_User
{
    /** @param array<string,bool> $allcaps */
    public function __construct(
        public int $ID,
        public string $user_login,
        public array $allcaps,
        public array $roles = [],
        public string $user_pass = '',
        public string $user_email = 'user@example.test',
        public string $display_name = 'User',
    ) {
    }
}

final class WP_REST_Response
{
    private array $headers = [];

    public function __construct(private mixed $data = null, private int $status = 200)
    {
    }

    public function header(string $key, string $value): void
    {
        $this->headers[$key] = $value;
    }

    public function get_headers(): array
    {
        return $this->headers;
    }

    public function get_data(): mixed
    {
        return $this->data;
    }

    public function set_data(mixed $data): void
    {
        $this->data = $data;
    }

    public function get_status(): int
    {
        return $this->status;
    }
}

final class WP_REST_Request
{
    private array $params  = [];
    private array $headers = [];

    public function __construct(private string $method = 'GET', private string $route = '', array $headers = [], private ?array $json = null)
    {
        foreach ($headers as $name => $value) {
            $this->headers[strtolower($name)] = $value;
        }
    }

    public function get_method(): string
    {
        return $this->method;
    }

    public function get_route(): string
    {
        return $this->route;
    }

    public function get_header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function get_json_params(): ?array
    {
        return $this->json;
    }

    public function set_param(string $key, mixed $value): void
    {
        $this->params[$key] = $value;
    }

    public function get_param(string $key): mixed
    {
        return $this->params[$key] ?? $this->json[$key] ?? null;
    }

    public function get_params(): array
    {
        return $this->params;
    }
}

/** Chỉ hiểu các câu lệnh mà kho khóa API, token và nhật ký dùng. */
final class RestStubDb
{
    public string $prefix     = 'wp_';
    public int $insert_id     = 0;
    public string $last_error = '';
    /** @var array<string,array<int,array<string,mixed>>> */
    public array $tables = [];

    public function prepare(string $sql, mixed ...$args): string
    {
        return preg_replace_callback('/%[sd]/', static function (array $m) use (&$args): string {
            $value = array_shift($args);
            return $m[0] === '%d' ? (string) (int) $value : "'" . addslashes((string) $value) . "'";
        }, $sql);
    }

    public function insert(string $table, array $row): int
    {
        $this->insert_id = count($this->tables[$table] ?? []) + 1;
        $this->tables[$table][$this->insert_id] = ['id' => $this->insert_id] + $row;
        return 1;
    }

    public function update(string $table, array $data, array $where): int
    {
        $this->tables[$table][$where['id']] = $data + $this->tables[$table][$where['id']];
        return 1;
    }

    public function get_row(string $sql): ?array
    {
        return array_values($this->select($sql))[0] ?? null;
    }

    public function get_results(string $sql): array
    {
        return array_reverse(array_values($this->select($sql)));
    }

    public function query(string $sql): int
    {
        // UPDATE <bảng> SET revoked_at = '<giờ>' WHERE family = '<mã>' AND revoked_at IS NULL
        preg_match("/UPDATE (\S+) SET revoked_at = '([^']*)' WHERE family = '([^']*)'/", $sql, $m);
        $count = 0;
        foreach ($this->tables[$m[1]] ?? [] as $id => $row) {
            if ($row['family'] === $m[3] && empty($row['revoked_at'])) {
                $this->tables[$m[1]][$id]['revoked_at'] = $m[2];
                $count++;
            }
        }
        return $count;
    }

    private function select(string $sql): array
    {
        preg_match("/FROM\s+(\S+)(?:\s+WHERE\s+(\w+)\s*=\s*'?([^'\s]*)'?)?/", $sql, $m);
        $rows = $this->tables[$m[1]] ?? [];
        return isset($m[2]) ? array_filter($rows, static fn(array $row): bool => (string) $row[$m[2]] === $m[3]) : $rows;
    }
}

final class RestStub
{
    /** @var array<string,array<int,array<int,callable>>> */
    public static array $hooks = [];
    /** @var array<int,array{route:string,method:string,callback:callable,permission:callable}> */
    public static array $routes = [];
    /** @var array<int,WP_User> */
    public static array $users = [];
    public static array $transients = [];
    public static array $options = [];
    public static int $currentUser = 0;
    /** @var string[]|null Ghi lại quyền được hỏi khi khác null. */
    public static ?array $askedCaps = null;

    public static function dispatch(WP_REST_Request $request): WP_REST_Response
    {
        $result = apply_filters('rest_pre_dispatch', null, null, $request);
        if ($result === null) {
            $result = self::handle($request);
        }
        return apply_filters('rest_post_dispatch', $result, null, $request);
    }

    private static function handle(WP_REST_Request $request): WP_REST_Response
    {
        foreach (self::$routes as $route) {
            if ($route['method'] !== $request->get_method() || preg_match('@^' . $route['route'] . '$@i', $request->get_route(), $m) !== 1) {
                continue;
            }
            foreach ($m as $name => $value) {
                is_string($name) && $request->set_param($name, $value);
            }
            $response = ($route['permission'])($request)
                ? ($route['callback'])($request)
                : new WP_REST_Response(['code' => 'rest_forbidden', 'message' => 'x', 'data' => []], is_user_logged_in() ? 403 : 401);
            return apply_filters('rest_request_after_callbacks', $response, $route, $request);
        }
        return new WP_REST_Response(['code' => 'rest_no_route', 'message' => 'x', 'data' => []], 404);
    }
}

$GLOBALS['wpdb'] = new RestStubDb();

function add_filter(string $hook, callable $callback, int $priority = 10, int $args = 1): bool
{
    RestStub::$hooks[$hook][$priority][] = static fn(array $values) => $callback(...array_slice($values, 0, $args));
    ksort(RestStub::$hooks[$hook]);
    return true;
}

function add_action(string $hook, callable $callback, int $priority = 10, int $args = 1): bool
{
    return add_filter($hook, $callback, $priority, $args);
}

function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
{
    foreach (RestStub::$hooks[$hook] ?? [] as $callbacks) {
        foreach ($callbacks as $callback) {
            $value = $callback([$value, ...$args]);
        }
    }
    return $value;
}

function do_action(string $hook, mixed ...$args): void
{
}

function register_rest_route(string $namespace, string $route, array $args): bool
{
    foreach (isset($args['methods']) ? [$args] : $args as $endpoint) {
        foreach (array_map('trim', explode(',', $endpoint['methods'])) as $method) {
            RestStub::$routes[] = [
                'route'      => '/' . $namespace . $route,
                'method'     => $method,
                'callback'   => $endpoint['callback'],
                'permission' => $endpoint['permission_callback'],
            ];
        }
    }
    return true;
}

function __return_true(): bool
{
    return true;
}

function user_can(int|WP_User $user, string $cap): bool
{
    $user = $user instanceof WP_User ? $user : (RestStub::$users[$user] ?? null);
    if ($user === null) {
        return false;
    }
    $caps = apply_filters('user_has_cap', $user->allcaps, [$cap], [$cap, $user->ID], $user);
    return !empty($caps[$cap]);
}

function current_user_can(string $cap): bool
{
    if (RestStub::$askedCaps !== null) {
        RestStub::$askedCaps[] = $cap;
    }
    return user_can(RestStub::$currentUser, $cap);
}

function wp_set_current_user(int $id): void
{
    RestStub::$currentUser = $id;
}

function get_current_user_id(): int
{
    return RestStub::$currentUser;
}

function is_user_logged_in(): bool
{
    return RestStub::$currentUser > 0;
}

function get_userdata(int $id): WP_User|false
{
    return RestStub::$users[$id] ?? false;
}

function get_user_by(string $field, int|string $value): WP_User|false
{
    foreach (RestStub::$users as $user) {
        if ($value === match ($field) { 'login' => $user->user_login, 'email' => $user->user_email, default => $user->ID }) {
            return $user;
        }
    }
    return false;
}

function wp_check_password(string $password, string $hash): bool
{
    return $password !== '' && $password === $hash;
}

function get_user_meta(int $id, string $key, bool $single = false): mixed
{
    return '';
}

function get_option(string $name, mixed $default = false): mixed
{
    return RestStub::$options[$name] ?? $default;
}

function update_option(string $name, mixed $value, mixed $autoload = null): bool
{
    RestStub::$options[$name] = $value;
    return true;
}

function get_transient(string $key): mixed
{
    return RestStub::$transients[$key] ?? false;
}

function set_transient(string $key, mixed $value, int $ttl = 0): bool
{
    RestStub::$transients[$key] = $value;
    return true;
}

function delete_transient(string $key): bool
{
    unset(RestStub::$transients[$key]);
    return true;
}

function current_time(string $type): string
{
    return date('Y-m-d H:i:s');
}

function wp_date(string $format, ?int $timestamp = null): string
{
    return date($format, $timestamp ?? time());
}

function wp_generate_uuid4(): string
{
    return bin2hex(random_bytes(16));
}

function wp_json_encode(mixed $data): string|false
{
    return json_encode($data);
}

function is_email(string $email): string|false
{
    return filter_var($email, FILTER_VALIDATE_EMAIL);
}

function sanitize_text_field(string $value): string
{
    return trim(strip_tags($value));
}

function untrailingslashit(string $value): string
{
    return rtrim($value, '/');
}

function rest_url(string $path = ''): string
{
    return 'https://example.test/wp-json/' . $path;
}

require __DIR__ . '/../bootstrap.php';
