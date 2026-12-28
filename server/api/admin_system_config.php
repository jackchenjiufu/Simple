<?php
/**
 * admin_system_config.php - 系统设置（管理员）
 *
 * GET  action=site     → 站点信息（api_settings 表）
 * GET  action=config   → 系统配置展示（Config/.env 非敏感项）
 * POST action=site     → 保存站点信息（site_name/site_desc/logo_url）
 * POST action=password → 修改当前管理员密码（校验旧密码）
 * POST action=flush    → 清空全部缓存
 */
require_once __DIR__ . '/../config/Session.php';
Session::start();
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");
header("Access-Control-Allow-Origin: *");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/admin_auth.php';
checkAdminAuth();

require_once __DIR__ . '/../config/Config.php';
require_once __DIR__ . '/../config/Database.php';

$method = $_SERVER['REQUEST_METHOD'];
$input = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
$action = isset($_GET['action']) ? trim($_GET['action']) : (isset($input['action']) ? trim($input['action']) : 'site');

/** 读 api_settings 键值 */
function readSetting($db, $key, $default = '') {
    try {
        $st = $db->prepare("SELECT svalue FROM api_settings WHERE skey = ?");
        $st->execute(array($key));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? $r['svalue'] : $default;
    } catch (Exception $e) { return $default; }
}
/** 写 api_settings 键值 */
function writeSetting($db, $key, $value) {
    $st = $db->prepare("INSERT INTO api_settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)");
    $st->execute(array($key, $value));
}

try {
    $db = (new Database())->getConnection();
    $db->exec("CREATE TABLE IF NOT EXISTS api_settings (skey VARCHAR(50) PRIMARY KEY, svalue VARCHAR(255)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    if ($action === 'config') {
        // 系统配置展示（非敏感）
        echo json_encode(array('code' => 200, 'message' => '成功', 'data' => array(
            'api_version' => (string)Config::get('api.version', '1.0.0'),
            'download_base_url' => (string)Config::get('api.download_base_url', ''),
            'cors_origins' => (array)Config::get('api.allowed_origins', array('*')),
            'upload_max_size' => (int)Config::get('upload.max_size', 5 * 1024 * 1024),
            'upload_types' => (array)Config::get('upload.allowed_types', array()),
            'smtp_enabled' => (bool)Config::get('smtp.enabled', true),
            'smtp_from' => (string)Config::get('smtp.from_email', ''),
            'redis' => array(
                'enabled' => (bool)Config::get('redis.enabled', true),
                'host' => (string)Config::get('redis.host', '127.0.0.1'),
                'port' => (int)Config::get('redis.port', 6379)
            ),
            'ai_model' => (string)Config::get('ai.model', 'deepseek-chat'),
            'server_software' => $_SERVER['SERVER_SOFTWARE'] ?? '',
            'php_version' => PHP_VERSION
        )), JSON_UNESCAPED_UNICODE);

    } elseif ($action === 'password' && $method === 'POST') {
        // 修改当前管理员密码
        $oldPwd = $input['old_password'] ?? '';
        $newPwd = $input['new_password'] ?? '';
        $adminId = isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : 0;
        if ($adminId <= 0) {
            http_response_code(401);
            echo json_encode(array('code' => 401, 'message' => '未登录'), JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (strlen($newPwd) < 6) {
            http_response_code(400);
            echo json_encode(array('code' => 400, 'message' => '新密码至少 6 位'), JSON_UNESCAPED_UNICODE);
            exit;
        }
        $st = $db->prepare("SELECT password FROM users WHERE id = ?");
        $st->execute(array($adminId));
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || !password_verify($oldPwd, $row['password'])) {
            http_response_code(400);
            echo json_encode(array('code' => 400, 'message' => '旧密码错误'), JSON_UNESCAPED_UNICODE);
            exit;
        }
        $up = $db->prepare("UPDATE users SET password = ? WHERE id = ?");
        $up->execute(array(password_hash($newPwd, PASSWORD_DEFAULT), $adminId));
        echo json_encode(array('code' => 200, 'message' => '密码已修改'), JSON_UNESCAPED_UNICODE);

    } elseif ($action === 'flush' && $method === 'POST') {
        require_once __DIR__ . '/../config/Cache.php';
        $n = Cache::flushAll();
        echo json_encode(array('code' => 200, 'message' => '已清空 ' . $n . ' 个缓存 key', 'data' => array('flushed' => $n)), JSON_UNESCAPED_UNICODE);

    } else { // site（GET 或 POST 保存）
        if ($method === 'POST') {
            $name = trim($input['site_name'] ?? '');
            $desc = trim($input['site_desc'] ?? '');
            $logo = trim($input['logo_url'] ?? '');
            if ($name === '') {
                http_response_code(400);
                echo json_encode(array('code' => 400, 'message' => '站点名称不能为空'), JSON_UNESCAPED_UNICODE);
                exit;
            }
            writeSetting($db, 'site_name', $name);
            writeSetting($db, 'site_desc', $desc);
            writeSetting($db, 'logo_url', $logo);
            // v2/site_info.php 带 300s 缓存：站点信息变更后立即失效（不影响 v1 行为）
            require_once __DIR__ . '/../config/Cache.php';
            Cache::forget('site_info:*');
            echo json_encode(array('code' => 200, 'message' => '站点信息已保存'), JSON_UNESCAPED_UNICODE);
        } else {
            echo json_encode(array('code' => 200, 'message' => '成功', 'data' => array(
                'site_name' => readSetting($db, 'site_name', 'DOO'),
                'site_desc' => readSetting($db, 'site_desc', ''),
                'logo_url' => readSetting($db, 'logo_url', '')
            )), JSON_UNESCAPED_UNICODE);
        }
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(array('code' => 500, 'message' => '操作失败: ' . $e->getMessage()), JSON_UNESCAPED_UNICODE);
}
