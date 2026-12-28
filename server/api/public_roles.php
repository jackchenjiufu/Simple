<?php
/**
 * public_roles.php - 公开角色列表（用户端徽章动态显示用）
 * 返回除普通用户外的所有角色及徽章颜色（空颜色由前端按名称自动生成）
 */

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");

require_once __DIR__ . '/../config/Database.php';

$db = (new Database())->getConnection();

try {
    $stmt = $db->query("SELECT id, name, display_name, badge_color FROM roles WHERE name != 'user' ORDER BY id ASC");
    $roles = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $roles = array();
}

http_response_code(200);
echo json_encode(array("message" => "获取成功", "code" => 200, "data" => $roles), JSON_UNESCAPED_UNICODE);
