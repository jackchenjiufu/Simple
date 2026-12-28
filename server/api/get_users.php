<?php
require_once __DIR__ . '/../config/Session.php';
Session::start();
if (!isset($_SESSION["user_id"])) {
    http_response_code(401);
    echo json_encode(["code" => 401, "message" => "请先登录"]);
    exit;
}
// 设置CORS头，允许跨域请求
// 设置响应内容类型为JSON
header("Content-Type: application/json; charset=UTF-8");

// 引入数据库连接类
include_once __DIR__ . '/../config/Database.php';

try {
    // 创建数据库实例
    $database = new Database();
    // 获取数据库连接
    $db = $database->getConnection();

    // 越权防护：用户列表仅供 super_admin/admin 使用，普通登录用户无权枚举全站账号
    $roleStmt = $db->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
    $roleStmt->execute([(int)$_SESSION['user_id']]);
    $role = $roleStmt->fetchColumn();
    if (!in_array($role, ['super_admin', 'admin'], true)) {
        http_response_code(403);
        echo json_encode(["code" => 403, "message" => "无权限查看用户列表"]);
        exit;
    }

    // 准备SQL查询语句，查询所有用户信息，按ID降序排列
    $query = "SELECT id, username, nickname, avatar, background_image,  created_at FROM users ORDER BY id DESC";
    // 预处理SQL语句
    $stmt = $db->prepare($query);
    // 执行查询
    $stmt->execute();
    // 获取所有结果
    $result = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 返回200成功状态码
    http_response_code(200);
    // 返回JSON响应
    echo json_encode(array("message" => "获取成功", "code" => 200, "data" => $result), JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    // 捕获异常
    // 返回500错误状态码
    http_response_code(500);
    // 返回错误信息（脱敏：细节写入 error_log，不回显给客户端）
    error_log("[get_users] " . $e->getMessage());
    echo json_encode(array("message" => "获取失败", "code" => 500), JSON_UNESCAPED_UNICODE);
}
?>