<?php
/**
 * heartbeat.php - 在线时长心跳上报
 *
 * App 端每 5 分钟上报一次在线时长（带登录 token）
 * 服务器累加 users.online_seconds，用于等级成长值计算（每 10 分钟 = 1 成长值）
 *
 * POST 参数：
 *   seconds 本次在线秒数（1-900，客户端传 300；防刷上限 900）
 *
 * 鉴权：Authorization: Bearer <token> 或 Session
 */

require_once __DIR__ . '/cors_headers.php';
require_once __DIR__ . '/../config/Database.php';

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// 复用 comments.php 的鉴权逻辑（独立实现，避免循环依赖）
function heartbeatAuth($db) {
    $headers = function_exists('getallheaders') ? getallheaders() : array();
    $auth = isset($headers['Authorization']) ? $headers['Authorization'] : '';
    if (preg_match('/Bearer\s+(\S+)/i', $auth, $m)) {
        $stmt = $db->prepare("SELECT id FROM users WHERE auth_token = ? UNION ALL SELECT user_id AS id FROM user_tokens WHERE token = ? LIMIT 1");
        $stmt->execute(array($m[1], $m[1]));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            try { $db->prepare("UPDATE user_tokens SET last_seen_at = NOW() WHERE token = ?")->execute(array($m[1])); } catch (Exception $e) {}
            return (int)$row['id'];
        }
    }
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (!empty($_SESSION['user_id'])) {
        return (int)$_SESSION['user_id'];
    }
    return 0;
}

$database = new Database();
$db = $database->getConnection();

$userId = heartbeatAuth($db);
if ($userId <= 0) {
    http_response_code(401);
    echo json_encode(array("message" => "请先登录", "code" => 401), JSON_UNESCAPED_UNICODE);
    exit;
}

$input = json_decode(file_get_contents("php://input"), true);
if (!is_array($input)) {
    $input = $_POST;
}

$seconds = isset($input['seconds']) ? (int)$input['seconds'] : 300;
// 防刷：单次最多计 15 分钟（900 秒）
$seconds = max(1, min(900, $seconds));

try {
    $stmt = $db->prepare("UPDATE users SET online_seconds = online_seconds + ? WHERE id = ?");
    $stmt->execute(array($seconds, $userId));

    $getStmt = $db->prepare("SELECT online_seconds FROM users WHERE id = ?");
    $getStmt->execute(array($userId));
    $total = (int)$getStmt->fetchColumn();

    echo json_encode(array(
        "message" => "心跳成功",
        "code" => 200,
        "data" => array(
            "added" => $seconds,
            "online_seconds" => $total,
            "growth_from_online" => (int)floor($total / 600)
        )
    ), JSON_UNESCAPED_UNICODE);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(array("message" => "服务器错误", "code" => 500), JSON_UNESCAPED_UNICODE);
}
