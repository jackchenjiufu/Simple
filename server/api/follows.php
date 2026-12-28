<?php
/**
 * follows.php — 关注 toggle（OpenAPI v1.0.0）
 *
 * POST {following_id} → data {following, followers}
 * 需登录；不能关注自己（400）；目标不存在 404。
 * 未关注 → 插入 follows，users.followers(被关注者)+1、users.following(自己)+1，并给被关注者写通知（未读去重）；
 * 已关注 → 删除并 -1（下限 0），取关不新增通知。
 */

require_once __DIR__ . '/cors_headers.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/notification_helper.php';

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(200); exit; }

$db = (new Database())->getConnection();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'POST') {
    http_response_code(405);
    echo json_encode(array("message" => "不支持的请求方法", "code" => 405), JSON_UNESCAPED_UNICODE);
    exit;
}

$uid = apiAuthUser($db);
if ($uid <= 0) {
    http_response_code(401);
    echo json_encode(array("message" => "请先登录", "code" => 401), JSON_UNESCAPED_UNICODE);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) $input = array();
$targetId = isset($input['following_id']) ? (int)$input['following_id'] : 0;
if ($targetId <= 0) {
    http_response_code(400);
    echo json_encode(array("message" => "缺少 following_id", "code" => 400), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($targetId === $uid) {
    http_response_code(400);
    echo json_encode(array("message" => "不能关注自己", "code" => 400), JSON_UNESCAPED_UNICODE);
    exit;
}

$st = $db->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
$st->execute(array($targetId));
if (!$st->fetchColumn()) {
    http_response_code(404);
    echo json_encode(array("message" => "用户不存在", "code" => 404), JSON_UNESCAPED_UNICODE);
    exit;
}

$existsSt = $db->prepare("SELECT id FROM follows WHERE follower_id = ? AND following_id = ? LIMIT 1");
$existsSt->execute(array($uid, $targetId));
$followId = $existsSt->fetchColumn();

try {
    $db->beginTransaction();
    if ($followId) {
        $db->prepare("DELETE FROM follows WHERE id = ?")->execute(array((int)$followId));
        $db->prepare("UPDATE users SET followers = GREATEST(followers - 1, 0) WHERE id = ?")->execute(array($targetId));
        $db->prepare("UPDATE users SET following = GREATEST(following - 1, 0) WHERE id = ?")->execute(array($uid));
        $following = false;
        $msg = '已取消关注';
    } else {
        $ins = $db->prepare("INSERT IGNORE INTO follows (follower_id, following_id) VALUES (?, ?)");
        $ins->execute(array($uid, $targetId));
        if ($ins->rowCount() > 0) {
            $db->prepare("UPDATE users SET followers = followers + 1 WHERE id = ?")->execute(array($targetId));
            $db->prepare("UPDATE users SET following = following + 1 WHERE id = ?")->execute(array($uid));
            createNotification($db, $targetId, 'follow', $uid, null, null);
        }
        $following = true;
        $msg = '已关注';
    }
    $db->commit();
} catch (Exception $e) {
    if ($db->inTransaction()) $db->rollBack();
    http_response_code(500);
    echo json_encode(array("message" => "服务器内部错误", "code" => 500), JSON_UNESCAPED_UNICODE);
    exit;
}

$st = $db->prepare("SELECT followers FROM users WHERE id = ? LIMIT 1");
$st->execute(array($targetId));
$followers = (int)$st->fetchColumn();

echo json_encode(array(
    "message" => $msg,
    "code" => 200,
    "data" => array('following' => $following, 'followers' => $followers)
), JSON_UNESCAPED_UNICODE);
