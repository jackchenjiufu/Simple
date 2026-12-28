<?php
/**
 * api_version.php - 获取当前 API 版本（公开，App 端启动时调用）
 * 版本由后台 admin_api_version.php 切换，存储在 api_settings 表
 */
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/../config/Database.php';

try {
    $db = (new Database())->getConnection();
    $db->exec("CREATE TABLE IF NOT EXISTS api_settings (skey VARCHAR(50) PRIMARY KEY, svalue VARCHAR(255)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $st = $db->prepare("SELECT svalue FROM api_settings WHERE skey = 'api_version'");
    $st->execute();
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $version = ($row && $row['svalue']) ? $row['svalue'] : 'v1';
    echo json_encode(array('code' => 200, 'message' => '成功', 'data' => array('version' => $version)), JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    // 数据库异常时降级返回 v1（App 端仍可用）
    echo json_encode(array('code' => 200, 'message' => '成功', 'data' => array('version' => 'v1')), JSON_UNESCAPED_UNICODE);
}
