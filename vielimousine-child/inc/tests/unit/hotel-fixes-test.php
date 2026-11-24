<?php
declare(strict_types=1);

/**
 * Unit tests for FIX-PRICING (hotel, room & surcharge flows):
 * - PRC-11: HotelController::store syncs is_active->draft/publish, address & thumbnail to WP post;
 *           thumbnail removal syncs both directions (pushToPost -> delete_post_thumbnail, pullFromPost -> null)
 * - ORD-15: HotelDeleteService::delete trashes linked WP post inside runWithoutSync, logs trash_wp_post,
 *           and backfillAll() does not resurrect the deleted hotel
 * - PRC-10: RoomDeleteService / RoomController::destroy blocks active orders with 409 room_in_use and
 *           cascades vie_room_price + vie_surcharge_price + vie_surcharge + vie_room;
 *           SurchargeController::destroy cascades vie_surcharge_price
 */

namespace {
    const ARRAY_A = 'ARRAY_A';

    class WP_Post
    {
        public int $ID = 0;
        public string $post_type = 'hotel';
        public string $post_status = 'publish';
        public string $post_title = '';
        public string $post_name = '';
        public string $post_content = '';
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

        public function get_data(): mixed
        {
            return $this->data;
        }

        public function get_status(): int
        {
            return $this->status;
        }
    }

    final class WP_REST_Request
    {
        private array $params = [];
        private ?array $json = null;

        public function __construct(string $method = 'GET', string $route = '')
        {
        }

        public function set_param(string $key, mixed $value): void
        {
            $this->params[$key] = $value;
        }

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
        }

        public function get_params(): array
        {
            return $this->params;
        }

        public function set_json_params(?array $json): void
        {
            $this->json = $json;
        }

