<?php
/**
 * Cache - Redis 缓存封装
 *
 * 基于 phpredis 扩展；扩展缺失或连接失败时自动降级（静默跳过缓存，业务无感）。
 * 所有 key 自动附加配置前缀（默认 doo:），调用方传 key 时无需带前缀。
 *
 * 用法：
 *   $data = Cache::remember('carousels:list', 600, function () use ($db) { ... });
 *   Cache::forget('carousels:*');   // 按前缀批量失效
 */
require_once __DIR__ . '/Config.php';

class Cache {
    private static $redis  = null;
    private static $ok     = null;   // null=未探测 / true=可用 / false=不可用（本请求不再重试）
    private static $prefix = null;

    private static function prefix() {
        if (self::$prefix === null) {
            self::$prefix = (string)Config::get('redis.prefix', 'doo:');
        }
        return self::$prefix;
    }

    /** 整体开关：Config 中 redis.enabled=false 时完全禁用 */
    private static function enabled() {
        return Config::get('redis.enabled', true) !== false;
    }

    /** 获取连接；任何异常 → 标记不可用并返回 null（静默降级走 DB） */
    private static function conn() {
        if (!self::enabled()) { self::$ok = false; return null; }
        if (self::$ok === false) return null;
        if (self::$redis !== null) return self::$redis;
        if (!class_exists('Redis')) { self::$ok = false; return null; }
        try {
            $r = new Redis();
            $r->connect(
                (string)Config::get('redis.host', '127.0.0.1'),
                (int)Config::get('redis.port', 6379),
                0.5                                // 0.5s 快速失败，不拖慢接口
            );
            $pass = (string)Config::get('redis.password', '');
            if ($pass !== '') $r->auth($pass);
            $db = (int)Config::get('redis.db', 0);
            if ($db > 0) $r->select($db);
            self::$redis = $r;
            self::$ok = true;
        } catch (Exception $e) {
            self::$ok = false;
        }
        return self::$redis;
    }

    /** 读缓存；null 表示未命中或不可用（Redis 运行中异常同样降级为未命中） */
    public static function get($key) {
        $r = self::conn();
        if ($r === null) return null;
        try {
            $v = $r->get(self::prefix() . $key);
        } catch (Throwable $e) {
            self::$ok = false;
            return null;
        }
        return $v === false ? null : json_decode($v, true);
    }

    /** 写缓存（自动 JSON 序列化） */
    public static function set($key, $value, $ttl = 300) {
        $r = self::conn();
        if ($r === null) return false;
        try {
            return $r->setex(self::prefix() . $key, (int)$ttl, json_encode($value, JSON_UNESCAPED_UNICODE));
        } catch (Throwable $e) {
            self::$ok = false;
            return false;
        }
    }

    /** 删除单个 key（精确失效，如 token 缓存；与按前缀批量失效的 forget 区分） */
    public static function delete($key) {
        $r = self::conn();
        if ($r === null) return false;
        try {
            return $r->del(self::prefix() . $key) > 0;
        } catch (Throwable $e) {
            self::$ok = false;
            return false;
        }
    }

    /**
     * 登录态 key（token/session）保护：
     * - 不出现在缓存列表/统计中（避免泄露 token key 原文）
     * - 不被 forget/flushAll 批量删除（避免后台「清空缓存」把全员踢下线）
     */
    private static function isAuthKey($fullKey) {
        $prefix = self::prefix();
        return strpos($fullKey, $prefix . 'token:') === 0
            || strpos($fullKey, $prefix . 'session:') === 0;
    }

    /** 过滤掉受保护的登录态 key */
    private static function filterAuthKeys($keys) {
        $out = array();
        foreach ($keys as $k) {
            if (!self::isAuthKey($k)) $out[] = $k;
        }
        return $out;
    }

    /** 缓存回调：未命中时执行 $callback 并回填（回调返回 null 时不缓存） */
    public static function remember($key, $ttl, $callback) {
        $v = self::get($key);
        if ($v !== null) return $v;
        $v = call_user_func($callback);
        if ($v !== null) self::set($key, $v, $ttl);
        return $v;
    }

    /** 按前缀批量失效（SCAN 而非 KEYS，避免阻塞）；pattern 如 'carousels:*'；不会删 token/session key */
    public static function forget($pattern) {
        $r = self::conn();
        if ($r === null) return;
        $full = self::prefix() . $pattern;
        $keys = [];
        $it = null;
        try {
            do {
                $batch = $r->scan($it, $full, 100);
                if ($batch === false) break;
                $keys = array_merge($keys, self::filterAuthKeys($batch));
            } while ($it > 0);
            if (!empty($keys)) $r->del($keys);
        } catch (Throwable $e) {
            self::$ok = false;
        }
    }

    /** 原子自增（限流用）：返回窗口内计数，配合 EXPIRE */
    public static function incr($key, $ttl = 300) {
        $r = self::conn();
        if ($r === null) return false;
        $full = self::prefix() . $key;
        try {
            $n = $r->incr($full);
            if ($n === 1) $r->expire($full, (int)$ttl);
            return $n;
        } catch (Throwable $e) {
            self::$ok = false;
            return false;
        }
    }

    /** 缓存概况：key 列表（SCAN 前缀）+ 计数 + 总大小；Redis 不可用时返回 null */
    public static function stats() {
        $r = self::conn();
        if ($r === null) return null;
        $prefix = self::prefix();
        $keys = [];
        $it = null;
        try {
            do {
                $batch = $r->scan($it, $prefix . '*', 200);
                if ($batch === false) break;
                foreach ($batch as $k) {
                    // 登录态 key（token/session）不在缓存列表展示
                    if (self::isAuthKey($k)) continue;
                    $ttl = $r->ttl($k);
                    $len = 0;
                    $v = $r->get($k);
                    if ($v !== false) $len = strlen($v);
                    // phpredis type() 返回整数：1=string 2=set 3=list 4=zset 5=hash
                    $t = $r->type($k);
                    $typeMap = array(1 => 'string', 2 => 'set', 3 => 'list', 4 => 'zset', 5 => 'hash');
                    $keys[] = array(
                        'key'  => $k,
                        'ttl'  => ($ttl === false ? -1 : $ttl),
                        'size' => $len,
                        'type' => isset($typeMap[$t]) ? $typeMap[$t] : 'other'
                    );
                }
            } while ($it > 0);
        } catch (Throwable $e) {
            self::$ok = false;
            return null;
        }
        return array(
            'keys'       => $keys,
            'count'      => count($keys),
            'total_size' => array_sum(array_map(function ($x) { return $x['size']; }, $keys))
        );
    }

    /** 清空全部前缀缓存，返回删除的 key 数量（token/session 等登录态 key 受保护不删） */
    public static function flushAll() {
        $r = self::conn();
        if ($r === null) return 0;
        $prefix = self::prefix();
        $keys = [];
        $it = null;
        try {
            do {
                $batch = $r->scan($it, $prefix . '*', 200);
                if ($batch === false) break;
                $keys = array_merge($keys, self::filterAuthKeys($batch));
            } while ($it > 0);
            if (!empty($keys)) return $r->del($keys);
        } catch (Throwable $e) {
            self::$ok = false;
        }
        return 0;
    }

    /** 缓存是否可用（调试用） */
    public static function isAvailable() {
        return self::conn() !== null;
    }

    /** 返回底层 Redis 连接（仅供信息读取/调试）；不可用时返回 null */
    public static function raw() {
        return self::conn();
    }
}
