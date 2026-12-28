<?php
/**
 * 记录系统日志的辅助函数
 * 
 * @param PDO $db 数据库连接对象
 * @param int $user_id 用户ID
 * @param string $type 日志类型
 * @param string $action 操作
 * @param string $message 日志消息
 * @param string $ip_address IP地址
 * @return bool 是否记录成功
 */
function logAction($db, $user_id, $type, $action, $message, $ip_address) {
    try {
        // 准备SQL语句
        $query = "INSERT INTO logs (user_id, type, action, message, ip_address) 
                  VALUES (:user_id, :type, :action, :message, :ip_address)";
        
        // 预处理SQL语句
        $stmt = $db->prepare($query);
        
        // 绑定参数
        $stmt->bindParam(':user_id', $user_id);
        $stmt->bindParam(':type', $type);
        $stmt->bindParam(':action', $action);
        $stmt->bindParam(':message', $message);
        $stmt->bindParam(':ip_address', $ip_address);
        
        // 执行SQL语句
        $stmt->execute();
        
        return true;
    } catch (PDOException $e) {
        // 日志记录失败，不影响主流程
        return false;
    }
}

/**
 * 获取客户端IP地址
 *
 * 安全策略：
 *  - 默认只信任 REMOTE_ADDR（TCP 连接真实对端），忽略 X-Forwarded-For / Client-IP，
 *    防止攻击者伪造转发头绕过频率限制或污染日志。
 *  - 仅当部署在反向代理之后，且在 .env 中显式配置 TRUSTED_PROXIES（IP 白名单，逗号分隔）
 *    时，才信任来自白名单代理的 X-Forwarded-For（取第一个值）。
 *
 * @return string 客户端IP地址
 */
function getClientIp() {
    // 读取可信代理配置（Config 已加载时优先，否则读进程环境变量）
    $trusted = [];
    if (class_exists('Config')) {
        $trusted = (array)Config::get('security.trusted_proxies', []);
    }
    if (empty($trusted)) {
        $raw = (string)getenv('TRUSTED_PROXIES');
        if ($raw !== '') {
            $trusted = array_map('trim', explode(',', $raw));
        }
    }
    $trusted = array_values(array_filter($trusted, function ($ip) {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }));

    $remote = isset($_SERVER['REMOTE_ADDR']) ? trim((string)$_SERVER['REMOTE_ADDR']) : '';
    if ($remote !== '' && filter_var($remote, FILTER_VALIDATE_IP) !== false) {
        // 直连（无可信代理）：直接返回真实对端
        if (empty($trusted) || !in_array($remote, $trusted, true)) {
            return $remote;
        }
        // 反向代理：仅信任第一个 X-Forwarded-For
        $xff = isset($_SERVER['HTTP_X_FORWARDED_FOR']) ? trim((string)$_SERVER['HTTP_X_FORWARDED_FOR']) : '';
        if ($xff !== '') {
            $first = trim(explode(',', $xff)[0]);
            if ($first !== '' && filter_var($first, FILTER_VALIDATE_IP) !== false) {
                return $first;
            }
        }
        return $remote; // 代理未携带 XFF 时退回到代理自身地址
    }

    return '127.0.0.1';
}
?>