        public function get_json_params(): ?array
        {
            return $this->json;
        }
    }

    /** @var array<int,WP_Post> */
    $GLOBALS['hotel_test_posts'] = [];
    /** @var array<int,array<string,mixed>> */
    $GLOBALS['hotel_test_meta'] = [];
    $GLOBALS['hotel_test_next_post_id'] = 500;
    $GLOBALS['hotel_test_save_hook'] = null;
    $GLOBALS['hotel_test_caps'] = ['vie_manage_pricing' => true];

    function current_time(string $type): string
    {
        return '2026-11-24 14:00:00';
    }

    function wp_timezone(): \DateTimeZone
    {
        return new \DateTimeZone('Asia/Ho_Chi_Minh');
    }

    function sanitize_title(string $value): string
    {
        return strtolower(trim(preg_replace('/[^a-z0-9]+/i', '-', $value) ?? $value, '-'));
    }

    function wp_generate_uuid4(): string
    {
        return 'hotel-test-uuid';
    }

    function wp_date(string $format): string
    {
        return '2026-11-24T14:00:00+07:00';
    }

    function wp_json_encode(mixed $data, int $flags = 0): string|false
    {
        return json_encode($data, $flags);
    }

    function is_email(string $email): string|false
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL);
    }

    function current_user_can(string $cap): bool
    {
        return !empty($GLOBALS['hotel_test_caps'][$cap]);
    }

    function get_current_user_id(): int
    {
        return 9;
    }

    function is_wp_error(mixed $thing): bool
    {
        return false;
    }

    function wp_is_post_revision(int $postId): bool
    {
        return false;
    }

    function wp_is_post_autosave(int $postId): bool
    {
        return false;
    }

    function get_post(int $postId): ?WP_Post
    {
        return $GLOBALS['hotel_test_posts'][$postId] ?? null;
    }

    function wp_insert_post(array $postarr, bool $wpError = false): int
    {
        $id = $GLOBALS['hotel_test_next_post_id']++;
        $p = new WP_Post();
        $p->ID           = $id;
        $p->post_type    = (string) ($postarr['post_type'] ?? 'post');
        $p->post_status  = (string) ($postarr['post_status'] ?? 'draft');
        $p->post_title   = (string) ($postarr['post_title'] ?? '');
        $p->post_name    = (string) ($postarr['post_name'] ?? sanitize_title($p->post_title));
        $p->post_content = (string) ($postarr['post_content'] ?? '');
        $GLOBALS['hotel_test_posts'][$id] = $p;

        if (is_callable($GLOBALS['hotel_test_save_hook']) && $p->post_type === 'hotel') {
            ($GLOBALS['hotel_test_save_hook'])($id, $p);
        }
        return $id;
    }

    function wp_update_post(array $postarr): int
    {
        $id = (int) ($postarr['ID'] ?? 0);
        $p  = $GLOBALS['hotel_test_posts'][$id] ?? null;
        if ($p === null) {
            return 0;
        }
        if (array_key_exists('post_title', $postarr)) {
            $p->post_title = (string) $postarr['post_title'];
        }
        if (array_key_exists('post_name', $postarr)) {
            $p->post_name = (string) $postarr['post_name'];
        }
        if (array_key_exists('post_content', $postarr)) {
            $p->post_content = (string) $postarr['post_content'];
        }
        if (array_key_exists('post_status', $postarr)) {
            $p->post_status = (string) $postarr['post_status'];
        }
        if (is_callable($GLOBALS['hotel_test_save_hook']) && $p->post_type === 'hotel') {
            ($GLOBALS['hotel_test_save_hook'])($id, $p);
        }
        return $id;
    }

    function update_post_meta(int $postId, string $key, mixed $value): bool
    {
        $GLOBALS['hotel_test_meta'][$postId][$key] = $value;
        return true;
    }

    function get_post_meta(int $postId, string $key, bool $single = false): mixed
    {
        return $GLOBALS['hotel_test_meta'][$postId][$key] ?? ($single ? '' : []);
    }

    function delete_post_thumbnail(int $postId): bool
    {
        unset($GLOBALS['hotel_test_meta'][$postId]['_thumbnail_id']);
        return true;
    }

    function wp_trash_post(int $postId): WP_Post|false|null
    {
        $p = $GLOBALS['hotel_test_posts'][$postId] ?? null;
        if ($p === null || $p->post_status === 'trash') {
            return false;
        }
        $p->post_status = 'trash';
        // WordPress fires save_post_{post_type} inside wp_trash_post -> wp_insert_post!
        if (is_callable($GLOBALS['hotel_test_save_hook']) && $p->post_type === 'hotel') {
            ($GLOBALS['hotel_test_save_hook'])($postId, $p);
        }
        return $p;
    }

    /** @return WP_Post[] */
    function get_posts(array $args = []): array
    {
        $type     = $args['post_type'] ?? 'post';
        $statuses = (array) ($args['post_status'] ?? ['publish']);
        $out      = [];
        foreach ($GLOBALS['hotel_test_posts'] as $p) {
            if ($p->post_type === $type && in_array($p->post_status, $statuses, true)) {
                $out[] = $p;
            }
        }
        return $out;
    }

    final class HotelFixesWpdb
    {
        public string $prefix = 'wp_';
        public string $last_error = '';
        public int $insert_id = 0;

        public function __construct(private readonly \PDO $pdo)
        {
        }

        public function prepare(string $sql, mixed ...$values): string
        {
            if (count($values) === 1 && is_array($values[0])) {
                $values = $values[0];
            }
            $index = 0;
            return preg_replace_callback('/%[dsf]/', function (array $match) use (&$index, $values): string {
                $value = $values[$index++] ?? null;
                if ($match[0] === '%d') {
                    return (string) (int) $value;
                }
                return $this->pdo->quote((string) $value);
            }, $sql) ?? $sql;
        }

        public function get_row(string $sql, string $output = ARRAY_A): ?array
        {
            $stmt = $this->pdo->query($sql);
            $row  = $stmt?->fetch(\PDO::FETCH_ASSOC);
            return $row === false ? null : $row;
        }

        public function get_results(string $sql, string $output = ARRAY_A): array
        {
            $stmt = $this->pdo->query($sql);
            return $stmt?->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        }

        public function get_var(string $sql): mixed
        {
            $row = $this->get_row($sql);
            return $row === null ? null : array_values($row)[0];
        }

        public function insert(string $table, array $data, ?array $format = null): int|false
        {
            $cols         = array_keys($data);
            $placeholders = implode(',', array_fill(0, count($cols), '?'));
            $colSql       = implode(',', $cols);
            $stmt         = $this->pdo->prepare("INSERT INTO {$table} ({$colSql}) VALUES ({$placeholders})");
            $vals         = [];
            foreach ($data as $v) {
                if (is_bool($v)) {
                    $vals[] = $v ? 1 : 0;
                } else {
                    $vals[] = $v;
                }
            }
            $stmt->execute($vals);
            $this->insert_id = (int) $this->pdo->lastInsertId();
            return 1;
        }

        public function update(string $table, array $data, array $where): int|false
        {
            $sets = [];
            $vals = [];
            foreach ($data as $k => $v) {
                $sets[] = "{$k} = ?";
                $vals[] = is_bool($v) ? ($v ? 1 : 0) : $v;
            }
            $wheres = [];
            foreach ($where as $k => $v) {
                $wheres[] = "{$k} = ?";
                $vals[]   = $v;
            }
            $sql  = "UPDATE {$table} SET " . implode(', ', $sets) . ' WHERE ' . implode(' AND ', $wheres);
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($vals);
            return $stmt->rowCount();
        }

        public function delete(string $table, array $where, ?array $whereFormat = null): int|false
        {
            $wheres = [];
            $vals   = [];
            foreach ($where as $k => $v) {
                $wheres[] = "{$k} = ?";
                $vals[]   = $v;
            }
            $stmt = $this->pdo->prepare("DELETE FROM {$table} WHERE " . implode(' AND ', $wheres));
            $stmt->execute($vals);
            return $stmt->rowCount();
        }

        public function query(string $sql): int|bool
        {
            $trimmed = trim($sql);
            if (strcasecmp($trimmed, 'START TRANSACTION') === 0) {
                $this->pdo->beginTransaction();
                return true;
            }
            if (strcasecmp($trimmed, 'COMMIT') === 0) {
                $this->pdo->commit();
                return true;
            }
            if (strcasecmp($trimmed, 'ROLLBACK') === 0) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                return true;
            }

            // Translate MySQL multi-table DELETE in HotelDeleteService for SQLite execution in tests.
            if (preg_match('/^DELETE\s+rp\s+FROM\s+(\S+)\s+rp\s+INNER\s+JOIN\s+(\S+)\s+r\s+ON\s+r\.id\s*=\s*rp\.room_id\s+WHERE\s+r\.hotel_id\s*=\s*(\d+)/is', $trimmed, $m)) {
                $sql = "DELETE FROM {$m[1]} WHERE room_id IN (SELECT id FROM {$m[2]} WHERE hotel_id = {$m[3]})";
            } elseif (preg_match('/^DELETE\s+sp\s+FROM\s+(\S+)\s+sp\s+INNER\s+JOIN\s+(\S+)\s+s\s+ON\s+s\.id\s*=\s*sp\.surcharge_id\s+INNER\s+JOIN\s+(\S+)\s+r\s+ON\s+r\.id\s*=\s*s\.room_id\s+WHERE\s+r\.hotel_id\s*=\s*(\d+)/is', $trimmed, $m)) {
                $sql = "DELETE FROM {$m[1]} WHERE surcharge_id IN (SELECT s.id FROM {$m[2]} s INNER JOIN {$m[3]} r ON r.id = s.room_id WHERE r.hotel_id = {$m[4]})";
            } elseif (preg_match('/^DELETE\s+s\s+FROM\s+(\S+)\s+s\s+INNER\s+JOIN\s+(\S+)\s+r\s+ON\s+r\.id\s*=\s*s\.room_id\s+WHERE\s+r\.hotel_id\s*=\s*(\d+)/is', $trimmed, $m)) {
                $sql = "DELETE FROM {$m[1]} WHERE room_id IN (SELECT id FROM {$m[2]} WHERE hotel_id = {$m[3]})";
            }

            return $this->pdo->exec($sql);
        }
    }

    require __DIR__ . '/../../src/Container.php';
    require __DIR__ . '/../../src/Support/QueryBuilder.php';
    require __DIR__ . '/../../src/Support/ResponseEnvelope.php';
    require __DIR__ . '/../../src/Support/Validator.php';
    require __DIR__ . '/../../src/Validation/Schemas/HotelValidation.php';
    require __DIR__ . '/../../src/Validation/Schemas/RoomValidation.php';
    require __DIR__ . '/../../src/Validation/Schemas/SurchargeValidation.php';
    require __DIR__ . '/../../src/Repository/RepositoryException.php';
    require __DIR__ . '/../../src/Repository/AbstractRepository.php';
    require __DIR__ . '/../../src/Repository/ActivityLogRepository.php';
    require __DIR__ . '/../../src/Repository/HotelRepository.php';
    require __DIR__ . '/../../src/Repository/RoomRepository.php';
    require __DIR__ . '/../../src/Repository/SurchargeRepository.php';
    require __DIR__ . '/../../src/Service/Hotel/HotelInUseException.php';
    require __DIR__ . '/../../src/Service/Hotel/RoomInUseException.php';
    require __DIR__ . '/../../src/Service/Hotel/HotelSyncService.php';
    require __DIR__ . '/../../src/Service/Hotel/HotelDeleteService.php';
    require __DIR__ . '/../../src/Service/Hotel/RoomDeleteService.php';
    require __DIR__ . '/../../src/Http/Controllers/HotelController.php';
    require __DIR__ . '/../../src/Http/Controllers/RoomController.php';
    require __DIR__ . '/../../src/Http/Controllers/SurchargeController.php';

    use Vie\Container;
    use Vie\Http\Controllers\HotelController;
    use Vie\Http\Controllers\RoomController;
    use Vie\Http\Controllers\SurchargeController;
    use Vie\Repository\HotelRepository;
    use Vie\Service\Hotel\HotelSyncService;

    $pdo = new \PDO('sqlite::memory:');
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $pdo->exec(<<<'SQL'
    CREATE TABLE wp_vie_hotel (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        post_id INTEGER UNIQUE,
        name TEXT NOT NULL,
        slug TEXT NOT NULL,
        description TEXT,
        address TEXT,
        city TEXT,
        contact_phone TEXT,
        contact_email TEXT,
        star_rating INTEGER,
        breakfast_type TEXT DEFAULT 'buffet',
        default_checkin TEXT DEFAULT '14:00:00',
        default_checkout TEXT DEFAULT '12:00:00',
        default_ticket_price INTEGER DEFAULT 0,
        ticket_free_children_count INTEGER DEFAULT 1,
        ticket_free_children_max_age INTEGER DEFAULT 5,
        pricing_policy TEXT,
        cancellation_policy TEXT,
        thumbnail_id INTEGER,
        gallery TEXT,
        is_active INTEGER DEFAULT 1,
        sort_order INTEGER DEFAULT 0,
        created_at TEXT,
        updated_at TEXT
    );
    CREATE TABLE wp_vie_room (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        hotel_id INTEGER NOT NULL,
        name TEXT NOT NULL,
        description TEXT,
        included_adults INTEGER NOT NULL,
        max_adults INTEGER NOT NULL,
        max_children INTEGER NOT NULL,
        base_price INTEGER NOT NULL,
        extra_adult_price INTEGER NOT NULL,
        free_children_count INTEGER NOT NULL,
        free_children_max_age INTEGER DEFAULT 5,
        area INTEGER,
        bed_type TEXT,
        bed_count INTEGER,
        view TEXT,
        floor TEXT,
        amenities TEXT,
        thumbnail_id INTEGER,
        gallery TEXT,
        is_active INTEGER DEFAULT 1,
        sort_order INTEGER DEFAULT 0,
        created_at TEXT,
        updated_at TEXT
    );
    CREATE TABLE wp_vie_room_price (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        room_id INTEGER NOT NULL,
        date TEXT NOT NULL,
        price INTEGER NOT NULL,
        extra_adult_price INTEGER DEFAULT 0,
        stock INTEGER DEFAULT 0,
        is_active INTEGER DEFAULT 1,
        source TEXT DEFAULT 'manual'
    );
    CREATE TABLE wp_vie_surcharge (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        room_id INTEGER NOT NULL,
        guest_type TEXT NOT NULL,
        label TEXT NOT NULL,
        age_from INTEGER NOT NULL,
        age_to INTEGER NOT NULL,
        child_index_min INTEGER DEFAULT 1,
        child_index_max INTEGER,
        amount INTEGER NOT NULL,
        is_free INTEGER DEFAULT 0,
        sort_order INTEGER DEFAULT 0,
        is_active INTEGER DEFAULT 1,
        created_at TEXT,
        updated_at TEXT
    );
    CREATE TABLE wp_vie_surcharge_price (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        surcharge_id INTEGER NOT NULL,
        date TEXT NOT NULL,
        amount INTEGER NOT NULL,
        is_active INTEGER DEFAULT 1
    );
    CREATE TABLE wp_vie_ticket_price (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        hotel_id INTEGER NOT NULL,
        route_id INTEGER DEFAULT 0,
        date TEXT NOT NULL,
        ticket_price INTEGER NOT NULL,
        is_active INTEGER DEFAULT 1
    );
    CREATE TABLE wp_vie_order (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        status TEXT NOT NULL
    );
    CREATE TABLE wp_vie_order_item (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        order_id INTEGER NOT NULL,
        hotel_id INTEGER NOT NULL,
        room_id INTEGER NOT NULL,
        status TEXT NOT NULL
    );
    CREATE TABLE wp_vie_activity_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        actor_user_id INTEGER,
        entity_type TEXT,
        entity_id INTEGER,
        action TEXT,
        before_json TEXT,
        after_json TEXT,
        ip TEXT,
        user_agent TEXT,
        created_at TEXT
    );
    SQL);

    $GLOBALS['wpdb'] = new HotelFixesWpdb($pdo);

    // Wire simulated save_post_hotel hook exactly like AdminBootstrap::onSavePost
    $GLOBALS['hotel_test_save_hook'] = static function (int $postId, WP_Post $post): void {
        Container::get(HotelSyncService::class)->pullFromPost($postId, $post);
    };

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

    // --- PRC-11: HotelController::store syncs draft post, address, thumbnail ---
    $storeReq = new WP_REST_Request('POST', '/hotels');
    $storeReq->set_json_params([
        'name'           => 'Hidden Boutique Hotel',
        'breakfast_type' => 'buffet',
        'address'        => '88 Trần Phú, Vũng Tàu',
        'thumbnail_id'   => 77,
        'is_active'      => false,
    ]);
    $storeResp = HotelController::store($storeReq);
    $createdHotel = $storeResp->get_data()['data'] ?? [];
    $postId = (int) ($createdHotel['post_id'] ?? 0);
    $post   = get_post($postId);

    $assert('PRC-11: store returns 201 and assigns post_id', $storeResp->get_status() === 201 && $postId > 0);
    $assert('PRC-11: inactive hotel creates WP post as draft', $post !== null && $post->post_status === 'draft', 'got ' . ($post->post_status ?? 'null'));
    $assert('PRC-11: store pushes hotel_address meta to WP post', get_post_meta($postId, 'hotel_address', true) === '88 Trần Phú, Vũng Tàu');
    $assert('PRC-11: store pushes _thumbnail_id meta to WP post', get_post_meta($postId, '_thumbnail_id', true) === 77);

    // Thumbnail removal: pushToPost with 0 / null deletes _thumbnail_id on WP post
    $updReq = new WP_REST_Request('PUT', '/hotels/' . $createdHotel['id']);
    $updReq->set_param('id', $createdHotel['id']);
    $updReq->set_json_params([
        'breakfast_type' => 'buffet',
        'thumbnail_id'   => 0,
    ]);
    $updResp = HotelController::update($updReq);
    $assert('PRC-11: clearing thumbnail_id deletes _thumbnail_id post meta', $updResp->get_status() === 200 && get_post_meta($postId, '_thumbnail_id', true) === '');

    // Thumbnail removal: pullFromPost with no _thumbnail_id clears vie_hotel.thumbnail_id to null
    update_post_meta($postId, '_thumbnail_id', 99);
    Container::get(HotelSyncService::class)->pullFromPost($postId, $post);
    $assert('PRC-11: pullFromPost syncs non-zero thumbnail_id to vie_hotel', Container::get(HotelRepository::class)->find((int) $createdHotel['id'])['thumbnail_id'] === 99);

    delete_post_thumbnail($postId);
    Container::get(HotelSyncService::class)->pullFromPost($postId, $post);
    $reloaded = Container::get(HotelRepository::class)->find((int) $createdHotel['id']);
    $assert('PRC-11: pullFromPost clears vie_hotel.thumbnail_id to null when post thumbnail removed', $reloaded['thumbnail_id'] === null, 'got ' . var_export($reloaded['thumbnail_id'], true));

    // --- ORD-15: HotelDeleteService trashes WP post & backfillAll does not resurrect ---
    $delHotelReq = new WP_REST_Request('DELETE', '/hotels/' . $createdHotel['id']);
    $delHotelReq->set_param('id', $createdHotel['id']);
    $delHotelResp = HotelController::destroy($delHotelReq);
    $assert('ORD-15: deleting hotel returns 204', $delHotelResp->get_status() === 204);
    $assert('ORD-15: linked WP post is trashed', get_post($postId)?->post_status === 'trash');
    $assert('ORD-15: hotel is not resurrected during wp_trash_post save_post hook', Container::get(HotelRepository::class)->findByPostId($postId) === null);

    $trashLogCount = (int) $pdo->query("SELECT COUNT(*) FROM wp_vie_activity_log WHERE entity_type = 'hotel' AND action = 'trash_wp_post'")->fetchColumn();
    $assert('ORD-15: trash_wp_post action is logged in activity_log', $trashLogCount === 1);

    $backfillStats = Container::get(HotelSyncService::class)->backfillAll();
    $assert('ORD-15: backfillAll does not re-create deleted/trashed hotel', $backfillStats['created'] === 0 && Container::get(HotelRepository::class)->findByPostId($postId) === null);

    // --- PRC-10: RoomDeleteService & SurchargeController::destroy ---
    $h2Req = new WP_REST_Request('POST', '/hotels');
    $h2Req->set_json_params([
        'name'           => 'Active Resort',
        'breakfast_type' => 'buffet',
        'is_active'      => true,
    ]);
    $hotel2Id = (int) (HotelController::store($h2Req)->get_data()['data']['id'] ?? 0);

    $pdo->exec("INSERT INTO wp_vie_room (id, hotel_id, name, included_adults, max_adults, max_children, base_price, extra_adult_price, free_children_count, is_active) VALUES (50, {$hotel2Id}, 'Ocean Suite', 2, 3, 2, 2500000, 500000, 1, 1)");
    $pdo->exec("INSERT INTO wp_vie_room_price (room_id, date, price, stock, is_active) VALUES (50, '2026-12-01', 2500000, 3, 1)");
    $pdo->exec("INSERT INTO wp_vie_surcharge (id, room_id, guest_type, label, age_from, age_to, amount, is_active) VALUES (60, 50, 'child', 'Child 6-11', 6, 11, 250000, 1)");
    $pdo->exec("INSERT INTO wp_vie_surcharge (id, room_id, guest_type, label, age_from, age_to, amount, is_active) VALUES (61, 50, 'child', 'Extra surcharge', 6, 11, 300000, 1)");
    $pdo->exec("INSERT INTO wp_vie_surcharge_price (surcharge_id, date, amount, is_active) VALUES (60, '2026-12-01', 280000, 1)");
    $pdo->exec("INSERT INTO wp_vie_surcharge_price (surcharge_id, date, amount, is_active) VALUES (61, '2026-12-01', 350000, 1)");

    // SurchargeController::destroy cascades surcharge_price for surcharge #61
    $delSurReq = new WP_REST_Request('DELETE', '/surcharges/61');
    $delSurReq->set_param('id', 61);
    $delSurResp = SurchargeController::destroy($delSurReq);
    $orphanSurPrices61 = (int) $pdo->query('SELECT COUNT(*) FROM wp_vie_surcharge_price WHERE surcharge_id = 61')->fetchColumn();
    $assert('PRC-10: SurchargeController::destroy deletes surcharge and its surcharge_price rows', $delSurResp->get_status() === 204 && $orphanSurPrices61 === 0);

    // Active order referencing room 50 blocks RoomController::destroy with 409 room_in_use
    $pdo->exec("INSERT INTO wp_vie_order (id, status) VALUES (1, 'pending')");
    $pdo->exec("INSERT INTO wp_vie_order_item (id, order_id, hotel_id, room_id, status) VALUES (1, 1, {$hotel2Id}, 50, 'active')");

    $delRoomBlockedReq = new WP_REST_Request('DELETE', '/rooms/50');
    $delRoomBlockedReq->set_param('id', 50);
    $blockedResp = RoomController::destroy($delRoomBlockedReq);
    $blockedCode = $blockedResp->get_data()['errors'][0]['code'] ?? null;
    $assert('PRC-10: deleting room with active order returns 409 room_in_use', $blockedResp->get_status() === 409 && $blockedCode === 'room_in_use');
    $assert('PRC-10: blocked delete keeps room and room_price intact', (int) $pdo->query('SELECT COUNT(*) FROM wp_vie_room WHERE id = 50')->fetchColumn() === 1 && (int) $pdo->query('SELECT COUNT(*) FROM wp_vie_room_price WHERE room_id = 50')->fetchColumn() === 1);

    // Once order is cancelled, deleting room 50 succeeds and cascades all child rows
    $pdo->exec("UPDATE wp_vie_order SET status = 'cancelled' WHERE id = 1");
    $delRoomOkResp = RoomController::destroy($delRoomBlockedReq);
    $assert('PRC-10: deleting room with only cancelled orders returns 204', $delRoomOkResp->get_status() === 204);
    $assert('PRC-10: room row deleted', (int) $pdo->query('SELECT COUNT(*) FROM wp_vie_room WHERE id = 50')->fetchColumn() === 0);
    $assert('PRC-10: no orphan vie_room_price rows', (int) $pdo->query('SELECT COUNT(*) FROM wp_vie_room_price WHERE room_id = 50')->fetchColumn() === 0);
    $assert('PRC-10: no orphan vie_surcharge rows', (int) $pdo->query('SELECT COUNT(*) FROM wp_vie_surcharge WHERE room_id = 50')->fetchColumn() === 0);
    $assert('PRC-10: no orphan vie_surcharge_price rows', (int) $pdo->query('SELECT COUNT(*) FROM wp_vie_surcharge_price WHERE surcharge_id = 60')->fetchColumn() === 0);

    echo "\n--- Hotel & room fixes: {$pass} passed, {$fail} failed ---\n";
    exit($fail === 0 ? 0 : 1);
}
