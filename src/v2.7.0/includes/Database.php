<?php
/**
 * 数据库操作类
 * 使用PDO预处理语句防止SQL注入
 */

class Database {
    private static $instance = null;
    /** 请求内记住首次连接失败，避免降级函数反复连接同一个不可用的数据库。 */
    private static $connectionFailure = null;
    private $pdo;
    private $lastQuery = '';
    private $queryCount = 0;
    
    private function __construct() {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false, // 禁用模拟预处理，使用真实预处理语句
                PDO::ATTR_TIMEOUT => 5, // 限制建立连接的等待时间，避免占满 PHP-FPM worker
                // 统一会话时区与字符集：避免 MySQL 按默认时区(常为 UTC)写入
                // CURRENT_TIMESTAMP / NOW()，导致前台 timeAgo() 显示偏移(如“8 小时前”)。
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES " . DB_CHARSET . " COLLATE utf8mb4_unicode_ci, time_zone = '+08:00'"
            ];
            
            $this->pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
            $schemaUpgrade = __DIR__ . '/SchemaUpgrade.php';
            if (!is_file($schemaUpgrade)) {
                // 测试夹具通过 eval 载入本文件时 __DIR__ 指向用例目录。
                $schemaUpgrade = dirname(__DIR__) . '/includes/SchemaUpgrade.php';
            }
            require_once $schemaUpgrade;
            try {
                \SchemaUpgrade::apply($this->pdo);
            } catch (\Throwable $e) {
                error_log('Schema upgrade skipped: ' . $e->getMessage());
            }
        } catch (PDOException $e) {
            error_log("Database connection failed: " . $e->getMessage());
            // 原始异常可能含数据库主机/账号，只写服务端日志，不交给输出层。
            throw new RuntimeException('数据库暂时不可用，请稍后重试');
        }
    }
    
    public static function getInstance() {
        if (self::$connectionFailure !== null) {
            throw self::$connectionFailure;
        }
        if (self::$instance === null) {
            try {
                self::$instance = new self();
            } catch (RuntimeException $e) {
                self::$connectionFailure = $e;
                throw $e;
            }
        }
        return self::$instance;
    }
    
    /**
     * 获取PDO实例
     * 注意：仅供历史代码（DDL/建表等）使用，新业务代码请走 query/fetchOne/fetchAll/update/delete，
     * 禁止拼接 SQL，$where 仅允许 `?` 占位符。
     */
    public function getPdo() {
        return $this->pdo;
    }
    
    /**
     * 执行预处理查询
     */
    public function query($sql, $params = []) {
        $this->lastQuery = $sql;
        $this->queryCount++;
        
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt;
        } catch (PDOException $e) {
            // 请求级降级标记：查询失败（不仅是连接失败）时，业务层通常 catch 后
            // 返回空数组继续渲染；PageCache / RSS / Sitemap 看到该标记就不得落盘，
            // 否则一次临时死锁或权限错误会被缓存成“没有文章/没有分类”的错误页面。
            $GLOBALS['app_data_degraded'] = true;
            // 不记录params防密钥泄露
            error_log("Query failed: " . $sql . " Error: " . $e->getMessage());
            throw $e;
        }
    }
    
    /**
     * 获取单行
     */
    public function fetchOne($sql, $params = []) {
        $stmt = $this->query($sql, $params);
        return $stmt->fetch();
    }
    
    /**
     * 获取多行
     */
    public function fetchAll($sql, $params = []) {
        $stmt = $this->query($sql, $params);
        return $stmt->fetchAll();
    }
    
    /**
     * 获取单个值
     */
    public function fetchColumn($sql, $params = [], $column = 0) {
        $stmt = $this->query($sql, $params);
        return $stmt->fetchColumn($column);
    }
    
    /**
     * 插入数据
     */
    public function insert($table, $data) {
        $this->assertIdentifier($table);
        $columns = array_keys($data);
        foreach ($columns as $column) {
            $this->assertIdentifier($column);
        }
        $values = array_values($data);
        $placeholders = array_fill(0, count($columns), '?');
        
        $sql = "INSERT INTO `{$table}` (`" . implode('`, `', $columns) . "`) VALUES (" . implode(', ', $placeholders) . ")";
        
        $this->query($sql, $values);
        return $this->pdo->lastInsertId();
    }
    
    /**
     * 更新数据
     * 注意：$where 仅允许 `?` 占位符 + $whereParams 传值，禁止字符串拼接变量防注入。
     */
    public function update($table, $data, $where, $whereParams = []) {
        $this->assertIdentifier($table);
        $sets = [];
        $values = [];
        
        foreach ($data as $column => $value) {
            $this->assertIdentifier($column);
            $sets[] = "`{$column}` = ?";
            $values[] = $value;
        }
        
        $sql = "UPDATE `{$table}` SET " . implode(', ', $sets) . " WHERE " . $where;
        $values = array_merge($values, $whereParams);
        
        $stmt = $this->query($sql, $values);
        return $stmt->rowCount();
    }
    
    /**
     * 删除数据
     * 注意：$where 仅允许 `?` 占位符 + $params 传值，禁止字符串拼接变量防注入。
     */
    public function delete($table, $where, $params = []) {
        $this->assertIdentifier($table);
        $sql = "DELETE FROM `{$table}` WHERE " . $where;
        $stmt = $this->query($sql, $params);
        return $stmt->rowCount();
    }
    
    /**
     * 开始事务
     */
    public function beginTransaction() {
        return $this->pdo->beginTransaction();
    }
    
    /**
     * 提交事务
     */
    public function commit() {
        return $this->pdo->commit();
    }
    
    /**
     * 回滚事务
     */
    public function rollback() {
        return $this->pdo->rollBack();
    }
    
    /**
     * 获取最后插入ID
     */
    public function lastInsertId() {
        return $this->pdo->lastInsertId();
    }
    
    /**
     * 获取查询次数
     */
    public function getQueryCount() {
        return $this->queryCount;
    }
    
    /**
     * 获取最后执行的SQL
     */
    public function getLastQuery() {
        return $this->lastQuery;
    }
    
    /**
     * 检查表是否存在
     */
    private function assertIdentifier($identifier) {
        if (!is_string($identifier) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier)) {
            throw new InvalidArgumentException('非法数据库标识符');
        }
    }

    public function tableExists($table) {
        $this->assertIdentifier($table);
        $sql = "SHOW TABLES LIKE ?";
        $result = $this->fetchColumn($sql, [$table]);
        return !empty($result);
    }
}
