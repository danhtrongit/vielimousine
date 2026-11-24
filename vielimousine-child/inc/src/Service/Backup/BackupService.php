<?php
declare(strict_types=1);

namespace Vie\Service\Backup;

/**
 * Sao lưu/phục hồi các bảng vie_* bằng PHP thuần (không cần mysqldump/shell_exec).
 * Mọi thao tác bị giới hạn ở các bảng có tiền tố $wpdb->prefix.'vie_'.
 */
final class BackupService
{
    public static function allowPrefix(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'vie_';
    }

    public static function isAllowed(string $table): bool
    {
        return str_starts_with($table, self::allowPrefix());
    }

    /**
     * Thư mục chứa auto-snapshot, đã chặn truy cập HTTP (.htaccess deny-all + index.php).
     * Tránh để dump SQL (chứa PII/tài chính) tải được trực tiếp qua URL uploads.
     */
    public static function backupDir(): string
    {
        $dir = wp_upload_dir()['basedir'] . '/vie-backups';
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        $ht = $dir . '/.htaccess';
        if (!is_file($ht)) {
            file_put_contents(
                $ht,
                "# Vielimousine backups — chặn truy cập HTTP\nRequire all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n"
            );
        }
        $idx = $dir . '/index.php';
        if (!is_file($idx)) {
            file_put_contents($idx, "<?php // Silence is golden.\n");
        }
        return $dir;
    }

