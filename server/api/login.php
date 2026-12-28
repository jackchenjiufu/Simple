<?php
// 启动session，用于用户认证
require_once __DIR__ . '/cors_headers.php';
if (session_status() === PHP_SESSION_NONE) session_start();
// 设置CORS头，允许跨域请求
// 设置响应内容类型为JSON
header("Content-Type: application/json; charset=UTF-8");
// 允许的HTTP方法
header("Access-Control-Allow-Methods: POST");
// 预检请求缓存时间（秒）
header("Access-Control-Max-Age: 3600");
// 允许的请求头
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

// 引入数据库连接类
include_once __DIR__ . '/../config/Database.php';
// 引入日志辅助函数
include_once __DIR__ . '/log_helper.php';
// 引入速率限制
require_once __DIR__ . '/../config/RateLimiter.php';

// 创建数据库实例
$database = new Database();
// 获取数据库连接
$db = $database->getConnection();

// 速率限制：登录
$rateLimiter = new RateLimiter($db, 5, 5); // 5分钟5次
if ($rateLimiter->isRateLimited('login')) {
    http_response_code(429);
    echo json_encode(array("message" => "登录尝试过于频繁，请5分钟后再试", "code" => 429), JSON_UNESCAPED_UNICODE);
    exit;
}

// 获取请求的原始数据
$rawData = file_get_contents("php://input");
// 解析JSON数据
$data = json_decode($rawData);

