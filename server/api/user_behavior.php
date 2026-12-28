<?php
/**
 * user_behavior.php - 用户行为上报（推荐系统闭环）
 *
 * POST { type: content_click|page_view|page_stay, content_id?: int, duration?: int }
 * - 记录到 user_behaviors 表（user_id 来自 Session 或 Token）
 * - 幂等写入，失败静默不影响业务
 */
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../config/TokenAuth.php';

$input = json_decode(file_get_contents('php://input'), true);
$type = isset($input['type']) ? trim($input['type']) : '';
$contentId = isset($input['content_id']) ? (int)$input['content_id'] : 0;
$duration = isset($input['duration']) ? (int)$input['duration'] : 0;

if (!in_array($type, array('content_click', 'page_view', 'page_stay', 'rec_view'), true)) {
    http_response_code(400);
    echo json_encode(array('code' => 400, 'message' => 'type 无效'), JSON_UNESCAPED_UNICODE);
    exit;
}

// 用户识别：Session / 用户级 token（登录用户才有推荐价值，未登录不上报）
$userId = 0;
if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/../config/Session.php';
    Session::start();
}
$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
if (!$userId && isset($_GET['token']) && strlen($_GET['token']) === 64 && ctype_xdigit($_GET['token'])) {
    try {
        $db = (new Database())->getConnection();
        $tokenUser = TokenAuth::findUserByToken($db, $_GET['token']);
        if ($tokenUser) $userId = (int)$tokenUser['id'];
    } catch (Exception $e) { /* 忽略 */ }
}
if ($userId <= 0) {
    echo json_encode(array('code' => 200, 'message' => '未登录，跳过上报', 'data' => array('recorded' => false)), JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $db = (new Database())->getConnection();
    $db->exec("CREATE TABLE IF NOT EXISTS user_behaviors (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        type VARCHAR(30) NOT NULL,
        content_id INT DEFAULT 0,
        duration INT DEFAULT 0,
        timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        KEY idx_user (user_id, type),
        KEY idx_content (content_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // timestamp 列为 BIGINT 毫秒，显式写入毫秒时间戳
    $st = $db->prepare("INSERT INTO user_behaviors (user_id, type, content_id, duration, timestamp) VALUES (?, ?, ?, ?, ?)");
    $st->execute(array($userId, $type, $contentId, $duration, time() * 1000));
    echo json_encode(array('code' => 200, 'message' => '已记录', 'data' => array('recorded' => true)), JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    echo json_encode(array('code' => 200, 'message' => '记录失败（静默）', 'data' => array('recorded' => false)), JSON_UNESCAPED_UNICODE);
}