    /** @return array<int,array{name:string,rows:int,size_mb:float}> */
    public static function listTables(): array
    {
        global $wpdb;
        $like = $wpdb->esc_like(self::allowPrefix()) . '%';
        $names = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT table_name AS n, ROUND((data_length+index_length)/1024/1024,2) AS mb
                 FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name LIKE %s
                 ORDER BY table_name",
                $like
            ),
            ARRAY_A
        );
        $out = [];
        foreach ((array) $names as $r) {
            $name = (string) $r['n'];
            if (!self::isAllowed($name) || !preg_match('/^[A-Za-z0-9_]+$/', $name)) {
                continue;
            }
            $out[] = [
                'name'    => $name,
                'rows'    => (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$name}`"),
                'size_mb' => (float) $r['mb'],
            ];
        }
        return $out;
    }

    /** Sinh SQL dump cho các bảng (chỉ bảng được phép). */
    public static function export(array $tables): string
    {
        global $wpdb;
        $valid = array_values(array_filter($tables, static fn($t) => self::isAllowed((string) $t) && preg_match('/^[A-Za-z0-9_]+$/', (string) $t)));
        $out  = "-- Vielimousine backup " . gmdate('Y-m-d H:i:s') . " UTC\n";
        $out .= "-- tables: " . implode(', ', $valid) . "\n";
        $out .= "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";

        foreach ($tables as $t) {
            $t = (string) $t;
            if (!self::isAllowed($t)) {
                continue;
            }
            if (!preg_match('/^[A-Za-z0-9_]+$/', $t)) {
                continue; // tên bảng không hợp lệ — chặn injection qua identifier
            }
            $create = $wpdb->get_row("SHOW CREATE TABLE `{$t}`", ARRAY_N);
            if (!$create || !isset($create[1])) {
                continue; // bảng không tồn tại
            }
            $out .= "DROP TABLE IF EXISTS `{$t}`;\n" . $create[1] . ";\n\n";

            $rows = $wpdb->get_results("SELECT * FROM `{$t}`", ARRAY_A);
            if ($rows) {
                $colList = '`' . implode('`,`', array_keys($rows[0])) . '`';
                $batch = [];
                foreach ($rows as $row) {
                    $vals = array_map(
                        static fn($v) => $v === null ? 'NULL' : "'" . esc_sql((string) $v) . "'",
                        array_values($row)
                    );
                    $batch[] = '(' . implode(',', $vals) . ')';
                    if (count($batch) >= 500) {
                        $out .= "INSERT INTO `{$t}` ({$colList}) VALUES\n" . implode(",\n", $batch) . ";\n";
                        $batch = [];
                    }
                }
                if ($batch) {
                    $out .= "INSERT INTO `{$t}` ({$colList}) VALUES\n" . implode(",\n", $batch) . ";\n";
                }
            }
            $out .= "\n";
        }

        $out .= "SET FOREIGN_KEY_CHECKS=1;\n";
        return $out;
    }

    private const TABLE_VERB_RE = '/^(?:DROP\s+TABLE(?:\s+IF\s+EXISTS)?'
        . '|TRUNCATE(?:\s+TABLE)?'
        . '|CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?'
        . '|ALTER\s+TABLE'
        . '|RENAME\s+TABLE'
        . '|INSERT(?:\s+IGNORE)?\s+INTO'
        . '|REPLACE(?:\s+INTO)?'
        . '|UPDATE(?:\s+LOW_PRIORITY)?(?:\s+IGNORE)?'
        . '|DELETE(?:\s+FROM)?'
        . ')\s+`?([A-Za-z0-9_]+)`?/i';

    /**
     * Dịch prefix nguồn sang prefix hiện tại, sau đó trích xuất danh sách bảng `vie_*`
     * được tham chiếu trong bản sao lưu (phục vụ tạo auto-snapshot trước khi restore,
     * kể cả khi file dump xuất từ site khác prefix như `wpte_vie_*` -> `wp_vie_*`).
     *
     * @return array<int,string>
     */
    public static function referencedTables(string $sql): array
    {
        global $wpdb;
        $translated = self::translateViePrefix($sql, (string) $wpdb->prefix);
        $found      = [];
        foreach (self::splitStatements($translated) as $stmt) {
            if (preg_match(self::TABLE_VERB_RE, $stmt, $mm)) {
                $found[] = $mm[1];
            }
        }
        return array_values(array_filter(array_unique($found), [self::class, 'isAllowed']));
    }

    /**
     * Kiểm tra toàn bộ câu lệnh và tên bảng sau khi dịch prefix; ném RuntimeException nếu
     * chạm bảng ngoài allowlist hoặc chứa câu lệnh không cho phép.
     *
     * @return array{sql:string,tables:array<int,string>}
     */
    public static function assertAllowedSql(string $sql): array
    {
        global $wpdb;
        $wpPrefix = (string) $wpdb->prefix;
        $sql      = self::translateViePrefix($sql, $wpPrefix);

        // (a) Tên bảng đứng ngay sau verb ở đầu mỗi câu lệnh.
        $statements = self::splitStatements($sql);
        $m1 = [];
        foreach ($statements as $stmt) {
            if (preg_match(self::TABLE_VERB_RE, $stmt, $mm)) {
                $m1[] = $mm[1];
            }
        }

        // Bóc bỏ string literal ('...') và comment trước khi quét regex toàn cục để không
        // bắt nhầm dữ liệu text trong INSERT và không bỏ sót bảng ngoài nháy đơn.
        $stripped = self::stripStringLiteralsAndComments($sql);

        // (b) Mọi tên đích của RENAME ... TO ...
        preg_match_all('/RENAME\s+TABLE\s+`?[A-Za-z0-9_]+`?\s+TO\s+`?([A-Za-z0-9_]+)`?/i', $stripped, $m2);
        // (c) Lớp bảo vệ tổng quát: mọi identifier backtick mang tiền tố WP hiện tại.
        preg_match_all('/`(' . preg_quote($wpPrefix, '/') . '[A-Za-z0-9_]+)`/i', $stripped, $m3);

        // (d) MySQL THỰC THI nội dung comment dạng /*!NNNNN ... */ dù bộ tách câu lệnh bỏ qua comment:
        //     quét mọi định danh có tiền tố WP bên trong các comment này (chỉ có thể dương tính giả, không bỏ sót).
        $m4 = [[], []];
        if (preg_match_all('/\/\*!.*?\*\//s', $sql, $execComments)) {
            preg_match_all('/`?(' . preg_quote($wpPrefix, '/') . '[A-Za-z0-9_]+)`?/i', implode(' ', $execComments[0]), $m4);
        }

        $tables = array_values(array_unique(array_merge($m1, $m2[1], $m3[1], $m4[1])));
        $bad    = array_values(array_filter($tables, static fn($t) => !self::isAllowed($t)));
        if ($bad !== []) {
            throw new \RuntimeException('Bảng ngoài phạm vi cho phép: ' . implode(', ', $bad));
        }

        // Allowlist dạng câu lệnh (positive).
        self::assertStatementsAllowed($sql);

        return ['sql' => $sql, 'tables' => $tables];
    }

    /**
     * Phục hồi từ SQL. Quét tên bảng trước: nếu có bảng ngoài allowlist -> ném RuntimeException,
     * KHÔNG thực thi gì. Thực thi nguyên khối qua mysqli_multi_query (server tự parse), sau đó
     * reset các option version/one-shot migration và chạy lại SchemaManager::install() để nâng
     * cấp schema nếu file sao lưu từ phiên bản cũ.
     *
     * @return array{tables_restored:array<int,string>,statements:int,errors:array<int,string>,schema_upgraded:bool}
     */
    public static function restore(string $sql): array
    {
        global $wpdb;

        $checked = self::assertAllowedSql($sql);
        $sql     = $checked['sql'];
        $tables  = $checked['tables'];

        $dbh    = $wpdb->dbh ?? null;
        $full   = "SET FOREIGN_KEY_CHECKS=0;\n" . $sql . "\nSET FOREIGN_KEY_CHECKS=1;\n";
        $errors = [];
        $stmts  = 0;

        if ($dbh instanceof \mysqli) {
            if (!mysqli_multi_query($dbh, $full)) {
                $errors[] = mysqli_error($dbh) ?: 'multi_query failed';
            } else {
                do {
                    $stmts++;
                    if ($r = mysqli_store_result($dbh)) {
                        mysqli_free_result($r);
                    }
                    if (!mysqli_more_results($dbh)) {
                        break;
                    }
                } while (mysqli_next_result($dbh));
                $e = mysqli_error($dbh);
                if ($e !== '') {
                    $errors[] = $e;
                }
                while (mysqli_more_results($dbh) && @mysqli_next_result($dbh)) {
                    if ($r = mysqli_store_result($dbh)) {
                        mysqli_free_result($r);
                    }
                }
            }
            @mysqli_query($dbh, 'SET FOREIGN_KEY_CHECKS=1');
        } else {
            // Fallback cho môi trường test/stub không có kết nối mysqli trực tiếp.
            foreach (self::splitStatements($full) as $stmt) {
                $stmts++;
                $res = $wpdb->query($stmt);
                if ($res === false || (string) ($wpdb->last_error ?? '') !== '') {
                    $errors[] = (string) (($wpdb->last_error ?? '') ?: 'query failed');
                    $wpdb->last_error = '';
                }
            }
        }

        if (method_exists($wpdb, 'flush')) {
            $wpdb->flush();
        }

        // Reset schema version + các cờ one-shot migration (ngay cả khi có lỗi một phần)
        // để SchemaManager::install() bù lại cột/bảng mới nếu bản dump thuộc schema cũ.
        foreach (\Vie\Schema\SchemaManager::MIGRATION_OPTIONS as $opt) {
            if (function_exists('delete_option')) {
                delete_option($opt);
            }
        }
        \Vie\Schema\SchemaManager::reset();
        \Vie\Schema\SchemaManager::install();

        return [
            'tables_restored' => $tables,
            'statements'      => $stmts,
            'errors'          => $errors,
            'schema_upgraded' => true,
        ];
    }

    /**
     * Dịch prefix nguồn của các bảng vie_ trong dump sang prefix của site hiện tại.
     * Phát hiện prefix nguồn từ tên bảng (sau DROP/CREATE/INSERT/TRUNCATE) có dạng `<prefix>vie_<name>`,
     * rồi thay `<src>vie_` -> `<local>vie_` ngoài chuỗi nháy đơn và comment (hỗ trợ cả định danh
     * có hoặc không có backtick).
     *
     * An toàn allowlist: chỉ dịch định danh chứa "vie_" → bảng non-vie (vd `wpte_users`)
     * KHÔNG bị dịch, vẫn giữ prefix lạ và bị isAllowed() từ chối như cũ.
     */
    public static function translateViePrefix(string $sql, ?string $localPrefix = null): string
    {
        global $wpdb;
        $localPrefix    = $localPrefix ?? (string) ($wpdb->prefix ?? '');
        $localViePrefix = $localPrefix . 'vie_';
        $stripped       = self::stripStringLiteralsAndComments($sql);

        preg_match_all(
            '/(?:DROP\s+TABLE(?:\s+IF\s+EXISTS)?'
          . '|CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?'
          . '|INSERT(?:\s+IGNORE)?\s+INTO'
          . '|TRUNCATE(?:\s+TABLE)?'
          . '|ALTER\s+TABLE)\s+`?([A-Za-z0-9_]*?vie_)[A-Za-z0-9_]+`?/i',
            $stripped,
            $m
        );
        $sources = array_values(array_unique($m[1] ?? []));
        $sources = array_values(array_filter($sources, static fn($s) => $s !== $localViePrefix));
        if ($sources === []) {
            return $sql;
        }

        return self::transformNonStringSegments($sql, static function (string $seg, bool $isBacktick) use ($sources, $localViePrefix): string {
            if ($isBacktick) {
                // $seg là dạng `identifier`
                $inner = substr($seg, 1, -1);
                foreach ($sources as $srcViePrefix) {
                    if (stripos($inner, $srcViePrefix) === 0) {
                        return '`' . $localViePrefix . substr($inner, strlen($srcViePrefix)) . '`';
                    }
                }
                return $seg;
            }
            foreach ($sources as $srcViePrefix) {
                $seg = (string) preg_replace(
                    '/\b' . preg_quote($srcViePrefix, '/') . '([A-Za-z0-9_]+)\b/i',
                    $localViePrefix . '$1',
                    $seg
                );
            }
            return $seg;
        });
    }

    /**
     * Thay thế mọi chuỗi '...' bằng '' và loại bỏ comment SQL để quét tên bảng an toàn.
     */
    private static function stripStringLiteralsAndComments(string $sql): string
    {
        $out    = '';
        $len    = strlen($sql);
        $inStr  = false;
        $inTick = false;
        $i      = 0;

        while ($i < $len) {
            $ch = $sql[$i];
            if ($inStr) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i += 2;
                    continue;
                }
                if ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $i += 2;
                        continue;
                    }
                    $inStr = false;
                    $out  .= "''";
                }
                $i++;
                continue;
            }
            if ($inTick) {
                $out .= $ch;
                if ($ch === '`') {
                    $inTick = false;
                }
                $i++;
                continue;
            }
            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-'
                && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            if ($ch === '#') {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $i += 2;
                while ($i + 1 < $len && !($sql[$i] === '*' && $sql[$i + 1] === '/')) {
                    $i++;
                }
                $i += 2;
                $out .= ' ';
                continue;
            }
            if ($ch === "'") {
                $inStr = true;
                $i++;
                continue;
            }
            if ($ch === '`') {
                $inTick = true;
                $out   .= $ch;
                $i++;
                continue;
            }
            $out .= $ch;
            $i++;
        }
        return $out;
    }

    /**
     * Áp dụng hàm biến đổi lên các phân đoạn SQL nằm ngoài chuỗi nháy đơn và comment,
     * giữ nguyên tuyệt đối nội dung chuỗi '...' và comment.
     *
     * @param callable(string,bool):string $fn ($segment, $isBacktickIdentifier)
     */
    private static function transformNonStringSegments(string $sql, callable $fn): string
    {
        $out      = '';
        $plainBuf = '';
        $len      = strlen($sql);
        $i        = 0;

        $flushPlain = static function () use (&$out, &$plainBuf, $fn): void {
            if ($plainBuf !== '') {
                $out     .= $fn($plainBuf, false);
                $plainBuf = '';
            }
        };

        while ($i < $len) {
            $ch = $sql[$i];

            // String literal '...'
            if ($ch === "'") {
                $flushPlain();
                $lit = "'";
                $i++;
                while ($i < $len) {
                    $c = $sql[$i];
                    $lit .= $c;
                    if ($c === '\\' && $i + 1 < $len) {
                        $lit .= $sql[$i + 1];
                        $i += 2;
                        continue;
                    }
                    if ($c === "'") {
                        if ($i + 1 < $len && $sql[$i + 1] === "'") {
                            $lit .= "'";
                            $i += 2;
                            continue;
                        }
                        $i++;
                        break;
                    }
                    $i++;
                }
                $out .= $lit;
                continue;
            }

            // Backtick identifier `...`
            if ($ch === '`') {
                $flushPlain();
                $tick = '`';
                $i++;
                while ($i < $len) {
                    $c = $sql[$i];
                    $tick .= $c;
                    $i++;
                    if ($c === '`') {
                        break;
                    }
                }
                $out .= $fn($tick, true);
                continue;
            }

            // Line comment -- ...
            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-'
                && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) {
                $flushPlain();
                $start = $i;
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                $out .= substr($sql, $start, $i - $start);
                continue;
            }

            // Line comment # ...
            if ($ch === '#') {
                $flushPlain();
                $start = $i;
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                $out .= substr($sql, $start, $i - $start);
                continue;
            }

            // Block comment /* ... */
            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $flushPlain();
                $start = $i;
                $i += 2;
                while ($i + 1 < $len && !($sql[$i] === '*' && $sql[$i + 1] === '/')) {
                    $i++;
                }
                $i = min($len, $i + 2);
                $out .= substr($sql, $start, $i - $start);
                continue;
            }

            $plainBuf .= $ch;
            $i++;
        }

        $flushPlain();
        return $out;
    }

    /**
     * Mỗi câu lệnh trong file restore phải khớp một dạng cho phép (verb đứng đầu).
     * Dump do export() sinh ra chỉ gồm: comment, SET NAMES, SET FOREIGN_KEY_CHECKS,
     * DROP TABLE IF EXISTS, CREATE TABLE, INSERT INTO. Cho thêm TRUNCATE TABLE.
     * @throws \RuntimeException nếu có câu lệnh ngoài danh sách.
     */
    private static function assertStatementsAllowed(string $sql): void
    {
        $allowed = [
            '/^SET\s+NAMES\b/i',
            '/^SET\s+FOREIGN_KEY_CHECKS\b/i',
            '/^DROP\s+TABLE\s+IF\s+EXISTS\b/i',
            '/^CREATE\s+TABLE\b/i',
            '/^INSERT(?:\s+IGNORE)?\s+INTO\b/i',
            '/^TRUNCATE(?:\s+TABLE)?\b/i',
        ];
        foreach (self::splitStatements($sql) as $stmt) {
            $ok = false;
            foreach ($allowed as $re) {
                if (preg_match($re, $stmt)) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                $preview = substr((string) preg_replace('/\s+/', ' ', $stmt), 0, 60);
                throw new \RuntimeException('Câu lệnh không thuộc danh sách cho phép: ' . $preview);
            }
        }
    }

    /**
     * Tách SQL thành từng câu lệnh, tôn trọng chuỗi nháy đơn, định danh backtick và comment
     * (dòng "--" / "#" và khối). Không split theo ';' nằm trong chuỗi/định danh.
     * @return array<int,string>
     */
    private static function splitStatements(string $sql): array
    {
        $stmts = [];
        $buf   = '';
        $len   = strlen($sql);
        $inStr = false; // trong '...'
        $inTick = false; // trong `...`
        $i = 0;

        while ($i < $len) {
            $ch = $sql[$i];

            if ($inStr) {
                $buf .= $ch;
                if ($ch === '\\' && $i + 1 < $len) { // escape: nuốt ký tự kế
                    $buf .= $sql[$i + 1];
                    $i += 2;
                    continue;
                }
                if ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") { // '' = nháy đơn thoát
                        $buf .= "'";
                        $i += 2;
                        continue;
                    }
                    $inStr = false;
                }
                $i++;
                continue;
            }

            if ($inTick) {
                $buf .= $ch;
                if ($ch === '`') {
                    $inTick = false;
                }
                $i++;
                continue;
            }

            // Ngoài chuỗi/backtick: bỏ qua comment.
            if ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-'
                && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            if ($ch === '#') {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            if ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $i += 2;
                while ($i + 1 < $len && !($sql[$i] === '*' && $sql[$i + 1] === '/')) {
                    $i++;
                }
                $i += 2;
                continue;
            }

            if ($ch === "'") {
                $inStr = true;
                $buf  .= $ch;
                $i++;
                continue;
            }
            if ($ch === '`') {
                $inTick = true;
                $buf   .= $ch;
                $i++;
                continue;
            }

            if ($ch === ';') {
                $s = trim($buf);
                if ($s !== '') {
                    $stmts[] = $s;
                }
                $buf = '';
                $i++;
                continue;
            }

            $buf .= $ch;
            $i++;
        }

        $s = trim($buf);
        if ($s !== '') {
            $stmts[] = $s;
        }
        return $stmts;
    }
}
