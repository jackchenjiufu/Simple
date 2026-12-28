<?php
// 设置CORS头，允许跨域请求
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../config/Session.php';
Session::start();
require_once __DIR__ . '/admin_auth.php';
checkAdminAuth();

include_once __DIR__ . '/../config/Database.php';

try {
    $database = new Database();
    $db = $database->getConnection();

    $input = file_get_contents('php://input');
    $data = json_decode($input, true);

    if (!isset($data['id'])) {
        http_response_code(400);
        echo json_encode(array(
            "message" => "缺少版本ID",
            "code" => 400
        ), JSON_UNESCAPED_UNICODE);
        exit;
    }

    $id = (int)$data['id'];
    $fields = [];
    $params = [];

    if (isset($data['description'])) {
        $fields[] = "description = ?";
        $params[] = $data['description'];
    }
    if (isset($data['update_type'])) {
        $fields[] = "update_type = ?";
        $params[] = $data['update_type'];
    }
    if (isset($data['force_update'])) {
        $fields[] = "force_update = ?";
        $params[] = (int)$data['force_update'];
    }

    if (empty($fields)) {
        http_response_code(400);
        echo json_encode(array(
            "message" => "没有需要更新的字段",
            "code" => 400
        ), JSON_UNESCAPED_UNICODE);
        exit;
    }

    $params[] = $id;
    $query = "UPDATE app_versions SET " . implode(', ', $fields) . " WHERE id = ?";
    $stmt = $db->prepare($query);
    $stmt->execute($params);

    if ($stmt->rowCount() > 0) {
        echo json_encode(array(
            "message" => "更新成功",
            "code" => 200
        ), JSON_UNESCAPED_UNICODE);
    } else {
        http_response_code(404);
        echo json_encode(array(
            "message" => "版本不存在或无需更新",
            "code" => 404
        ), JSON_UNESCAPED_UNICODE);
    }

} catch (Exception $e) {
    error_log("[update_version] " . $e->getMessage());
    http_response_code(500);
    echo json_encode(array(
        "message" => "更新失败",
        "code" => 500
    ), JSON_UNESCAPED_UNICODE);
}
?>
