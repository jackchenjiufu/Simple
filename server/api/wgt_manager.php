<?php
/**
 * WGT 热更新包上传 & 管理 API
 * GET: 列出所有 WGT 文件
 * POST: 上传新 WGT 文件（multipart/form-data）
 * DELETE: 删除指定 WGT 文件
 */
header('Content-Type: application/json; charset=utf-8');

// 认证
if (session_status() === PHP_SESSION_NONE) session_start();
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
                        'url' => '/doo/server/downloads/' . $name
                    ];
                }
            }
        }
        // 按时间降序
        usort($files, fn($a, $b) => strcmp($b['mtime'], $a['mtime']));
        // 安装统计（用户静默热更新成功/失败情况）
        $stats = ['total' => 0, 'ok' => 0, 'fail' => 0, 'devices' => 0, 'per_wgt' => [], 'recent' => []];
        try {
            $db = (new Database())->getConnection();
            $r = $db->query("SELECT COUNT(*) c, SUM(status='ok') ok, SUM(status='fail') fail, COUNT(DISTINCT device_id) devices FROM wgt_installs")->fetch(PDO::FETCH_ASSOC);
            $stats['total'] = (int)$r['c'];
            $stats['ok'] = (int)$r['ok'];
            $stats['fail'] = (int)$r['fail'];
            $stats['devices'] = (int)$r['devices'];
            // 按 wgt 包分组统计
            $perWgt = $db->query(
                "SELECT wgt_name, COUNT(*) total, SUM(status='ok') ok, SUM(status='fail') fail, COUNT(DISTINCT device_id) devices
                 FROM wgt_installs GROUP BY wgt_name ORDER BY MAX(id) DESC LIMIT 10"
            )->fetchAll(PDO::FETCH_ASSOC);
            $stats['per_wgt'] = $perWgt;
            // 最近记录（含失败原因、系统版本、App版本）
            $recent = $db->query(
                "SELECT id, device_id, wgt_name, status, version, model, sys_version, message, created_at
                 FROM wgt_installs ORDER BY id DESC LIMIT 20"
            )->fetchAll(PDO::FETCH_ASSOC);
            $stats['recent'] = $recent;
        } catch (Exception $e) {}
        echo json_encode(['code' => 200, 'message' => '获取成功', 'data' => $files, 'stats' => $stats], JSON_UNESCAPED_UNICODE);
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
            // 写 wgt 追踪记录（热更新自动生效；不参与版本控制与更新日志）
            try {
                $db = (new Database())->getConnection();
                $ver = '1.0.0';
                if (preg_match('/v(\d+\.\d+\.\d+)/', $file['name'], $m)) $ver = $m[1];
                $stmt = $db->prepare("INSERT INTO app_versions (version, description, update_type, download_url) VALUES (?, 'WGT 热更新', 'wgt', ?)");
                $stmt->execute([$ver, $file['name']]);
            } catch (Exception $e) {}
            echo json_encode([
                'code' => 200,
                'message' => '上传成功',
                'data' => [
                    'name' => $file['name'],
                    'size' => filesize($destPath),
                    'size_mb' => round(filesize($destPath) / 1024 / 1024, 2),
                    'url' => '/doo/server/downloads/' . $file['name']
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
