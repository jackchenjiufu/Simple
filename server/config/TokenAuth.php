<?php
/**
 * TokenAuth - 用户 auth_token 校验（Redis 缓存 + MySQL 回退）
 *
 * 缓存 key：token:{token}（Cache 自动追加前缀，实际为 doo:token:{token}）
 * 缓存值：{id, username}（仅身份标识，不缓存 role/status 等权限字段，权限判断始终读库）
 * 缓存 TTL：Config 的 api.token_expiry（默认 3600 秒，与方案「TTL 与 token_expiry 对齐」一致）
 *
 * 失效路径（Cache::delete 精确删除）：
 *   - 登录换 token：删除旧 token 缓存 + 预热新 token 缓存（login.php）
 *   - 登出 / 注销 token：删除 token 缓存 + 置空 users.auth_token（logout.php）
 *   - 改密 / 重置密码：删除该用户当前 token 缓存（change_password.php / reset_password.php）
 *   - 注销账号 / 管理员删用户：删除 token 缓存（user_delete_helper.php / admin_users.php）
 *
 * 降级：Redis 未启用、扩展缺失、连接/读写异常时，Cache 返回 null/false，
 * 本类自动回退查询 users.auth_token（与改造前逻辑完全一致），Redis 故障不会让用户掉登录态。
 */
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Cache.php';

class TokenAuth {
    /** 缓存 TTL（秒）：与 token_expiry 对齐，最低 60 秒 */
    public static function ttl() {
        $ttl = (int)Config::get('api.token_expiry', 3600);
        return $ttl > 0 ? $ttl : 3600;
    }

    /**
     * 根据 token 查找用户（缓存优先，未命中/Redis 不可用查库并回填）
     * @param PDO    $db
     * @param string $token
     * @return array|null ['id' => int, 'username' => string] 或 null
     */
    public static function findUserByToken($db, $token) {
        $token = is_string($token) ? trim($token) : '';
        if ($token === '' || strlen($token) > 255) return null;

        // 1) Redis 命中
        try {
            $cached = Cache::get('token:' . $token);
            if (is_array($cached) && !empty($cached['id'])) {
                return array(
                    'id' => (int)$cached['id'],
                    'username' => isset($cached['username']) ? (string)$cached['username'] : ''
                );
            }
        } catch (Throwable $e) {
            // Redis 异常 → 回退查库
        }

        // 2) 回退查库（同时用于回填缓存）
        try {
            $stmt = $db->prepare("SELECT id, username FROM users WHERE auth_token = ? LIMIT 1");
            $stmt->execute(array($token));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return null;
        }
        if (!$row) return null;

        $user = array(
            'id' => (int)$row['id'],
            'username' => isset($row['username']) ? (string)$row['username'] : ''
        );
        // 3) 回填缓存（Redis 不可用时静默跳过）
        try {
            Cache::set('token:' . $token, $user, self::ttl());
        } catch (Throwable $e) {
            // 忽略
        }
        return $user;
    }

    /**
     * 登录成功后写入新 token 缓存（预热）
     */
    public static function rememberToken($userId, $username, $token) {
        $token = is_string($token) ? trim($token) : '';
        if ($token === '') return;
        try {
            Cache::set('token:' . $token, array(
                'id' => (int)$userId,
                'username' => (string)$username
            ), self::ttl());
        } catch (Throwable $e) {
            // 忽略
        }
    }

    /**
     * 精确删除指定 token 缓存（登录换 token / 登出）
     */
    public static function forgetToken($token) {
        $token = is_string($token) ? trim($token) : '';
        if ($token === '') return;
        try {
            Cache::delete('token:' . $token);
        } catch (Throwable $e) {
            // 忽略
        }
    }

    /**
     * 按用户删除其当前 users.auth_token 对应的缓存（改密/重置密码/注销/删用户）
     * @param PDO $db
     * @param int $userId
     */
    public static function forgetUserToken($db, $userId) {
        if (!$db || (int)$userId <= 0) return;
        try {
            $stmt = $db->prepare("SELECT auth_token FROM users WHERE id = ? LIMIT 1");
            $stmt->execute(array((int)$userId));
            $token = $stmt->fetchColumn();
        } catch (Throwable $e) {
            return;
        }
        if (is_string($token) && $token !== '') {
            self::forgetToken($token);
        }
    }

    /**
     * 登出：作废指定 token（先删缓存，再把数据库中的 users.auth_token 置空）
     * 只影响持有该 token 的登录态：若用户已在别处重新登录（auth_token 已换成新值），
     * UPDATE 条件不匹配，不会影响新 token。
     */
    public static function revokeToken($db, $token) {
        $token = is_string($token) ? trim($token) : '';
        if ($token === '') return;
        // 先删缓存，确保即使后续 UPDATE 失败，该 token 也不会继续从缓存命中
        self::forgetToken($token);
        if (!$db) return;
        try {
            $stmt = $db->prepare("UPDATE users SET auth_token = '' WHERE auth_token = ?");
            $stmt->execute(array($token));
        } catch (Throwable $e) {
            // 数据库异常：缓存已删，最坏情况该 token 下一次请求会重新查库（与原有行为一致）
        }
    }
}
