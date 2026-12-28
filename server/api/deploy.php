<?php
/**
 * 部署接口 - 专用于更新服务端文件
 * POST /api/deploy.php
 * 参数: token, path, content(base64)
 *
 * 不写版本管理、不留垃圾记录
 */

// 部署 token：必须通过环境变量 DEPLOY_TOKEN 显式配置。
// 未配置时直接拒绝部署（不再使用公开的弱默认值，防止任意写入服务端文件）。
$deployToken = getenv('DEPLOY_TOKEN');
if ($deployToken === false || $deployToken === '') {
    http_response_code(503);
    echo json_encode(['code' => 503, 'message' => '部署服务未配置（DEPLOY_TOKEN env）']);
    exit;
}
define('DEPLOY_TOKEN', $deployToken);

// 允许写入的目录
$allowedDirs = [
    '/www/wwwroot/YOUR_SERVER_IP_7070/doo/server/',
    '/www/wwwroot/YOUR_SERVER_IP_7070/doo/admin-web/',
];

header('Content-Type: application/json; charset=UTF-8');

// 验证 token
$token = $_POST['token'] ?? '';
if ($token !== DEPLOY_TOKEN) {
    http_response_code(403);
    echo json_encode(['code' => 403, 'message' => '无权限']);
    exit;
}

$path = $_POST['path'] ?? '';
$content = isset($_POST['content']) ? base64_decode($_POST['content']) : '';

if (!$path || !$content) {
    http_response_code(400);
    echo json_encode(['code' => 400, 'message' => '缺少 path 或 content']);
    exit;
}

// 安全校验：只允许写入允许的目录
$allowed = false;
$realPath = realpath(dirname($path));
foreach ($allowedDirs as $dir) {
    $realDir = realpath($dir);
    if ($realPath && $realDir && strpos($realPath, $realDir) === 0) {
        $allowed = true;
        break;
    }
}

if (!$allowed) {
    http_response_code(403);
    echo json_encode(['code' => 403, 'message' => '禁止写入此路径']);
    exit;
}

if (file_put_contents($path, $content) !== false) {
    echo json_encode(['code' => 200, 'message' => basename($path) . ' 部署成功']);
} else {
    http_response_code(500);
    echo json_encode(['code' => 500, 'message' => '写入失败']);
}
