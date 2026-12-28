<?php
/**
 * Session - PHP Session 存储（Redis 优先，失败回退默认文件存储）
 *
 * 用法：把原来的
 *   session_start();
 * 换成：
 *   require_once __DIR__ . '/../config/Session.php';
 *   Session::start();
 * （v2 目录下相对路径为 __DIR__ . '/../../config/Session.php'）
 *
 * 行为：
 *   - Redis 可用（已装 phpredis、REDIS_ENABLED 与 REDIS_SESSION 未关闭、连接成功）时，
 *     注册自定义 RedisSessionHandler，session 数据存到
 *     {REDIS_PREFIX}session:{PHPSESSID}（默认 doo:session:<id>），
 *     TTL = REDIS_SESSION_TTL（<=0 时取 php.ini 的 session.gc_maxlifetime，至少 1440 秒），
 *     每次请求（内容变化或 updateTimestamp）自动续期。
 *   - Redis 未启用 / 扩展缺失 / 连接失败 / 运行异常时：不注册自定义 handler，
 *     session_start() 走 PHP 默认文件存储（与改造前完全一致）。
 *   - handler 内部所有 Redis 操作均 try/catch，Redis 中途故障只影响当次 session 读写，
 *     不会抛异常打断接口（App 主鉴权走 token，仍可正常工作）。
 */
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Cache.php';

if (!class_exists('RedisSessionHandler')) {
    class RedisSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface {
        private $redis;
        private $prefix;
        private $ttl;

        public function __construct($redis, $prefix, $ttl) {
            $this->redis = $redis;
            $this->prefix = $prefix;
            $this->ttl = (int)$ttl > 0 ? (int)$ttl : 1440;
        }

        private function key($id) {
            return $this->prefix . 'session:' . $id;
        }

        #[\ReturnTypeWillChange]
        public function open($savePath, $sessionName) {
            return true;
        }

        #[\ReturnTypeWillChange]
        public function close() {
            return true;
        }

        #[\ReturnTypeWillChange]
        public function read($id) {
            try {
                $v = $this->redis->get($this->key($id));
                return $v === false ? '' : (string)$v;
            } catch (Throwable $e) {
                return '';
            }
        }

        #[\ReturnTypeWillChange]
        public function write($id, $data) {
            try {
                return (bool)$this->redis->setex($this->key($id), $this->ttl, $data);
            } catch (Throwable $e) {
                return false;
            }
        }

        #[\ReturnTypeWillChange]
        public function destroy($id) {
            try {
                $this->redis->del($this->key($id));
            } catch (Throwable $e) {
                // 忽略
            }
            return true;
        }

        #[\ReturnTypeWillChange]
        public function gc($maxlifetime) {
            // 过期由 Redis TTL 自动清理
            return 0;
        }

        #[\ReturnTypeWillChange]
        public function validateId($id) {
            try {
                return (bool)$this->redis->exists($this->key($id));
            } catch (Throwable $e) {
                return false;
            }
        }

        #[\ReturnTypeWillChange]
        public function updateTimestamp($id, $data) {
            try {
                $this->redis->expire($this->key($id), $this->ttl);
                return true;
            } catch (Throwable $e) {
                return false;
            }
        }
    }
}

class Session {
    private static $booted = false;

    /**
     * 启动 session（Redis 可用时自动切 Redis 存储，否则回退默认文件存储）
     * 已启动时直接返回，不会重复 configure handler。
     */
    public static function start() {
        if (session_status() === PHP_SESSION_ACTIVE) return true;
        if (session_status() === PHP_SESSION_DISABLED) return false;
        self::configureHandler();
        return session_start();
    }

    private static function configureHandler() {
        if (self::$booted) return;
        self::$booted = true;
        try {
            // 单独开关：REDIS_SESSION=false 时即使 Redis 可用也走文件 session
            if (Config::get('redis.session', true) === false) return;
            // 探测 Redis 可用性（扩展缺失 / 未启用 / 连接失败 → null）
            $redis = Cache::raw();
            if ($redis === null) return;

            $ttl = (int)Config::get('redis.session_ttl', 0);
            if ($ttl <= 0) {
                $ttl = (int)ini_get('session.gc_maxlifetime');
            }
            if ($ttl <= 0) $ttl = 1440;

            $prefix = (string)Config::get('redis.prefix', 'doo:');
            session_set_save_handler(new RedisSessionHandler($redis, $prefix, $ttl), true);
        } catch (Throwable $e) {
            // Redis 异常 / 注册失败：保持默认文件 session，不影响接口
        }
    }
}
