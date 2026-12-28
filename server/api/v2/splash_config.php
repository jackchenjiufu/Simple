<?php
/**
 * 启动页配置 API
 * GET  - 获取配置（前端启动时调用）
 * POST - 更新配置（管理后台调用）
 */
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/../config/Database.php';
$db = (new Database())->getConnection();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $stmt = $db->query("SELECT * FROM splash_config WHERE id = 1");
    $config = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$config) {
        $config = [
            'enabled' => 1, 'title' => 'Simple Server',
            'subtitle' => '加载中...', 'logo_url' => '',
            'delay_ms' => 300, 'bg_color' => '#ffffff', 'title_color' => '#ffffff', 'subtitle_color' => 'rgba(255,255,255,0.7)', 'image_url' => ''
        ];
    }
    echo json_encode(["code" => 200, "data" => $config], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // 管理端写操作：统一 RBAC 鉴权
    if (session_status() === PHP_SESSION_NONE) session_start();
    require_once __DIR__ . '/admin_auth.php';
    checkAdminAuth("manage_splash");
    $input = json_decode(file_get_contents("php://input"), true);
    $fields = ['enabled','title','subtitle','logo_url','delay_ms','bg_color','title_color','subtitle_color','image_url'];
    $sets = []; $params = [];
    foreach ($fields as $f) {
        if (isset($input[$f])) {
            $sets[] = "$f = :$f";
            $params[$f] = $input[$f];
        }
    }
    if (empty($sets)) {
        http_response_code(400);
        echo json_encode(["code" => 400, "message" => "无参数"]);
        exit;
    }
    $params['id'] = 1;
    $stmt = $db->prepare("UPDATE splash_config SET " . implode(', ', $sets) . " WHERE id = :id");
    $stmt->execute($params);
    echo json_encode(["code" => 200, "message" => "保存成功"], JSON_UNESCAPED_UNICODE);
    exit;
}
