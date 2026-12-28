<?php
/**
 * user_behavior.php - 用户行为上报（OpenAPI v1.0.1 / PRD §9 五个埋点事件）
 *
 * POST { type, content_id?, position?, sort_rule?, from_page?, is_reply?, image_count?, target_user_id?, action?, duration? }
 * - type: feed_view_item | content_click | comment_submit | post_publish | follow_toggle | page_view | page_stay | rec_view
 * - feed_view_item / content_click / comment_submit / post_publish 必填 content_id
 * - follow_toggle 必填 target_user_id + action(follow|unfollow)
 * - sort_rule 只认 simple；position 复用已有列
 * - 记录到 user_behaviors 表（user_id 来自 Session 或 Token）；未登录静默跳过（200 recorded=false）
 */
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/../config/Database.php';

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) $input = array();
$type = isset($input['type']) ? trim($input['type']) : '';
$contentId = isset($input['content_id']) ? (int)$input['content_id'] : 0;
$duration = isset($input['duration']) ? (int)$input['duration'] : 0;
$position = (isset($input['position']) && $input['position'] !== '') ? (int)$input['position'] : null;
$sortRule = (isset($input['sort_rule']) && is_string($input['sort_rule']) && trim($input['sort_rule']) !== '') ? trim($input['sort_rule']) : null;
$fromPage = (isset($input['from_page']) && is_string($input['from_page']) && trim($input['from_page']) !== '') ? mb_substr(trim($input['from_page']), 0, 32, 'UTF-8') : null;
$isReply = (isset($input['is_reply']) && $input['is_reply'] !== '' && $input['is_reply'] !== null) ? ((int)$input['is_reply'] ? 1 : 0) : null;
$imageCount = (isset($input['image_count']) && $input['image_count'] !== '' && $input['image_count'] !== null) ? (int)$input['image_count'] : null;
$targetUserId = (isset($input['target_user_id']) && $input['target_user_id'] !== '') ? (int)$input['target_user_id'] : null;
$action = (isset($input['action']) && is_string($input['action']) && trim($input['action']) !== '') ? trim($input['action']) : null;

$allowedTypes = array('feed_view_item', 'content_click', 'comment_submit', 'post_publish', 'follow_toggle', 'page_view', 'page_stay', 'rec_view');
if (!in_array($type, $allowedTypes, true)) {
    http_response_code(400);
    echo json_encode(array('code' => 400, 'message' => 'type 无效'), JSON_UNESCAPED_UNICODE);
    exit;
}

// 各事件必填字段校验
$needContent = array('feed_view_item', 'content_click', 'comment_submit', 'post_publish');
if (in_array($type, $needContent, true) && $contentId <= 0) {
    http_response_code(400);
    echo json_encode(array('code' => 400, 'message' => '缺少 content_id'), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($type === 'follow_toggle') {
    if ($targetUserId === null || $targetUserId <= 0) {
        http_response_code(400);
        echo json_encode(array('code' => 400, 'message' => '缺少 target_user_id'), JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!in_array($action, array('follow', 'unfollow'), true)) {
        http_response_code(400);
        echo json_encode(array('code' => 400, 'message' => 'action 无效'), JSON_UNESCAPED_UNICODE);
        exit;
    }
} else {
    $action = null;
    $targetUserId = null;
}
if ($sortRule !== null && !in_array($sortRule, array('simple'), true)) {
    http_response_code(400);
    echo json_encode(array('code' => 400, 'message' => 'sort_rule 无效'), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($position !== null && $position < 1) $position = null;
if ($imageCount !== null) $imageCount = max(0, min(9, $imageCount));
if ($type !== 'post_publish') $imageCount = null;
if ($type !== 'comment_submit') $isReply = null;
if ($type !== 'content_click') $fromPage = null;
if (!in_array($type, array('feed_view_item', 'content_click'), true)) $sortRule = null;

// 用户识别：Session / 用户级 token（登录用户才有推荐价值，未登录不上报）
$userId = 0;
if (session_status() === PHP_SESSION_NONE) session_start();
$userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
if (!$userId && isset($_GET['token']) && strlen($_GET['token']) === 64 && ctype_xdigit($_GET['token'])) {
    try {
        $db = (new Database())->getConnection();
        $st = $db->prepare("SELECT id FROM users WHERE auth_token = ? UNION ALL SELECT user_id AS id FROM user_tokens WHERE token = ? LIMIT 1");
        $st->execute(array($_GET['token'], $_GET['token']));
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) $userId = (int)$row['id'];
    } catch (Exception $e) { /* 忽略 */ }
}
if ($userId <= 0) {
    echo json_encode(array('code' => 200, 'message' => '未登录，跳过上报', 'data' => array('recorded' => false)), JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $db = (new Database())->getConnection();
    // timestamp 列为 BIGINT 毫秒，显式写入毫秒时间戳
    $st = $db->prepare("INSERT INTO user_behaviors
        (user_id, type, content_id, duration, position, sort_rule, from_page, is_reply, image_count, target_user_id, action, timestamp)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $st->execute(array($userId, $type, $contentId, $duration, $position, $sortRule, $fromPage, $isReply, $imageCount, $targetUserId, $action, time() * 1000));
    echo json_encode(array('code' => 200, 'message' => '已记录', 'data' => array('recorded' => true)), JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    echo json_encode(array('code' => 200, 'message' => '记录失败（静默）', 'data' => array('recorded' => false)), JSON_UNESCAPED_UNICODE);
}
