<?php
/**
 * site_info.php - 站点信息（公开，App 端系统设置页展示）
 * 返回后台「系统设置」配置的站点信息 + API 版本 + 服务地址
 */
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/../config/Config.php';
require_once __DIR__ . '/../config/Database.php';

function readSetting($db, $key, $default = '') {
    try {
        $st = $db->prepare("SELECT svalue FROM api_settings WHERE skey = ?");
        $st->execute(array($key));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? $r['svalue'] : $default;
    } catch (Exception $e) { return $default; }
}

try {
    $db = (new Database())->getConnection();
    $db->exec("CREATE TABLE IF NOT EXISTS api_settings (skey VARCHAR(50) PRIMARY KEY, svalue VARCHAR(255)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // 服务地址（动态）
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $baseUrl = $host !== '' ? 'http://' . $host . '/doo' : '';

    echo json_encode(array(
        'code' => 200, 'message' => '成功',
        'data' => array(
            'site_name' => readSetting($db, 'site_name', 'DOO'),
            'site_desc' => readSetting($db, 'site_desc', ''),
            'logo_url' => readSetting($db, 'logo_url', ''),
            'api_version' => (string)Config::get('api.version', '1.0.0'),
            'service_url' => $baseUrl
        )
    ), JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    echo json_encode(array('code' => 200, 'message' => '成功', 'data' => array(
        'site_name' => 'DOO', 'site_desc' => '', 'logo_url' => '',
        'api_version' => '1.0.0', 'service_url' => ''
    )), JSON_UNESCAPED_UNICODE);
}
