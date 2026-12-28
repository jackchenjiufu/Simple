<?php
/**
 * reports.php - 内容举报（v1 新接口）
 *
 * POST { target_type: content|comment|user, target_id, reason, detail? }
 * 依据：OpenAPI 定稿 v1.0.0 / PRD v1.0 §5.3、§6.3
 *
 * - 需登录（Authorization: Bearer，其次 Session）；不认 body 里的 reporter_id
 * - reason 枚举：spam/porn/abuse/infringement/other
 * - 同一 reporter + target_type + target_id 24 小时内重复提交 → 400「已收到，请勿重复举报」
 * - 被举报对象不存在 → 404
 * - 旧 report.php 保留兼容老客户端，不动
 */

require_once __DIR__ . '/cors_headers.php';
require_once __DIR__ . '/../config/Database.php';

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit();
}

/** 解析当前登录用户（Bearer 优先，其次 Session） */
function reportsAuthUser($db) {
    $auth = '';
    if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $auth = $_SERVER['HTTP_AUTHORIZATION'];
    } elseif (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (isset($headers['Authorization'])) $auth = $headers['Authorization'];
    }
    if (preg_match('/Bearer\s+(\S+)/i', (string)$auth, $m)) {
        $stmt = $db->prepare("SELECT id FROM users WHERE auth_token = ? UNION ALL SELECT user_id AS id FROM user_tokens WHERE token = ? LIMIT 1");
        $stmt->execute(array($m[1], $m[1]));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) return (int)$row['id'];
    }
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
        @session_start();
    }
    return !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
}

function reportsRespond($code, $message, $data = null) {
    http_response_code($code);
    echo json_encode(array('code' => $code, 'message' => $message, 'data' => $data), JSON_UNESCAPED_UNICODE);
    exit();
}

// 允许的举报原因（与 PRD v1.0 §6.3 对应）
$REASON_ENUM = array(
    'spam'         => '垃圾广告',
    'porn'         => '色情低俗',
    'abuse'        => '人身攻击',
    'infringement' => '侵权',
    'other'        => '其他',
);
$TARGET_TYPES = array('content', 'comment', 'user');

try {
    $db = (new Database())->getConnection();
} catch (Exception $e) {
    reportsRespond(500, "服务器繁忙，请稍后再试");
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    reportsRespond(405, "方法不允许");
}

$uid = reportsAuthUser($db);
if ($uid <= 0) {
    reportsRespond(401, "未登录");
}

$input = json_decode(file_get_contents("php://input"), true);
if (!is_array($input)) $input = array();

$targetType = isset($input['target_type']) ? trim((string)$input['target_type']) : '';
$targetId = isset($input['target_id']) ? (int)$input['target_id'] : 0;
$reason = isset($input['reason']) ? trim((string)$input['reason']) : '';
$detail = isset($input['detail']) ? trim((string)$input['detail']) : '';

if (!in_array($targetType, $TARGET_TYPES, true) || $targetId <= 0) {
    reportsRespond(400, "参数不合法");
}
if ($reason === '') {
    reportsRespond(400, "请选择举报原因");
}
if (!isset($REASON_ENUM[$reason])) {
    reportsRespond(400, "举报原因无效");
}
if ($detail !== '' && mb_strlen($detail, 'UTF-8') > 200) {
    reportsRespond(400, "补充说明最多 200 字");
}

// 被举报对象必须存在
$exists = false;
if ($targetType === 'content') {
    $stmt = $db->prepare("SELECT id FROM content WHERE id = ? AND status = 'published' LIMIT 1");
    $stmt->execute(array($targetId));
    $exists = (bool)$stmt->fetchColumn();
} elseif ($targetType === 'comment') {
    $stmt = $db->prepare("SELECT id FROM comments WHERE id = ? AND status = 0 LIMIT 1");
    $stmt->execute(array($targetId));
    $exists = (bool)$stmt->fetchColumn();
} else { // user
    $stmt = $db->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
    $stmt->execute(array($targetId));
    $exists = (bool)$stmt->fetchColumn();
}
if (!$exists) {
    reportsRespond(404, "被举报对象不存在");
}

// 24 小时内同一举报人对同一对象只允许一条
$stmt = $db->prepare("SELECT id FROM reports WHERE reporter_id = ? AND target_type = ? AND target_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 24 HOUR) LIMIT 1");
$stmt->execute(array($uid, $targetType, $targetId));
if ($stmt->fetchColumn()) {
    reportsRespond(400, "已收到，请勿重复举报");
}

$stmt = $db->prepare("INSERT INTO reports (reporter_id, target_type, target_id, reason, detail, status, created_at) VALUES (?, ?, ?, ?, ?, 0, NOW())");
$stmt->execute(array($uid, $targetType, $targetId, $reason, $detail));
$newId = (int)$db->lastInsertId();

reportsRespond(201, "举报已提交", array('id' => $newId));
