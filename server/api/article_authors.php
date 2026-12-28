<?php
/**
 * article_authors.php - 文章作者候选列表
 * 供发布文章时下拉选择作者（editor 也可用：manage_articles 权限）
 */

require_once __DIR__ . '/../config/Session.php';
Session::start();
require_once __DIR__ . "/cors_headers.php";
require_once __DIR__ . '/admin_auth.php';

checkAdminAuth("manage_articles");

$db = (new Database())->getConnection();

try {
    // search 参数：按用户名/昵称模糊搜索（默认返回前 200）
    $search = isset($_GET['search']) ? trim($_GET['search']) : '';
    if ($search !== '') {
        $stmt = $db->prepare(
            "SELECT id, username, nickname FROM users
             WHERE status != 1 AND (username LIKE :kw1 OR nickname LIKE :kw2)
             ORDER BY username LIMIT 50"
        );
        $kw = '%' . $search . '%';
        $stmt->bindParam(':kw1', $kw);
        $stmt->bindParam(':kw2', $kw);
        $stmt->execute();
    } else {
        $stmt = $db->query("SELECT id, username, nickname FROM users WHERE status != 1 ORDER BY username LIMIT 200");
    }
    $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $result = array();
}

http_response_code(200);
echo json_encode(array("message" => "获取成功", "code" => 200, "data" => $result), JSON_UNESCAPED_UNICODE);
