<?php
/**
 * logout.php - 用户登出
 *
 * 作废当前登录态的 auth_token（清除 Redis token 缓存 + 置空 users.auth_token），并销毁 PHP session。
 * 只注销持有该 token 的登录态：若用户已在别处重新登录（users.auth_token 已换成新值），
 * UPDATE 条件不匹配，不会影响新 token。
 *
 * 兼容：Authorization: Bearer <token> / JSON body {token} / 仅 Session。
 * 响应：{code:200, message:"登出成功"}（与 admin_logout.php / REST auth/logout 一致）
 */
require_once __DIR__ . '/cors_headers.php';
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../config/TokenAuth.php';
if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/../config/Session.php';
    Session::start();
}

// 1) 提取 Bearer token（App 端全局拦截器会自动附带）
$headers = function_exists('getallheaders') ? getallheaders() : array();
$auth = isset($headers['Authorization']) ? $headers['Authorization'] : (isset($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : '');
$token = '';
if (preg_match('/Bearer\s+(\S+)/i', $auth, $m)) {
    $token = $m[1];
}
// 2) 兼容 JSON body 里的 token
if ($token === '') {
    $raw = file_get_contents('php://input');
    $input = json_decode($raw, true);
    if (is_array($input) && !empty($input['token']) && is_string($input['token'])) {
        $token = trim($input['token']);
    }
}
// 3) 兼容仅带 Session 的 Web 端：login.php 会把同一个 token 同时写入 session
if ($token === '' && !empty($_SESSION['token']) && is_string($_SESSION['token'])) {
    $token = trim($_SESSION['token']);
}

if ($token !== '') {
    try {
        $db = (new Database())->getConnection();
        TokenAuth::revokeToken($db, $token);
    } catch (Throwable $e) {
        // 数据库不可用时至少删除缓存
        TokenAuth::forgetToken($token);
    }
}

// 销毁当前 session（Redis session 会由 handler 删除对应 key）
$_SESSION = array();
if (session_status() === PHP_SESSION_ACTIVE) {
    session_destroy();
}

http_response_code(200);
echo json_encode(array("message" => "登出成功", "code" => 200), JSON_UNESCAPED_UNICODE);
