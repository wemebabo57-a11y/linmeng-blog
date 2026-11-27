<?php
require_once __DIR__ . '/ArticleStorageLock.php';

/**
 * 备份核心库 v1.0
 *
 * 统一提供「导出 → 打包 zip」与「上传 zip → 原样还原」的双向能力，
 * 导出格式（与后台备份页保持完全一致，即"导出的原格式"）：
 *
 *   database.sql        数据库结构与数据
 *   articles/*.md       全部文章 Markdown 源文件
 *   config-profile.txt  脱敏配置清单（仅说明，不参与还原）
 *
 * 本文件不依赖 .env / config.php，可被安装向导（尚未生成配置时）与后台复用。
 */

class Backup
{
    /** 导出包内文章目录前缀 */
    public const ARTICLE_PREFIX = 'articles/';

    /**
     * app_setting 敏感键匹配（密码/密钥/Token），导出时脱敏。
     * 只匹配“完整语义段”，避免把 smtp_host / smtp_username 等非敏感项也跳过，
     * 同时覆盖 captcha_key / web_key / probe_key 这类以 _key 结尾的凭据。
     */
    public const SENSITIVE_SETTING_RE = '/(^|_)(PASS|PASSWD|PASSWORD|PWD|SECRET|TOKEN|PRIVATE[_-]?KEY|API[_-]?KEY|WEB[_-]?KEY|PROBE[_-]?KEY|CAPTCHA[_-]?KEY)(_|$)/i';

    /** database.sql 体积上限：防恶意大包撑爆 splitSql 内存（DoS），超限直接拒绝还原 */
    public const MAX_SQL_BYTES = 200 * 1024 * 1024;

    /** 敏感配置在备份中的占位值（导入时跳过，不覆盖现站真实密钥） */
    public const MASKED_SETTING_VALUE = '***MASKED***';

    /**
     * 判断是否为敏感配置键
     */
    public static function isSensitiveSettingKey(string $key): bool
    {
        return (bool)preg_match(self::SENSITIVE_SETTING_RE, $key);
    }

    /**
     * 文章 Markdown 目录的绝对路径
     */
    public static function articlesDir(string $root): string
    {
        return rtrim($root, '/\\') . '/includes/articles';
    }

    /* ------------------------------------------------------------------ *
     * 导出
     * ------------------------------------------------------------------ */

