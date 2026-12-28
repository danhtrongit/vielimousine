<?php
declare(strict_types=1);

namespace Vie\Schema;

/** Khóa API cho ứng dụng/hệ thống bên ngoài. Chỉ lưu SHA-256 của khóa, không bao giờ lưu bản rõ. */
final class ApiKeySchema
{
    public const VERSION = '1.0.0';

    public static function install(\wpdb $wpdb): void
    {
        $table   = $wpdb->prefix . 'vie_api_key';
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            prefix VARCHAR(20) NOT NULL,
            hash CHAR(64) NOT NULL,
            scopes LONGTEXT NOT NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            expires_at DATE DEFAULT NULL,
            last_used_at DATETIME DEFAULT NULL,
            last_used_ip VARCHAR(45) DEFAULT NULL,
            revoked_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_hash (hash),
            KEY idx_created_by (created_by)
        ) ENGINE=InnoDB {$charset};";

        dbDelta($sql);
    }
}
