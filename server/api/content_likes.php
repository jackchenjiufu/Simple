<?php
/**
 * content_likes.php — 内容点赞 toggle（OpenAPI v1.0.0）
 *
 * POST {content_id} → data {liked, likes}
 * 需登录（Bearer / Session）；未赞 → 插入并 content.likes+1；已赞 → 删除并 -1（下限 0）。
 * 点赞成功给内容作者写通知（自己赞自己不通知；未读去重）；取消赞不新增通知。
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
$contentId = isset($input['content_id']) ? (int)$input['content_id'] : 0;
if ($contentId <= 0) {
    http_response_code(400);
    echo json_encode(array("message" => "缺少 content_id", "code" => 400), JSON_UNESCAPED_UNICODE);
    exit;
}

$st = $db->prepare("SELECT id, user_id, likes FROM content WHERE id = ? AND status = 'published' LIMIT 1");
$st->execute(array($contentId));
$content = $st->fetch(PDO::FETCH_ASSOC);
if (!$content) {
    http_response_code(404);
    echo json_encode(array("message" => "内容不存在或未发布", "code" => 404), JSON_UNESCAPED_UNICODE);
    exit;
}

$existsSt = $db->prepare("SELECT id FROM content_likes WHERE user_id = ? AND content_id = ? LIMIT 1");
$existsSt->execute(array($uid, $contentId));
$likeId = $existsSt->fetchColumn();

try {
    $db->beginTransaction();
    if ($likeId) {
        $db->prepare("DELETE FROM content_likes WHERE id = ?")->execute(array((int)$likeId));
        $db->prepare("UPDATE content SET likes = GREATEST(likes - 1, 0) WHERE id = ?")->execute(array($contentId));
        $liked = false;
        $msg = '已取消点赞';
    } else {
        $ins = $db->prepare("INSERT IGNORE INTO content_likes (user_id, content_id) VALUES (?, ?)");
        $ins->execute(array($uid, $contentId));
        if ($ins->rowCount() > 0) {
            $db->prepare("UPDATE content SET likes = likes + 1 WHERE id = ?")->execute(array($contentId));
            createNotification($db, (int)$content['user_id'], 'like', $uid, $contentId, null);
        }
        $liked = true;
        $msg = '已点赞';
    }
    $db->commit();
} catch (Exception $e) {
    if ($db->inTransaction()) $db->rollBack();
    http_response_code(500);
    echo json_encode(array("message" => "服务器内部错误", "code" => 500), JSON_UNESCAPED_UNICODE);
    exit;
}

$st = $db->prepare("SELECT likes FROM content WHERE id = ? LIMIT 1");
$st->execute(array($contentId));
$likes = (int)$st->fetchColumn();

echo json_encode(array(
    "message" => $msg,
    "code" => 200,
    "data" => array('liked' => $liked, 'likes' => $likes)
), JSON_UNESCAPED_UNICODE);