    /**
     * 生成完整的备份 zip，返回临时文件绝对路径（调用方负责 unlink）
     *
     * @throws RuntimeException
     */
    public static function exportZip(PDO $pdo, string $root, string $dbName = ''): string
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('当前 PHP 未启用 ZipArchive 扩展，无法生成压缩包。');
        }

        // Hold before the database snapshot and through close(): ZipArchive may
        // read addFile() inputs only when closing. Editors publish immutable new
        // sources freely, but ArticleContent postpones deleting the old sources.
        $sourceLock = ArticleStorageLock::acquire($root, false);
        $tmpFile = null;
        $zip = null;
        $zipOpen = false;
        try {
            $tmpFile = tempnam(sys_get_temp_dir(), 'lmbak_');
            if ($tmpFile === false) {
                throw new RuntimeException('无法创建临时文件，请检查系统临时目录权限。');
            }
            $zip = new ZipArchive();
            if ($zip->open($tmpFile, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('无法创建 zip 压缩包。');
            }
            $zipOpen = true;

            // 1. 数据库导出为 SQL
            if (!$zip->addFromString('database.sql', self::dumpDatabase($pdo, $dbName))) {
                throw new RuntimeException('写入数据库备份失败。');
            }

            // 2. 文章 Markdown
            $articlesDir = self::articlesDir($root);
            $articleCount = 0;
            if (is_dir($articlesDir)) {
                foreach (glob($articlesDir . '/*.md') ?: [] as $mdFile) {
                    if (!$zip->addFile($mdFile, self::ARTICLE_PREFIX . basename($mdFile))) {
                        throw new RuntimeException('写入文章备份失败：' . basename($mdFile));
                    }
                    $articleCount++;
                }
            }

            // 3. 脱敏配置说明（.env 原文不会打包）
            if (!$zip->addFromString('config-profile.txt', self::configProfile($root, $articleCount))) {
                throw new RuntimeException('写入备份配置说明失败。');
            }
            $closed = $zip->close();
            $zipOpen = false;
            if (!$closed) {
                throw new RuntimeException('生成压缩包失败，请稍后重试。');
            }
            return $tmpFile;
        } catch (Throwable $e) {
            if ($zipOpen) {
                try { $zip->close(); } catch (Throwable $ignored) {}
            }
            if ($tmpFile) {
                @unlink($tmpFile);
            }
            throw $e;
        } finally {
            ArticleStorageLock::release($sourceLock);
        }
    }

    /**
     * 数据库 SQL 导出（结构 + 数据，分批读取避免内存膨胀）
     *
     * 两条硬性保证，避免「备份静默漏行」：
     * 1) 整个导出跑在一致性快照事务里，所有 SELECT 读到同一时间点；
     * 2) 分页用主键键集分页（WHERE pk > ? ORDER BY pk），不用 OFFSET ——
     *    InnoDB 不保证跨语句返回顺序稳定，OFFSET 翻页会跳过或重复行。
     */
    public static function dumpDatabase(PDO $pdo, string $dbName = ''): string
    {
        $sql = [];
        $sql[] = '-- 站点数据库导出';
        $sql[] = '-- 生成时间：' . date('Y-m-d H:i:s');
        if ($dbName !== '') {
            $sql[] = '-- 数据库：' . $dbName;
        }
        $sql[] = '';
        $sql[] = 'SET NAMES utf8mb4;';
        $sql[] = 'SET FOREIGN_KEY_CHECKS = 0;';
        $sql[] = '';

        $inSnapshot = false;
        try {
            $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            $inSnapshot = true;
        } catch (Throwable $ignored) {
            try {
                $pdo->exec('START TRANSACTION');
                $inSnapshot = true;
            } catch (Throwable $ignoredToo) {
                $inSnapshot = false;
            }
        }

        try {
            $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

            foreach ($tables as $table) {
                $escapedTable = str_replace('`', '``', (string)$table);
                $quotedTable = '`' . $escapedTable . '`';

                $createRow = $pdo->query('SHOW CREATE TABLE ' . $quotedTable)->fetch(PDO::FETCH_NUM);
                $createSql = $createRow[1] ?? '';
                $sql[] = '-- ----------------------------';
                $sql[] = '-- 表结构：' . $escapedTable;
                $sql[] = '-- ----------------------------';
                $sql[] = 'DROP TABLE IF EXISTS ' . $quotedTable . ';';
                $sql[] = $createSql . ';';
                $sql[] = '';

                $keyColumns = self::primaryKeyColumns($pdo, (string)$table);
                $orderBy = $keyColumns
                    ? implode(', ', array_map(static function ($column) {
                        return '`' . str_replace('`', '``', $column) . '`';
                    }, $keyColumns))
                    : '1';
                $batchSize = 500;
                $offset = 0;
                $lastKey = [];
                $firstBatch = true;

                while (true) {
                    $select = 'SELECT * FROM ' . $quotedTable;
                    $params = [];
                    if ($keyColumns && $lastKey) {
                        $select .= ' WHERE (' . $orderBy . ') > (' . implode(', ', array_fill(0, count($keyColumns), '?')) . ')';
                        $params = $lastKey;
                    }
                    $select .= ' ORDER BY ' . $orderBy . ' LIMIT ' . $batchSize;
                    if (!$keyColumns) {
                        $select .= ' OFFSET ' . $offset; // 无主键表退化为 OFFSET（快照内排序固定）
                    }

                    $stmt = $pdo->prepare($select);
                    $stmt->execute($params);
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    if (empty($rows)) {
                        break;
                    }

                    if ($firstBatch) {
                        $sql[] = '-- 表数据：' . $escapedTable;
                        $firstBatch = false;
                    }

                    foreach ($rows as $row) {
                        // app_setting 敏感值脱敏：还原时含占位值的 INSERT 会被跳过
                        if ($escapedTable === 'app_setting'
                            && isset($row['setting_key'], $row['setting_value'])
                            && self::isSensitiveSettingKey((string)$row['setting_key'])) {
                            $row['setting_value'] = self::MASKED_SETTING_VALUE;
                        }
                        $values = [];
                        foreach ($row as $value) {
                            $values[] = self::sqlValue($pdo, $value);
                        }
                        $sql[] = 'INSERT INTO ' . $quotedTable . ' VALUES (' . implode(',', $values) . ');';
                    }

                    if ($keyColumns) {
                        $lastRow = end($rows);
                        $lastKey = [];
                        foreach ($keyColumns as $column) {
                            $lastKey[] = $lastRow[$column] ?? null;
                        }
                    } else {
                        $offset += $batchSize;
                    }

                    if (count($rows) < $batchSize) {
                        break;
                    }
                }
                $sql[] = '';
            }
        } finally {
            if ($inSnapshot) {
                try {
                    $pdo->exec('COMMIT');
                } catch (Throwable $ignored) {
                }
            }
        }

        $sql[] = 'SET FOREIGN_KEY_CHECKS = 1;';
        $sql[] = '';

        return implode("\n", $sql);
    }

    /**
     * 将字段值转为安全的 SQL 字面量（处理 NULL 与二进制）
     *
     * @param mixed $value
     */
    public static function sqlValue(PDO $pdo, $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        // 非法 UTF-8 视为二进制，用十六进制字面量导出
        if (!preg_match('//u', (string)$value)) {
            return '0x' . bin2hex((string)$value);
        }
        return $pdo->quote((string)$value);
    }

    /**
     * 读取表的主键列（按索引顺序）；无主键返回空数组
     *
     * @return array<int,string>
     */
    public static function primaryKeyColumns(PDO $pdo, string $table): array
    {
        try {
            $stmt = $pdo->query('SHOW KEYS FROM `' . str_replace('`', '``', $table) . '` WHERE Key_name = ' . $pdo->quote('PRIMARY'));
            $keys = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $ignored) {
            return [];
        }
        if (empty($keys)) {
            return [];
        }
        usort($keys, static function ($a, $b) {
            return ((int)($a['Seq_in_index'] ?? 0)) <=> ((int)($b['Seq_in_index'] ?? 0));
        });
        $columns = [];
        foreach ($keys as $key) {
            if (isset($key['Column_name']) && $key['Column_name'] !== '') {
                $columns[] = (string)$key['Column_name'];
            }
        }
        return $columns;
    }

    /**
     * 生成脱敏配置说明（仅列出键与脱敏值，不含任何明文凭据）
     */
    public static function configProfile(string $root, int $articleCount = 0): string
    {
        $envPath = rtrim($root, '/\\') . '/.env';
        $envKeys = [];
        if (is_file($envPath)) {
            foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
                    continue;
                }
                [$key, $val] = explode('=', $line, 2);
                $key = trim($key);
                $val = trim($val);
                $envKeys[$key] = preg_match('/(PASS|SECRET|KEY|TOKEN)/i', $key) ? '********' : $val;
            }
        }

        $lines = [];
        $lines[] = '站点配置清单（脱敏）';
        $lines[] = '生成时间：' . date('Y-m-d H:i:s');
        if (defined('APP_VERSION')) {
            $lines[] = '程序版本：' . APP_VERSION;
        }
        $lines[] = 'PHP 版本：' . PHP_VERSION;
        if (defined('DB_NAME')) {
            $lines[] = '数据库：' . DB_NAME . ' @ ' . (defined('DB_HOST') ? DB_HOST : '');
        }
        if (defined('SITE_URL')) {
            $lines[] = '本站地址：' . SITE_URL;
        }
        $lines[] = '导出文章 Markdown 数：' . $articleCount;
        $lines[] = '';
        $lines[] = '环境变量键值（敏感项已打码）：';
        foreach ($envKeys as $key => $val) {
            $lines[] = '  ' . $key . '=' . $val;
        }
        $lines[] = '';
        $lines[] = '说明：.env 文件本身未包含在备份中，如需还原请按上面的键名重新填写。';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /* ------------------------------------------------------------------ *
     * 导入
     * ------------------------------------------------------------------ */

    /**
     * 解析备份 zip，返回内容清单（用于导入前预览校验）
     *
     * @return array{has_sql: bool, sql_size: int, articles: int, has_profile: bool, valid: bool, message: string}
     */
    public static function inspectZip(string $zipPath): array
    {
        $info = [
            'has_sql' => false,
            'sql_size' => 0,
            'articles' => 0,
            'has_profile' => false,
            'valid' => false,
            'message' => '',
        ];

        if (!class_exists('ZipArchive')) {
            $info['message'] = '当前 PHP 未启用 ZipArchive 扩展。';
            return $info;
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            $info['message'] = '不是有效的 zip 压缩包。';
            return $info;
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false) {
                continue;
            }
            $name = str_replace('\\', '/', $name);
            $base = strtolower(basename($name));
            if ($base === 'database.sql') {
                $info['has_sql'] = true;
                $stat = $zip->statIndex($i);
                $info['sql_size'] = (int)($stat['size'] ?? 0);
            } elseif ($base === 'config-profile.txt') {
                $info['has_profile'] = true;
            } elseif (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'md') {
                $info['articles']++;
            }
        }
        $zip->close();

        // 体积上限：database.sql 会被一次性读入内存再逐字符切分，超限直接拒绝，防内存 DoS
        if ($info['has_sql'] && $info['sql_size'] > self::MAX_SQL_BYTES) {
            $info['valid'] = false;
            $info['message'] = 'database.sql 过大（约 ' . round($info['sql_size'] / 1024 / 1024, 1) . 'MB），为保护服务器内存已拒绝还原。';
            return $info;
        }

        $info['valid'] = $info['has_sql'] || $info['articles'] > 0;
        if (!$info['valid']) {
            $info['message'] = '压缩包内没有可还原的内容（需要 database.sql 或 articles/*.md）。';
        }
        return $info;
    }

    /**
     * 从备份 zip 原样还原（完全覆盖）：数据库结构+数据、文章 Markdown
     *
     * 数据安全设计（避免「还原到一半失败把现有日记/文章清空」）：
     * 1) 还原前自动生成「还原前快照」zip（cache/backups/pre-import-*.zip）；
     * 2) 预检：语句体积超过 max_allowed_packet、或某表被 DROP 却没有 CREATE 时，
     *    在动任何数据之前就报错拒绝；
     * 3) 旧表不直接 DROP，而是 RENAME 成 `<表名>__lmrestore_<时间戳>` 暂存，全部成功后才删除；
     *    中途任一语句失败（含 PHP 超时/致命错误，由 shutdown 钩子兜底）立刻把旧表 RENAME 回来。
     *    MySQL 的 DDL 会隐式提交，事务回滚对 DROP/CREATE 无效，只能靠重命名实现「可逆覆盖」。
     *
     * @param bool $restoreArticles 是否还原文章文件
     * @return array{tables:int, statements:int, articles:int, warnings:array<int,string>, snapshot:string}
     * @throws RuntimeException
     */
    public static function importZip(string $zipPath, PDO $pdo, string $root, bool $restoreArticles = true, bool $setupImport = false): array
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('当前 PHP 未启用 ZipArchive 扩展，无法读取压缩包。');
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('无法打开备份压缩包，文件可能已损坏。');
        }

        $result = ['tables' => 0, 'statements' => 0, 'articles' => 0, 'warnings' => [], 'snapshot' => ''];
        $restoreLock = null;
        $didRestoreSql = false;

        try {
            // ---------- 1. 数据库 ----------
            $sqlName = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if ($name !== false && strtolower(basename(str_replace(chr(92), '/', $name))) === 'database.sql') {
                    $sqlName = $name;
                    break;
                }
            }

            if ($sqlName === null) {
                $result['warnings'][] = '压缩包内未找到 database.sql，已跳过数据库还原。';
            } else {
                $sqlText = $zip->getFromName($sqlName);
                if ($sqlText === false) {
                    throw new RuntimeException('读取 database.sql 内容失败。');
                }
                if (strlen($sqlText) > self::MAX_SQL_BYTES) {
                    throw new RuntimeException('database.sql 过大，为保护服务器内存已拒绝还原。');
                }
                $statements = self::splitSql($sqlText);
                if ($setupImport) {
                    // 安装阶段只接受本站导出器生成的表操作，并兼容旧版 lm_ 表前缀。
                    foreach ($statements as &$statement) {
                        if (!preg_match('/^(DROP\s+TABLE\s+IF\s+EXISTS|CREATE\s+TABLE|INSERT\s+INTO)\s+`(?:app_|lm_)[A-Za-z0-9_]+`/i', $statement)) {
                            throw new RuntimeException('备份包含有安装向导不支持的 SQL 语句。');
                        }
                        $statement = preg_replace('/^(\s*(?:DROP\s+TABLE\s+IF\s+EXISTS|CREATE\s+TABLE|INSERT\s+INTO)\s+`)lm_/i', '$1app_', $statement);
                        if (preg_match('/^CREATE\s+TABLE/i', $statement)) {
                            $statement = preg_replace('/`lm_([A-Za-z0-9_]+)`/', '`app_$1`', $statement);
                        }
                    }
                    unset($statement);
                }
                // 留存现站密钥后再执行 DROP TABLE，脱敏备份不能清空现站凭据。
                $hasMaskedSettings = false;
                foreach ($statements as $candidate) {
                    if (strpos($candidate, self::MASKED_SETTING_VALUE) !== false
                        && preg_match('/^INSERT\s+INTO\s+[`"\']?(?:app_|lm_)setting[`"\']?(?=\s|\()/i', $candidate)) {
                        $hasMaskedSettings = true;
                        break;
                    }
                }
                $preservedSettings = $hasMaskedSettings ? self::snapshotSensitiveSettings($pdo) : [];
                if (empty($statements)) {
                    $result['warnings'][] = 'database.sql 中没有可执行的语句。';
                } else {
                    $statements = self::filterStatements($statements, $result['warnings']);
                    if (!empty($statements)) {
                        self::preflightStatements($pdo, $statements);
                        $result['snapshot'] = self::snapshotBeforeImport($pdo, $root);
                        // The pre-import export must finish before taking EX. Hold
                        // across both SQL and source restoration so another backup
                        // cannot package a restored database with the old sources.
                        $restoreLock = ArticleStorageLock::acquire($root, true);
                        self::restoreStatements($pdo, $statements, $result);
                        $didRestoreSql = true;
                        if ($hasMaskedSettings) {
                            self::restoreMaskedSettings($pdo, $preservedSettings, $result['warnings']);
                        }
                    }
                }
            }

            // ---------- 2. 文章 Markdown ----------
            if ($restoreArticles) {
                $articlesDir = self::articlesDir($root);
                if (!is_dir($articlesDir) && !@mkdir($articlesDir, 0755, true) && !is_dir($articlesDir)) {
                    $result['warnings'][] = '文章目录不存在且无法创建，已跳过文章还原：' . $articlesDir;
                } else {
                    for ($i = 0; $i < $zip->numFiles; $i++) {
                        $name = $zip->getNameIndex($i);
                        if ($name === false) {
                            continue;
                        }
                        $name = str_replace(chr(92), '/', $name);
                        if (substr($name, -1) === '/') {
                            continue; // 目录项
                        }
                        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'md') {
                            continue;
                        }
                        $safeName = basename($name); // 仅取文件名，杜绝路径穿越（zip slip）
                        if ($safeName === '' || $safeName === '.' || $safeName === '..') {
                            continue;
                        }
                        $content = $zip->getFromName($name);
                        if ($content === false) {
                            $result['warnings'][] = '读取文章失败：' . $name;
                            continue;
                        }
                        if ($result['snapshot'] === '') {
                            // Source-only imports need the same recovery point as
                            // SQL imports. Export takes SH, so finish it before EX.
                            $result['snapshot'] = self::snapshotBeforeImport($pdo, $root);
                        }
                        if ($restoreLock === null) {
                            $restoreLock = ArticleStorageLock::acquire($root, true);
                        }
                        if (@file_put_contents($articlesDir . '/' . $safeName, $content) === false) {
                            $result['warnings'][] = '写入文章失败：' . $safeName;
                            continue;
                        }
                        $result['articles']++;
                    }
                }
            }
        } finally {
            try {
                $zip->close();
            } finally {
                ArticleStorageLock::release($restoreLock);
            }
        }

        if ($didRestoreSql) {
            $schemaFile = __DIR__ . '/SchemaUpgrade.php';
            if (!is_file($schemaFile)) {
                $schemaFile = dirname(__DIR__) . '/includes/SchemaUpgrade.php';
            }
            require_once $schemaFile;
            try {
                $schemaOk = \SchemaUpgrade::apply($pdo);
            } catch (\Throwable $e) {
                error_log('Schema upgrade failed after import: ' . $e->getMessage());
                $schemaOk = false;
            }
            if (!$schemaOk) {
                $result['warnings'][] = '增量结构升级尚未完成，将在后续请求重试；请检查数据库权限与错误日志。';
            }
        }

        return $result;
    }

    /**
     * 白名单过滤：只放行本站导出的语句类型；脱敏占位交给 restoreMaskedSettings 统一替换/清理
     *
     * @param array<int,string> $statements
     * @param array<int,string> $warnings
     * @return array<int,string>
     */
    private static function filterStatements(array $statements, array &$warnings): array
    {
        $allowed = [];
        $skippedForeign = 0;
        foreach ($statements as $statement) {
            $trimmed = ltrim($statement);
            // 会话级开关统一由 restoreStatements 重设，避免中途开启外键检查
            if (preg_match('/^SET\s+(NAMES|FOREIGN_KEY_CHECKS|SQL_MODE|TIME_ZONE|CHARACTER_SET|UNIQUE_CHECKS|AUTOCOMMIT)/i', $trimmed)) {
                continue;
            }
            if (!(preg_match('/^DROP\s+TABLE\s+IF\s+EXISTS\b/i', $trimmed)
                || preg_match('/^CREATE\s+TABLE\b/i', $trimmed)
                || preg_match('/^INSERT\s+INTO\b/i', $trimmed)
                || preg_match('/^LOCK\s+TABLES\b/i', $trimmed)
                || preg_match('/^UNLOCK\s+TABLES\b/i', $trimmed))) {
                $skippedForeign++;
                continue;
            }
            $allowed[] = $trimmed;
        }
        if ($skippedForeign > 0) {
            $warnings[] = '已跳过 ' . $skippedForeign . ' 条非本站导出格式的语句。';
        }
        return $allowed;
    }

    /**
     * 还原前预检：体积超限 / 只删不建，一律在修改数据前失败
     *
     * @param array<int,string> $statements
     * @throws RuntimeException
     */
    private static function preflightStatements(PDO $pdo, array $statements): void
    {
        $maxPacket = 0;
        try {
            $row = $pdo->query("SHOW VARIABLES LIKE 'max_allowed_packet'")->fetch(PDO::FETCH_NUM);
            if (is_array($row) && isset($row[1])) {
                $maxPacket = (int)$row[1];
            }
        } catch (Throwable $ignored) {
        }

        if ($maxPacket > 0) {
            $limit = $maxPacket - 8192; // 协议包头与字符集转换余量
            foreach ($statements as $index => $statement) {
                if (strlen($statement) > $limit) {
                    throw new RuntimeException(sprintf(
                        '备份中第 %d 条语句约 %s，超过服务器 max_allowed_packet（%s）。已中止还原，未修改任何数据；请调大 max_allowed_packet 后重试。',
                        $index + 1,
                        self::formatBytes(strlen($statement)),
                        self::formatBytes($maxPacket)
                    ));
                }
            }
        }

        $drops = [];
        $creates = [];
        foreach ($statements as $statement) {
            if (preg_match('/^DROP\s+TABLE\s+IF\s+EXISTS\s+`?([^`\s;]+)`?/i', $statement, $match)) {
                $drops[] = $match[1];
            } elseif (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([^`\s(]+)`?/i', $statement, $match)) {
                $creates[] = $match[1];
            }
        }
        $missing = array_values(array_diff(array_unique($drops), array_unique($creates)));
        if (!empty($missing)) {
            throw new RuntimeException(
                '备份会删除表 ' . implode('、', $missing) . ' 却没有对应的建表语句，已中止还原（未修改任何数据）。'
            );
        }
    }

    /**
     * 执行还原语句：旧表先重命名暂存，全部成功后才删除；失败自动回滚
     *
     * @param array<int,string> $statements
     * @param array<string,mixed> $result
     */
    private static function restoreStatements(PDO $pdo, array $statements, array &$result): void
    {
        @set_time_limit(0);
        @ignore_user_abort(true);

        try {
            $pdo->exec('SET NAMES utf8mb4');
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        } catch (Throwable $ignored) {
        }

        $suffix = '__lmrestore_' . date('YmdHis') . '_' . substr(bin2hex(random_bytes(3)), 0, 6);

        $state = new stdClass();
        $state->done = false;
        $state->stashed = [];   // 原表名 => 暂存表名
        $state->created = [];   // 本次新建的表名

        // 兜底：PHP 超时 / 致命错误 / 客户端断开时，仍把旧表还原回去
        register_shutdown_function(static function () use ($state, $pdo) {
            if (!empty($state->done)) {
                return;
            }
            self::rollbackRestore($pdo, $state->stashed, $state->created);
        });

        try {
            foreach ($statements as $index => $statement) {
                $trimmed = ltrim($statement);
                $table = self::statementTable($trimmed);

                try {
                    if (preg_match('/^DROP\s+TABLE\s+IF\s+EXISTS\b/i', $trimmed)) {
                        // 不真的删：改名暂存，整包成功后再删
                        if ($table !== null && self::tableExists($pdo, $table)) {
                            $stash = substr($table, 0, 64 - strlen($suffix)) . $suffix;
                            $pdo->exec('RENAME TABLE `' . str_replace('`', '``', $table) . '` TO `' . str_replace('`', '``', $stash) . '`');
                            $state->stashed[$table] = $stash;
                        }
                        $result['statements']++;
                        continue;
                    }
                    if (preg_match('/^CREATE\s+TABLE\b/i', $trimmed)) {
                        $pdo->exec($statement);
                        if ($table !== null) {
                            $state->created[$table] = true;
                        }
                        $result['tables']++;
                        $result['statements']++;
                        continue;
                    }
                    if (preg_match('/^(LOCK|UNLOCK)\s+TABLES\b/i', $trimmed)) {
                        continue; // 单连接顺序执行，不需要表锁，跳过以免阻塞其它请求
                    }
                    $pdo->exec($statement);
                    $result['statements']++;
                } catch (Throwable $e) {
                    $failures = self::rollbackRestore($pdo, $state->stashed, $state->created);
                    $state->done = true;
                    $state->stashed = [];
                    foreach ($failures as $failure) {
                        $result['warnings'][] = $failure;
                    }
                    throw new RuntimeException(sprintf(
                        '还原在第 %d 条语句失败（表：%s），已自动回滚到还原前状态。原始错误：%s',
                        $index + 1,
                        $table ?? '未知',
                        $e->getMessage()
                    ));
                }
            }
        } finally {
            try {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            } catch (Throwable $ignored) {
            }
        }

        // 全部成功：删除暂存旧表
        $state->done = true;
        foreach ($state->stashed as $original => $stash) {
            try {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $stash) . '`');
            } catch (Throwable $e) {
                $result['warnings'][] = '旧表暂存副本 `' . $stash . '` 删除失败，请手动清理：' . $e->getMessage();
            }
        }
        $state->stashed = [];
    }

    /**
     * 回滚：删除本次新建的表，再把暂存的旧表改名回来
     *
     * @param array<string,string> $stashed 原表名 => 暂存表名
     * @param array<string,bool> $created 本次新建的表名
     * @return array<int,string> 回滚过程中的错误
     */
    private static function rollbackRestore(PDO $pdo, array $stashed, array $created): array
    {
        $errors = [];
        foreach (array_keys($created) as $table) {
            if (isset($stashed[$table])) {
                continue; // 由下面的「先删后改名回来」处理
            }
            try {
                $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
            } catch (Throwable $e) {
                $errors[] = '回滚时删除表 `' . $table . '` 失败：' . $e->getMessage();
            }
        }
        foreach ($stashed as $original => $stash) {
            try {
                if (self::tableExists($pdo, $original)) {
                    $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $original) . '`');
                }
                $pdo->exec('RENAME TABLE `' . str_replace('`', '``', $stash) . '` TO `' . str_replace('`', '``', $original) . '`');
            } catch (Throwable $e) {
                $errors[] = '回滚表 `' . $original . '` 失败（数据仍在 `' . $stash . '`，可手动改名恢复）：' . $e->getMessage();
            }
        }
        foreach ($errors as $error) {
            error_log('Backup rollback: ' . $error);
        }
        return $errors;
    }

    /**
     * 从语句中解析目标表名
     */
    private static function statementTable(string $statement): ?string
    {
        if (preg_match('/^DROP\s+TABLE\s+IF\s+EXISTS\s+`?([^`\s;]+)`?/i', $statement, $match)) {
            return $match[1];
        }
        if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([^`\s(]+)`?/i', $statement, $match)) {
            return $match[1];
        }
        if (preg_match('/^INSERT\s+INTO\s+`?([^`\s(]+)`?/i', $statement, $match)) {
            return $match[1];
        }
        return null;
    }

    /**
     * 表是否存在（精确匹配，避免 LIKE 的 `_` 通配符误判）
     */
    private static function tableExists(PDO $pdo, string $table): bool
    {
        try {
            $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            return false;
        }
        return in_array($table, $tables, true);
    }

    /**
     * 还原前强制快照：落盘到 cache/backups/（cache/ 已被 .htaccess 禁止 Web 访问）
     *
     * @throws RuntimeException 快照失败时抛出，调用方必须中止还原
     */
    public static function snapshotBeforeImport(PDO $pdo, string $root): string
    {
        $dir = rtrim($root, '/' . chr(92)) . '/cache/backups';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('无法创建还原前快照目录：' . $dir);
        }
        if (!is_file($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        if (!is_file($dir . '/index.html')) {
            @file_put_contents($dir . '/index.html', '');
        }

        $dbName = defined('DB_NAME') ? (string)DB_NAME : '';
        $tmp = self::exportZip($pdo, $root, $dbName);
        $target = $dir . '/pre-import-' . date('Ymd-His') . '.zip';
        if (!@rename($tmp, $target)) {
            if (!@copy($tmp, $target)) {
                @unlink($tmp);
                throw new RuntimeException('写入还原前快照失败，已中止还原（未修改任何数据）：' . $target);
            }
            @unlink($tmp);
        }
        self::pruneSnapshots($dir, 5);
        return $target;
    }

    /** 只保留最近 N 份还原前快照 */
    private static function pruneSnapshots(string $dir, int $keep): void
    {
        $files = glob($dir . '/pre-import-*.zip') ?: [];
        if (count($files) <= $keep) {
            return;
        }
        sort($files); // 文件名含时间戳，字典序即时间序
        foreach (array_slice($files, 0, count($files) - $keep) as $file) {
            @unlink($file);
        }
    }

    /** 人类可读体积 */
    private static function formatBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . 'MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 1) . 'KB';
        }
        return $bytes . 'B';
    }

    /** 在任何 DROP TABLE 之前读取；新安装的空库没有旧值可保留。 */
    private static function snapshotSensitiveSettings(PDO $pdo): array
    {
        try {
            $rows = $pdo->query('SELECT setting_key, setting_value FROM app_setting')->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            // 只容许表不存在；权限或连接错误时停止，防止未保留密钥就继续覆盖。
            if ($e->getCode() === '42S02') {
                return [];
            }
            throw $e;
        }
        $values = [];
        foreach ($rows as $row) {
            $key = (string)$row['setting_key'];
            if (self::isSensitiveSettingKey($key) && $row['setting_value'] !== self::MASKED_SETTING_VALUE) {
                $values[$key] = $row['setting_value'];
            }
        }
        return $values;
    }

    /** 保留原格式未脱敏值；只补回缺失/脱敏值，新安装不写入无效占位密钥。 */
    private static function restoreMaskedSettings(PDO $pdo, array $preserved, array &$warnings): void
    {
        $lookup = $pdo->prepare('SELECT setting_value FROM app_setting WHERE setting_key = ? LIMIT 1');
        $save = $pdo->prepare('INSERT INTO app_setting (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach ($preserved as $key => $value) {
            $lookup->execute([$key]);
            $restored = $lookup->fetchColumn();
            if ($restored === false || $restored === self::MASKED_SETTING_VALUE) {
                $save->execute([$key, $value]);
            }
        }
        $masked = $pdo->prepare('SELECT setting_key FROM app_setting WHERE setting_value = ?');
        $masked->execute([self::MASKED_SETTING_VALUE]);
        $missing = 0;
        $delete = $pdo->prepare('DELETE FROM app_setting WHERE setting_key = ? AND setting_value = ?');
        foreach ($masked->fetchAll(PDO::FETCH_COLUMN) as $key) {
            if (self::isSensitiveSettingKey((string)$key)) {
                $delete->execute([$key, self::MASKED_SETTING_VALUE]);
                $missing++;
            }
        }
        if ($missing > 0) {
            $warnings[] = '备份中的敏感配置已脱敏，缺少现站值的密钥需要在后台重新填写。';
        }
    }

    /**
     * 切分 SQL 文本为单条语句
     *
     * 逐字符扫描，正确处理单引号 / 双引号 / 反引号内的分号、
     * 反斜杠转义、连续的 '' / "" 转义，以及 -- 行注释、# 行注释、块注释。
     *
     * @return array<int,string>
     */
    public static function splitSql(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $len = strlen($sql);
        $i = 0;

        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;
        $inLineComment = false;
        $inBlockComment = false;

        while ($i < $len) {
            $ch = $sql[$i];
            $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

            // 行注释：吞到行尾（保留换行以便断行）
            if ($inLineComment) {
                if ($ch === "\n") {
                    $inLineComment = false;
                    $buffer .= "\n";
                }
                $i++;
                continue;
            }

            // 块注释：吞到 */
            if ($inBlockComment) {
                if ($ch === '*' && $next === '/') {
                    $inBlockComment = false;
                    $i += 2;
                    continue;
                }
                $i++;
                continue;
            }

            // 引号内部
            if ($inSingle || $inDouble || $inBacktick) {
                // 反斜杠转义仅适用于单/双引号（反引号内的标识符不使用反斜杠转义）
                if (($inSingle || $inDouble) && $ch === '\\' && $next !== '') {
                    $buffer .= $ch . $next;
                    $i += 2;
                    continue;
                }

                $quote = $inSingle ? "'" : ($inDouble ? '"' : '`');
                if ($ch === $quote) {
                    // 连续两个引号 = 转义，仍处于字符串内部
                    if ($next === $quote) {
                        $buffer .= $ch . $next;
                        $i += 2;
                        continue;
                    }
                    $buffer .= $ch;
                    $inSingle = $inDouble = $inBacktick = false;
                    $i++;
                    continue;
                }

                $buffer .= $ch;
                $i++;
                continue;
            }

            // 普通状态：识别注释与引号起始
            if ($ch === '-' && $next === '-') {
                $after = ($i + 2 < $len) ? $sql[$i + 2] : '';
                // MySQL 要求 "-- " 后跟空白才算注释
                if ($after === '' || $after === ' ' || $after === "\t" || $after === "\n" || $after === "\r") {
                    $inLineComment = true;
                    $i += 2;
                    continue;
                }
            }
            if ($ch === '#') {
                $inLineComment = true;
                $i++;
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $inBlockComment = true;
                $i += 2;
                continue;
            }
            if ($ch === "'") {
                $inSingle = true;
                $buffer .= $ch;
                $i++;
                continue;
            }
            if ($ch === '"') {
                $inDouble = true;
                $buffer .= $ch;
                $i++;
                continue;
            }
            if ($ch === '`') {
                $inBacktick = true;
                $buffer .= $ch;
                $i++;
                continue;
            }
            if ($ch === ';') {
                $statement = trim($buffer);
                if ($statement !== '') {
                    $statements[] = $statement;
                }
                $buffer = '';
                $i++;
                continue;
            }

            $buffer .= $ch;
            $i++;
        }

        $statement = trim($buffer);
        if ($statement !== '') {
            $statements[] = $statement;
        }

        return $statements;
    }
}
