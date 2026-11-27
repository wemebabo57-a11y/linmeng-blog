<?php
/**
 * 商业版增量升级：仅补充字段和表，保留既有数据。
 * 使用原生 PDO，避免 Database 初始化期间递归调用 db()。
 */
class SchemaUpgrade
{
    private const VERSION_KEY = '_app_schema_version';
    private const VERSION = '2.7.0';

    public static function apply(PDO $pdo): bool
    {
        try {
            $version = $pdo->prepare('SELECT setting_value FROM app_setting WHERE setting_key = ? LIMIT 1');
            $version->execute([self::VERSION_KEY]);
            if ((string)$version->fetchColumn() === self::VERSION) {
                return true;
            }

            self::ensureColumn($pdo, 'app_admin', 'bio', 'TEXT NULL');
            self::ensureColumn($pdo, 'app_admin', 'website', 'VARCHAR(255) NULL');
            self::ensureColumn($pdo, 'app_link', 'email', "VARCHAR(254) NOT NULL DEFAULT ''");
            self::ensureColumn($pdo, 'app_admin', 'linuxdo_id', 'VARCHAR(64) NULL');
            self::ensureColumn($pdo, 'app_admin', 'linuxdo_username', 'VARCHAR(255) NULL');
            self::ensureColumn($pdo, 'app_comment', 'city', "VARCHAR(64) NOT NULL DEFAULT ''");
            self::ensureColumn($pdo, 'app_comment', 'browser', "VARCHAR(32) NOT NULL DEFAULT ''");
            self::ensureColumn($pdo, 'app_link_apply', 'site_avatar', "VARCHAR(500) NOT NULL DEFAULT ''");

            $pdo->exec("CREATE TABLE IF NOT EXISTS `app_diary` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `title` VARCHAR(200) NOT NULL DEFAULT '',
                `content` MEDIUMTEXT NOT NULL,
                `images` TEXT NOT NULL,
                `mood` VARCHAR(30) NOT NULL DEFAULT '',
                `weather` VARCHAR(30) NOT NULL DEFAULT '',
                `status` TINYINT NOT NULL DEFAULT 1,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_status_created` (`status`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $pdo->exec("CREATE TABLE IF NOT EXISTS `app_live2d_model` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `name` VARCHAR(100) NOT NULL,
                `model_json_url` VARCHAR(500) NOT NULL,
                `preview_url` VARCHAR(500) NOT NULL DEFAULT '',
                `enabled` TINYINT NOT NULL DEFAULT 1,
                `sort_order` INT NOT NULL DEFAULT 0,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_enabled_sort` (`enabled`, `sort_order`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $pdo->exec("CREATE TABLE IF NOT EXISTS `app_agent` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `admin_id` INT UNSIGNED NOT NULL,
                `kind` VARCHAR(10) NOT NULL DEFAULT 'ai',
                `model_type` VARCHAR(16) NOT NULL DEFAULT 'text',
                `provider_id` INT UNSIGNED NOT NULL DEFAULT 0,
                `permissions` VARCHAR(255) NOT NULL DEFAULT '',
                `token_hash` CHAR(64) NOT NULL DEFAULT '',
                `token_enc` TEXT NULL,
                `token_hint` VARCHAR(24) NOT NULL DEFAULT '',
                `instructions` TEXT NULL,
                `heartbeat_at` DATETIME NULL,
                `last_action_at` DATETIME NULL,
                `last_action` VARCHAR(64) NOT NULL DEFAULT '',
                `status` TINYINT(1) NOT NULL DEFAULT 1,
                `created_at` DATETIME NOT NULL,
                `updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_agent_admin` (`admin_id`),
                KEY `idx_agent_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $pdo->exec("CREATE TABLE IF NOT EXISTS `app_agent_log` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `agent_id` INT UNSIGNED NOT NULL,
                `action` VARCHAR(64) NOT NULL DEFAULT '',
                `result` VARCHAR(16) NOT NULL DEFAULT 'ok',
                `message` VARCHAR(500) NOT NULL DEFAULT '',
                `ip` VARCHAR(45) NOT NULL DEFAULT '',
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_agent_log_agent` (`agent_id`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $pdo->exec("CREATE TABLE IF NOT EXISTS `app_agent_report` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `agent_id` INT UNSIGNED NOT NULL,
                `content` MEDIUMTEXT NOT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_agent_report_agent` (`agent_id`, `created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $pdo->exec("CREATE TABLE IF NOT EXISTS `app_link_health` (
                `link_id` INT UNSIGNED NOT NULL,
                `checked_url` VARCHAR(500) NOT NULL,
                `state` VARCHAR(16) NOT NULL DEFAULT 'unchecked',
                `http_code` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                `message` VARCHAR(255) NOT NULL DEFAULT '',
                `failures` INT UNSIGNED NOT NULL DEFAULT 0,
                `checked_at` DATETIME NULL,
                `last_success_at` DATETIME NULL,
                `next_check_at` DATETIME NULL,
                PRIMARY KEY (`link_id`),
                KEY `idx_next_check` (`next_check_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            // 所有步骤成功后才记版本；缺少 DDL 权限或中途失败会在下次请求重试。
            $save = $pdo->prepare('INSERT INTO app_setting (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
            $save->execute([self::VERSION_KEY, self::VERSION]);
            return true;
        } catch (Throwable $e) {
            error_log('Schema upgrade incomplete: ' . $e->getMessage());
            return false;
        }
    }

    private static function ensureColumn(PDO $pdo, string $table, string $column, string $definition): void
    {
        // 表和列都来自上面的固定常量，不接受请求输入。
        $sql = "SHOW COLUMNS FROM `{$table}` LIKE " . $pdo->quote($column);
        if ($pdo->query($sql)->fetch(PDO::FETCH_ASSOC)) {
            return;
        }
        try {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
        } catch (PDOException $e) {
            // 两个请求可能同时升级；只有确认另一请求已补列时才忽略竞态。
            if (!$pdo->query($sql)->fetch(PDO::FETCH_ASSOC)) {
                throw $e;
            }
        }
    }
}
