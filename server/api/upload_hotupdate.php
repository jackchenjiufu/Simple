<?php
/**
 * upload_hotupdate.php - WGT 热更新包上传接口（备用入口）
 * 正式入口请使用 wgt_manager.php（admin_auth + RBAC 鉴权）。
 * 本接口使用 X-Auth-Token 头 + 环境变量 UPLOAD_TOKEN 鉴权（未配置时拒绝服务）。
 */
require_once __DIR__ . '/../config/Config.php';
Config::init();

header('Content-Type: application/json; charset=utf-8');

$response = ['code' => 0, 'message' => 'ok'];

// 上传 token：必须通过 .env 的 UPLOAD_TOKEN 显式配置（不再使用公开弱默认值）
$uploadToken = getenv('UPLOAD_TOKEN') ?: Config::get('api.upload_token', '');
if ($uploadToken === '') {
    http_response_code(503);
    echo json_encode(['code' => 503, 'message' => '上传服务未配置（UPLOAD_TOKEN env）']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['code' => 405, 'message' => '仅支持POST']);
    exit;
}

// Token 校验（X-Auth-Token 头）
$token = isset($_SERVER['HTTP_X_AUTH_TOKEN']) ? $_SERVER['HTTP_X_AUTH_TOKEN'] : '';
if (!is_string($token) || $token !== $uploadToken) {
    http_response_code(403);
    echo json_encode(['code' => 403, 'message' => 'Token无效']);
    exit;
}

if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
    http_response_code(400);
    echo json_encode(['code' => 400, 'message' => '文件上传失败: ' . ($_FILES['file']['error'] ?? 'no file')]);
    exit;
}

$file = $_FILES['file'];
$ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
if ($ext !== 'wgt') {
    http_response_code(400);
    echo json_encode(['code' => 400, 'message' => '仅支持wgt文件']);
    exit;
}

// 大小限制 50MB（与 wgt_manager.php 一致）
if ($file['size'] <= 0 || $file['size'] > 50 * 1024 * 1024) {
    http_response_code(400);
    echo json_encode(['code' => 400, 'message' => '文件为空或超过 50MB 限制']);
    exit;
}

$uploadDir = __DIR__ . '/../downloads/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

// 文件名白名单：仅允许含版本号的 app_wgt_v*.wgt 命名（与 check_update.php 的拼接规则一致）
if (!preg_match('/^app_wgt_v[\d_]+(?:\.wgt)$/i', $file['name'])) {
    http_response_code(400);
    echo json_encode(['code' => 400, 'message' => '文件名必须符合 app_wgt_vX_Y_Z.wgt 规范']);
    exit;
}

$destPath = $uploadDir . $file['name'];
if (move_uploaded_file($file['tmp_name'], $destPath)) {
    $fileSize = filesize($destPath);
    $fileUrl = '/doo/server/downloads/' . $file['name'];
    $response = [
        'code' => 0,
        'message' => '上传成功',
        'data' => [
            'file_name' => $file['name'],
            'file_size' => $fileSize,
            'file_url' => $fileUrl
        ]
    ];
} else {
    $response = ['code' => -4, 'message' => '文件保存失败'];
    http_response_code(500);
}

echo json_encode($response);
