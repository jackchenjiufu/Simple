<?php
/**
 * 注销账号API
 * 处理用户账号注销，删除用户相关的所有数据
 * 必须登录后才能操作
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (session_status() === PHP_SESSION_NONE) session_start();

require_once __DIR__ . '/../config/Database.php';

$database = new Database();
$pdo = $database->getConnection();

// 解析当前登录用户：优先 Bearer token（App 端），其次 PHP session（Web 端）
$userId = 0;
$headers = function_exists('getallheaders') ? getallheaders() : array();
$auth = isset($headers['Authorization']) ? $headers['Authorization'] : '';
if (preg_match('/Bearer\s+(\S+)/i', $auth, $m)) {
    $stmt = $pdo->prepare("SELECT id FROM users WHERE auth_token = ? UNION ALL SELECT user_id AS id FROM user_tokens WHERE token = ? LIMIT 1");
    $stmt->execute([$m[1], $m[1]]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) $userId = (int)$row['id'];
}
if (!$userId && !empty($_SESSION['user_id'])) {
    $userId = (int)$_SESSION['user_id'];
}

if (empty($userId)) {
    echo json_encode([
        'code' => 401,
        'message' => '请先登录'
    ]);
    exit;
}

// 读取请求参数（支持 JSON body 或 POST）
$raw = file_get_contents("php://input");
$input = json_decode($raw, true);
if (!is_array($input)) { $input = $_POST; }
$action = isset($input['action']) ? $input['action'] : 'request';

// 冷静期：3 天
$COOL_DOWN = 3 * 86400;

try {
    if ($action === 'cancel') {
        // 取消注销：清空申请记录，账号恢复
        $stmt = $pdo->prepare("UPDATE users SET delete_requested_at = NULL WHERE id = ?");
        $stmt->execute([$userId]);
        echo json_encode([
            'code' => 200,
            'message' => '已取消注销申请，账号已恢复'
        ]);
        exit;
    }

    // 申请注销：记录申请时间，进入 3 天冷静期（不立即删除）
    // 冷静期内用户登录 → 自动取消（login.php 处理）；超期 → 登录时真正清除数据
    $stmt = $pdo->prepare("UPDATE users SET delete_requested_at = NOW() WHERE id = ?");
    $stmt->execute([$userId]);

    echo json_encode([
        'code' => 200,
        'message' => '已申请注销，' . ($COOL_DOWN / 86400) . '天冷静期内登录即可取消'
    ]);
} catch (PDOException $e) {
    echo json_encode([
        'code' => 500,
        'message' => '注销申请失败，请稍后重试'
    ]);
}