// 验证用户名和密码是否为空
if (
    !empty($data->username) &&
    !empty($data->password)
) {
    // 准备SQL查询语句，根据用户名查询用户信息
    $query = "SELECT id, username, password, nickname, avatar, background_image, email, role, status, ban_expire, mute_expire, delete_requested_at, created_at, level, birthday FROM users WHERE username = :username LIMIT 0,1";
    // 预处理SQL语句，防止SQL注入
    $stmt = $db->prepare($query);
    // 绑定参数
    $stmt->bindParam(":username", $data->username);
    // 执行查询
    $stmt->execute();
    // 获取查询结果
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    // 验证密码是否正确
    if ($row && password_verify($data->password, $row['password'])) {
        // 检查账号状态：1=封禁，禁止登录
        if ((int)$row['status'] === 1) {
            // 检查封禁是否过期（ban_expire 非空且已过 → 自动解除）
            if (!empty($row['ban_expire']) && strtotime($row['ban_expire']) < time()) {
                $unbanStmt = $db->prepare("UPDATE users SET status = 0, ban_expire = NULL WHERE id = ?");
                $unbanStmt->execute([$row['id']]);
                $row['status'] = 0;
            } else {
                $msg = "账号已被封禁";
                if (!empty($row['ban_expire'])) {
                    $msg .= "，解封时间：" . date('Y-m-d H:i', strtotime($row['ban_expire']));
                } else {
                    $msg .= "，请联系管理员";
                }
                http_response_code(403);
                echo json_encode(array("message" => $msg, "code" => 403), JSON_UNESCAPED_UNICODE);
                exit;
            }
        }
        // 检查禁言是否过期（mute_expire 非空且已过 → 自动解除）
        if ((int)$row['status'] === 2) {
            if (!empty($row['mute_expire']) && strtotime($row['mute_expire']) < time()) {
                $unmuteStmt = $db->prepare("UPDATE users SET status = 0, mute_expire = NULL WHERE id = ?");
                $unmuteStmt->execute([$row['id']]);
                $row['status'] = 0;
            }
        }
        // === 注销冷静期处理：冷静期内登录=自动取消；已超3天=真正删除并拒绝登录 ===
        $deleteNotice = null;
        if (!empty($row['delete_requested_at'])) {
            $reqTs = strtotime($row['delete_requested_at']);
            if ($reqTs !== false && (time() - $reqTs) >= 3 * 86400) {
                // 冷静期已过 → 真正注销（清除该用户全部数据）
                require_once __DIR__ . '/user_delete_helper.php';
                purgeUserData($db, (int)$row['id']);
                http_response_code(403);
                echo json_encode(array("message" => "账号已注销", "code" => 403), JSON_UNESCAPED_UNICODE);
                exit;
            }
            // 冷静期内登录 → 自动取消注销
            $db->prepare("UPDATE users SET delete_requested_at = NULL WHERE id = ?")->execute([$row['id']]);
            $deleteNotice = "已取消注销申请，账号已恢复";
        }
        // 设置session数据
        $_SESSION['user_id'] = $row['id'];
        $_SESSION['username'] = $row['username'];
        $_SESSION['nickname'] = $row['nickname'];
        
        // 获取客户端IP地址
        $ip_address = getClientIp();
        // 记录登录成功日志
        logAction($db, $row['id'], 'login', '登录成功', "用户 {$row['username']} 登录成功", $ip_address);
        
        // 移除密码字段，不返回给前端
        unset($row['password']);
        
        // 生成安全的token（使用更安全的方法）
        $token = bin2hex(random_bytes(32));
        
        // 将token存储到session中
        $_SESSION['token'] = $token;
        
        // === 多设备登录（最多 3 台）：user_tokens 每个登录会话一行；同一台设备重登只替换自己的旧会话 ===
        $deviceId = isset($data->device_id) ? trim((string)$data->device_id) : '';
        $deviceName = isset($data->device_name) ? trim((string)$data->device_name) : '';
        if (strlen($deviceId) > 64) $deviceId = substr($deviceId, 0, 64);
        if (strlen($deviceName) > 64) $deviceName = substr($deviceName, 0, 64);
        try {
            $db->exec("CREATE TABLE IF NOT EXISTS user_tokens (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                token VARCHAR(64) NOT NULL,
                device_id VARCHAR(64) NOT NULL DEFAULT '',
                device_name VARCHAR(64) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL,
                last_seen_at DATETIME NULL,
                UNIQUE KEY uk_token (token),
                KEY idx_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            if ($deviceId !== '') {
                // 同一台设备重新登录：删掉它自己的旧会话，不占新名额
                $delOld = $db->prepare("DELETE FROM user_tokens WHERE user_id = ? AND device_id = ?");
                $delOld->execute([$row['id'], $deviceId]);
            }
            $cntTok = $db->prepare("SELECT COUNT(*) FROM user_tokens WHERE user_id = ?");
            $cntTok->execute([$row['id']]);
            if ((int)$cntTok->fetchColumn() >= 3) {
                // 拒绝时撤销上面已写入的 session 登录态，避免用 session 绕过设备上限
                unset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['nickname'], $_SESSION['token']);
                http_response_code(403);
                echo json_encode(array("message" => "该账号最多同时登录 3 台设备，请先在其它设备退出登录", "code" => 403), JSON_UNESCAPED_UNICODE);
                exit;
            }
            $insTok = $db->prepare("INSERT INTO user_tokens (user_id, token, device_id, device_name, created_at, last_seen_at) VALUES (?, ?, ?, ?, NOW(), NOW())");
            $insTok->execute([$row['id'], $token, $deviceId, $deviceName]);
        } catch (Exception $e) {
            // 多设备表异常不阻塞登录（退回旧的单 token 逻辑）
        }

        // 将token持久化到数据库，用于App原生环境跨请求认证
        $tokenStmt = $db->prepare("UPDATE users SET auth_token = ? WHERE id = ?");
        $tokenStmt->execute([$token, $row['id']]);
        
        // 确保created_at字段存在
        if (!isset($row['created_at'])) {
            $row['created_at'] = date('Y-m-d H:i:s');
        }
        
        // 构建返回数据
        $responseData = array(
            'user' => $row,
            'token' => $token
        );
        // 冷静期取消注销提示
        if ($deleteNotice) {
            $responseData['notice'] = $deleteNotice;
        }

        // 管理员额外返回后台管理 Token（App 端免二次登录进入后台）
        // 注意：editor 不发放全局 token——其 App 请求使用自身 auth_token，后端可识别身份并严格按 RBAC 校验
        if (isset($row['role']) && ($row['role'] === 'admin' || $row['role'] === 'super_admin')) {
            $responseData['admin_token'] = getenv('ADMIN_TOKEN') ?: '';
        }
        
        // 返回成功响应
        http_response_code(200);
        echo json_encode(array("message" => "登录成功", "code" => 200, "data" => $responseData), JSON_UNESCAPED_UNICODE);
    } else {
        // 获取客户端IP地址
        // 记录登录失败日志
        $ip_address = getClientIp();
        $username = $data->username ?? '未知用户';
        logAction($db, 0, 'login', '登录失败', "用户 {$username} 登录失败，用户名或密码错误", $ip_address);
        $rateLimiter->recordAttempt('login');
        
        // 密码错误，返回401状态码
        http_response_code(401);
        echo json_encode(array("message" => "用户名或密码错误", "code" => 401), JSON_UNESCAPED_UNICODE);
    }
} else {
    // 获取客户端IP地址
    $ip_address = getClientIp();
    // 记录登录失败日志
    logAction($db, 0, 'login', '登录失败', "登录失败，用户名或密码为空", $ip_address);
    $rateLimiter->recordAttempt('login');
    
    // 用户名或密码为空，返回400状态码
    http_response_code(400);
    echo json_encode(array("message" => "用户名和密码不能为空", "code" => 400), JSON_UNESCAPED_UNICODE);
}
?>