<?php
// 退出登录：只删当前这台设备的 token（多设备登录下其它设备不受影响）
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config/Database.php';

$token = '';
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (preg_match('/Bearer\s+(\S+)/i', $auth, $m)) {
    $token = trim($m[1]);
}
if ($token === '') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (is_array($input) && !empty($input['token'])) {
        $token = trim((string)$input['token']);
    }
}

if ($token !== '') {
    try {
        $db = (new Database())->getConnection();
        $uidStmt = $db->prepare("SELECT id FROM users WHERE auth_token = ? UNION ALL SELECT user_id AS id FROM user_tokens WHERE token = ? LIMIT 1");
        $uidStmt->execute([$token, $token]);
        $uid = (int)$uidStmt->fetchColumn();
        $db->prepare("DELETE FROM user_tokens WHERE token = ?")->execute([$token]);
        if ($uid > 0) {
            $cur = $db->prepare("SELECT auth_token FROM users WHERE id = ? LIMIT 1");
            $cur->execute([$uid]);
            if ((string)$cur->fetchColumn() === $token) {
                $nx = $db->prepare("SELECT token FROM user_tokens WHERE user_id = ? ORDER BY id DESC LIMIT 1");
                $nx->execute([$uid]);
                $next = $nx->fetchColumn();
                $db->prepare("UPDATE users SET auth_token = ? WHERE id = ?")->execute([$next ?: '', $uid]);
            }
        }
    } catch (Exception $e) {
        // 容错：退出接口永远返回成功
    }
}

echo json_encode(array('code' => 200, 'message' => '已退出登录'), JSON_UNESCAPED_UNICODE);
