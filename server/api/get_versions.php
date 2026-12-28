<?php
// 设置CORS头，允许跨域请求
// 设置响应内容类型为JSON
header("Content-Type: application/json; charset=UTF-8");

// 管理员鉴权（版本管理属后台功能，不再匿名开放）
require_once __DIR__ . '/../config/Session.php';
Session::start();
require_once __DIR__ . '/admin_auth.php';
checkAdminAuth();

// 引入数据库连接类
include_once __DIR__ . '/../config/Database.php';

try {
    // 创建数据库实例
    $database = new Database();
    // 获取数据库连接
    $db = $database->getConnection();

    // 准备SQL查询语句，查询所有版本，按ID降序排列
    $query = "SELECT id, version, description, download_url, created_at FROM app_versions ORDER BY id DESC";
    // 预处理SQL语句
    $stmt = $db->prepare($query);
    // 执行查询
    $stmt->execute();
    // 获取所有结果
    $result = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 格式化创建时间和下载URL
    foreach ($result as &$item) {
        $item['createTime'] = date('Y-m-d H:i', strtotime($item['created_at']));
        // 兼容前端 v.type 字段：按扩展名推断类型
        $item['type'] = (strpos($item['download_url'], '.wgt') !== false) ? 'wgt' : 'apk';
        // 兼容前端 v.file_size 字段（表中无该列时显示空）
        $item['file_size'] = $item['file_size'] ?? '';
        
        // 确保下载URL是完整的
        if (!empty($item['download_url'])) {
            // 如果下载URL不是完整的URL，添加前缀
            if (strpos($item['download_url'], 'http://') !== 0 && strpos($item['download_url'], 'https://') !== 0) {
                $baseUrl = Config::get('api.download_base_url', '');
                if ($baseUrl === '' && isset($_SERVER['HTTP_HOST'])) {
                    $baseUrl = 'http://' . $_SERVER['HTTP_HOST'] . '/doo/server';
                }
                $item['downloadUrl'] = rtrim($baseUrl, '/') . '/downloads/' . $item['download_url'];
            } else {
                $item['downloadUrl'] = $item['download_url'];
            }
        } else {
            $item['downloadUrl'] = '';
        }
    }

    // 返回200成功状态码
    http_response_code(200);
    // 返回JSON响应
    echo json_encode(array("message" => "获取成功", "code" => 200, "data" => $result), JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    error_log("[get_versions] " . $e->getMessage());
    http_response_code(500);
    echo json_encode(array("message" => "获取失败", "code" => 500), JSON_UNESCAPED_UNICODE);
}
?>
