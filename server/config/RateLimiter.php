<?php
/**
 * RateLimiter - 请求频率限制
 *
 * 优先使用 Redis（Cache::incr 原子计数 + TTL 窗口）：
 *   - key: rate:{action}:{ip}（Cache 自动追加配置前缀，如 doo:rate:login:1.2.3.4）
 *   - 首次 INCR 时设置 EXPIRE = 窗口秒数，窗口到期 key 自动失效、计数归零
 * Redis 未启用或不可用时回退到 MySQL rate_limits 表（保留原逻辑做降级）。
 */
require_once __DIR__ . '/../api/log_helper.php';
require_once __DIR__ . '/Cache.php';

class RateLimiter {
    private $db;
    private $maxAttempts;
    private $windowSeconds;

    /**
     * @param PDO   $db             数据库连接
     * @param int   $maxAttempts    窗口内最大尝试次数
     * @param int   $windowMinutes  窗口时间（分钟）
     */
    public function __construct($db, $maxAttempts = 5, $windowMinutes = 5) {
        $this->db = $db;
        $this->maxAttempts = $maxAttempts;
        $this->windowSeconds = $windowMinutes * 60;
        // 降级路径需要 rate_limits 表，保持原有建表逻辑
        $this->ensureTable();
    }

    /**
     * Redis 限流 key（Cache 会自动加前缀）
     */
    private function redisKey($action) {
        return 'rate:' . $action . ':' . getClientIp();
    }

    /**
     * 读取 Redis 当前窗口计数；返回 null 表示 Redis 不可用（调用方需降级 MySQL）
     */
    private function redisCount($action) {
        try {
            if (!Cache::isAvailable()) return null;
            // Cache::incr 写入的是纯数字字符串，json_decode 后即为整数
            $v = Cache::get($this->redisKey($action));
            return $v === null ? 0 : (int)$v;
        } catch (Exception $e) {
            return null;
        }
    }

    /**
     * 确保 rate_limits 表存在（MySQL 降级路径）
     */
    private function ensureTable() {
        $sql = "CREATE TABLE IF NOT EXISTS `rate_limits` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `ip` VARCHAR(50) NOT NULL,
            `action` VARCHAR(50) NOT NULL,
            `attempts` INT DEFAULT 1,
            `window_start` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `unique_ip_action_window` (`ip`, `action`, `window_start`),
            KEY `idx_ip_action` (`ip`, `action`),
            KEY `idx_window` (`window_start`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        try { $this->db->exec($sql); } catch (Exception $e) { /* 表已存在 */ }
    }

    /**
     * 检查当前请求是否被限流
     */
    public function isRateLimited($action) {
        $count = $this->redisCount($action);
        if ($count !== null) {
            return $count >= $this->maxAttempts;
        }
        return $this->isRateLimitedDb($action);
    }

    /**
     * 记录一次请求尝试
     */
    public function recordAttempt($action) {
        try {
            if (Cache::isAvailable()) {
                $n = Cache::incr($this->redisKey($action), $this->windowSeconds);
                if ($n !== false) return;
            }
        } catch (Exception $e) {
            // Redis 异常 → 降级走 MySQL
        }
        $this->recordAttemptDb($action);
    }

    /**
     * 获取剩余可用尝试次数
     */
    public function getRemainingAttempts($action) {
        $count = $this->redisCount($action);
        if ($count !== null) {
            return max(0, $this->maxAttempts - $count);
        }
        return $this->getRemainingAttemptsDb($action);
    }

    /**
     * 检查当前请求是否被限流（MySQL 降级实现）
     */
    private function isRateLimitedDb($action) {
        $ip = getClientIp();
        $windowStart = date('Y-m-d H:i:s', time() - $this->windowSeconds);

        // 清理过期记录
        $cleanup = "DELETE FROM rate_limits WHERE window_start < :ws";
        $s = $this->db->prepare($cleanup);
        $s->execute([':ws' => $windowStart]);

        // 查询当前窗口内累计请求数
        $query = "SELECT COALESCE(SUM(attempts), 0) as total FROM rate_limits
                  WHERE ip = :ip AND action = :action AND window_start >= :ws";
        $s = $this->db->prepare($query);
        $s->execute([':ip' => $ip, ':action' => $action, ':ws' => $windowStart]);
        $row = $s->fetch(PDO::FETCH_ASSOC);

        return (int)$row['total'] >= $this->maxAttempts;
    }

    /**
     * 记录一次请求尝试（MySQL 降级实现）
     *
     * 使用 INSERT ... ON DUPLICATE KEY UPDATE 原子化：
     * 同一秒内并发到达的请求（window_start 同为当前秒，命中唯一键 ip+action+window_start）
     * 会走 UPDATE 分支累加计数，不再出现“先 UPDATE 0 行再 INSERT”的竞态导致唯一键冲突 500。
     */
    private function recordAttemptDb($action) {
        $ip = getClientIp();

        $sql = "INSERT INTO rate_limits (ip, action, attempts, window_start)
                VALUES (:ip, :action, 1, CURRENT_TIMESTAMP)
                ON DUPLICATE KEY UPDATE attempts = attempts + 1";
        $s = $this->db->prepare($sql);
        $s->execute([':ip' => $ip, ':action' => $action]);
    }

    /**
     * 获取剩余可用尝试次数（MySQL 降级实现）
     */
    private function getRemainingAttemptsDb($action) {
        $ip = getClientIp();
        $windowStart = date('Y-m-d H:i:s', time() - $this->windowSeconds);

        $query = "SELECT COALESCE(SUM(attempts), 0) as total FROM rate_limits
                  WHERE ip = :ip AND action = :action AND window_start >= :ws";
        $s = $this->db->prepare($query);
        $s->execute([':ip' => $ip, ':action' => $action, ':ws' => $windowStart]);
        $row = $s->fetch(PDO::FETCH_ASSOC);

        return max(0, $this->maxAttempts - (int)$row['total']);
    }
}
