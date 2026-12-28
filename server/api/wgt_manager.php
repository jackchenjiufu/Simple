<?php
/**
 * WGT 热更新包上传 & 管理 API
 * GET: 列出所有 WGT 文件
 * POST: 上传新 WGT 文件（multipart/form-data）
 * DELETE: 删除指定 WGT 文件
 */
header('Content-Type: application/json; charset=utf-8');

// 认证
require_once __DIR__ . '/../config/Session.php';
Session::start();
require_once __DIR__ . '/admin_auth.php';
checkAdminAuth();

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../config/Config.php';

$method = $_SERVER['REQUEST_METHOD'];
$uploadDir = __DIR__ . '/../downloads/';

switch ($method) {
    case 'GET':
        // 列出所有 WGT 文件
        $files = [];
        if (is_dir($uploadDir)) {
            $items = scandir($uploadDir);
            foreach ($items as $name) {
                if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'wgt') {
                    $path = $uploadDir . $name;
                    $files[] = [
                        'name' => $name,
                        'size' => filesize($path),
                        'size_mb' => round(filesize($path) / 1024 / 1024, 2),
                        'mtime' => date('Y-m-d H:i:s', filemtime($path)),
                        'url' => self_download_url($name)
                    ];
                }
            }
        }
        // 按时间降序
        usort($files, fn($a, $b) => strcmp($b['mtime'], $a['mtime']));
        echo json_encode(['code' => 200, 'message' => '获取成功', 'data' => $files], JSON_UNESCAPED_UNICODE);
        exit;

    case 'POST':
        // 上传 WGT
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            http_response_code(400);
            echo json_encode(['code' => 400, 'message' => '文件上传失败']);
            exit;
        }

        $file = $_FILES['file'];
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if ($ext !== 'wgt') {
            http_response_code(400);
            echo json_encode(['code' => 400, 'message' => '仅支持 .wgt 文件']);
            exit;
        }

        // 限制 50MB
        if ($file['size'] > 50 * 1024 * 1024) {
            http_response_code(400);
            echo json_encode(['code' => 400, 'message' => '文件超过 50MB 限制']);
            exit;
        }

        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

        $destPath = $uploadDir . $file['name'];
        if (move_uploaded_file($file['tmp_name'], $destPath)) {
            echo json_encode([
                'code' => 200,
                'message' => '上传成功',
                'data' => [
                    'name' => $file['name'],
                    'size' => filesize($destPath),
                    'size_mb' => round(filesize($destPath) / 1024 / 1024, 2),
                    'url' => self_download_url($file['name'])
                ]
            ], JSON_UNESCAPED_UNICODE);
        } else {
            http_response_code(500);
            echo json_encode(['code' => 500, 'message' => '文件保存失败']);
        }
        exit;

    case 'DELETE':
        // 删除 WGT
        $input = json_decode(file_get_contents('php://input'), true);
        $name = basename($input['name'] ?? '');
        if (!$name || strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'wgt') {
            http_response_code(400);
            echo json_encode(['code' => 400, 'message' => '无效的文件名']);
            exit;
        }

        $path = $uploadDir . $name;
        if (file_exists($path) && unlink($path)) {
            echo json_encode(['code' => 200, 'message' => '删除成功']);
        } else {
            http_response_code(500);
            echo json_encode(['code' => 500, 'message' => '删除失败']);
        }
        exit;

    default:
        http_response_code(405);
        echo json_encode(['code' => 405, 'message' => '方法不允许']);
}

/**
 * 生成下载 URL（站点前缀从请求 URI 动态推导，兼容任意部署路径）
 */
function self_download_url($name) {
    $sitePrefix = '/doo';
    if (preg_match('#^(.*?)/server/api/wgt_manager(?:.php)?#', (string)($_SERVER['REQUEST_URI'] ?? ''), $m) && trim($m[1], '/') !== '') {
        $sitePrefix = rtrim($m[1], '/');
    }
    return $sitePrefix . '/server/downloads/' . $name;
}
