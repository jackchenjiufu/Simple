<?php
/**
 * feedback_answer.php - 供 Hermes 远程调用的反馈回复接口
 * 
 * GET: 获取待处理的反馈列表
 * POST {id, reply}: 回复指定反馈
 * 
 * 认证方式：token 参数
 * 
 * 修复：回复同时写入 feedback_replies 表（App 端读取此表渲染回复气泡），
 *       并同步 feedback.reply 字段（管理后台列表展示）。
 */
$valid_token = 'hermes_doo_feedback_2026';

// Auth check
$token = $_GET['token'] ?? $_POST['token'] ?? '';
$input = json_decode(file_get_contents("php://input"), true);
$token = $token ?? ($input['token'] ?? '');

if ($token !== $valid_token) {
    http_response_code(401);
    echo json_encode(["code" => 401, "message" => "Unauthorized"]);
    exit;
}

require_once __DIR__ . '/../config/Database.php';
$database = new Database();
$db = $database->getConnection();

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    // 获取待处理反馈
    $stmt = $db->prepare("SELECT id, user_id, type, content, contact, created_at FROM feedback WHERE status = 0 ORDER BY id ASC LIMIT 10");
    $stmt->execute();
    $list = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(["code" => 200, "data" => $list], JSON_UNESCAPED_UNICODE);

} elseif ($method === 'POST') {
    $id = intval($input['id'] ?? 0);
    $reply = trim($input['reply'] ?? '');

    if (!$id || !$reply) {
        http_response_code(400);
        echo json_encode(["code" => 400, "message" => "缺少 id 或 reply"]);
        exit;
    }

    // 1. 写入 feedback_replies 表（App 端历史反馈页面渲染回复气泡）
    $stmt = $db->prepare("INSERT INTO feedback_replies (feedback_id, user_id, role, content) VALUES (:fid, 0, 'admin', :content)");
    $stmt->bindValue(':fid', $id, PDO::PARAM_INT);
    $stmt->bindValue(':content', $reply, PDO::PARAM_STR);
    $stmt->execute();

    // 2. 同步 feedback.reply 字段（管理后台列表展示）+ 状态置为已回复
    $stmt = $db->prepare("UPDATE feedback SET reply = :reply, status = 2, updated_at = NOW() WHERE id = :id");
    $stmt->bindValue(':reply', $reply, PDO::PARAM_STR);
    $stmt->bindValue(':id', $id, PDO::PARAM_INT);
    $stmt->execute();

    echo json_encode(["code" => 200, "message" => "回复成功"]);
} else {
    http_response_code(405);
    echo json_encode(["code" => 405, "message" => "Method not allowed"]);
}
