<?php
/**
 * report.php - 用户提交举报
 * POST: { reporter_id, target_type, target_id, reason, detail }
 */

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config/Database.php';

$db = (new Database())->getConnection();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(array("message" => "方法不允许", "code" => 405));
    exit;
}

$input = json_decode(file_get_contents("php://input"), true);

$reporterId = isset($input['reporter_id']) ? (int)$input['reporter_id'] : 0;
$targetType = isset($input['target_type']) ? trim($input['target_type']) : '';
$targetId = isset($input['target_id']) ? (int)$input['target_id'] : 0;
$reason = isset($input['reason']) ? trim($input['reason']) : '';
$detail = isset($input['detail']) ? trim($input['detail']) : '';

$allowedTypes = array('user', 'message', 'article', 'comment');
if ($reporterId <= 0 || !in_array($targetType, $allowedTypes, true) || $targetId <= 0) {
    http_response_code(400);
    echo json_encode(array("message" => "参数不完整", "code" => 400));
    exit;
}
if ($reason === '' && $detail === '') {
    http_response_code(400);
    echo json_encode(array("message" => "请填写举报原因", "code" => 400));
    exit;
}

// 同一用户对同一对象 24 小时内只记一条（防刷）
$check = $db->prepare("SELECT id FROM reports WHERE reporter_id = ? AND target_type = ? AND target_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 24 HOUR) LIMIT 1");
$check->execute(array($reporterId, $targetType, $targetId));
if ($check->fetch()) {
    http_response_code(400);
    echo json_encode(array("message" => "您已举报过该内容，请勿重复举报", "code" => 400));
    exit;
}

$stmt = $db->prepare("INSERT INTO reports (reporter_id, target_type, target_id, reason, detail, status, created_at) VALUES (?, ?, ?, ?, ?, 0, NOW())");
$stmt->execute(array($reporterId, $targetType, $targetId, $reason, $detail));

http_response_code(200);
echo json_encode(array("message" => "举报已提交，我们会尽快处理", "code" => 200), JSON_UNESCAPED_UNICODE);
