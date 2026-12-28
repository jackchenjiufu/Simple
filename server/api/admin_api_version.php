<?php
/**
 * admin_api_version.php - API 版本切换管理（管理员）
 *
 * GET                 → 当前版本 + 可切换版本列表
 * POST action=switch  → 切换版本（version: v1 | v2），全局生效（App 端启动时自动跟随）
 */
if (session_status() === PHP_SESSION_NONE) session_start();
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");
header("Access-Control-Allow-Origin: *");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/admin_auth.php';
checkAdminAuth();

require_once __DIR__ . '/../config/Database.php';

$method = $_SERVER['REQUEST_METHOD'];
$input = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
$action = isset($_GET['action']) ? trim($_GET['action']) : (isset($input['action']) ? trim($input['action']) : 'status');

try {
    $db = (new Database())->getConnection();
    $db->exec("CREATE TABLE IF NOT EXISTS api_settings (skey VARCHAR(50) PRIMARY KEY, svalue VARCHAR(255)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    if ($method === 'POST' && $action === 'switch') {
        $version = trim($input['version'] ?? '');
        if (!in_array($version, array('v1', 'v2', 'v3', 'v4'), true)) {
            http_response_code(400);
            echo json_encode(array('code' => 400, 'message' => 'version 仅支持 v1、v2、v3 或 v4'), JSON_UNESCAPED_UNICODE);
            exit;
        }
        $st = $db->prepare("INSERT INTO api_settings (skey, svalue) VALUES ('api_version', ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)");
        $st->execute(array($version));
        echo json_encode(array('code' => 200, 'message' => '已切换到 ' . $version . '（App 端下次启动自动跟随）', 'data' => array('version' => $version)), JSON_UNESCAPED_UNICODE);
    } else {
        $st = $db->prepare("SELECT svalue FROM api_settings WHERE skey = 'api_version'");
        $st->execute();
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $current = ($row && $row['svalue']) ? $row['svalue'] : 'v1';
        echo json_encode(array(
            'code' => 200,
            'message' => '成功',
            'data' => array('version' => $current, 'supported' => array('v1', 'v2', 'v3', 'v4'))
        ), JSON_UNESCAPED_UNICODE);
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(array('code' => 500, 'message' => '操作失败: ' . $e->getMessage()), JSON_UNESCAPED_UNICODE);
}
