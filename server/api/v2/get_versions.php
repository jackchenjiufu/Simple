<?php
// 设置CORS头，允许跨域请求
// 设置响应内容类型为JSON
header("Content-Type: application/json; charset=UTF-8");

// 引入数据库连接类
include_once __DIR__ . '/../config/Database.php';

try {
    // 创建数据库实例
    $database = new Database();
    // 获取数据库连接
    $db = $database->getConnection();

    // 准备SQL查询语句，查询所有版本，按ID降序排列
    $query = "SELECT id, version, description, download_url, created_at, update_type, platform, force_update FROM app_versions ORDER BY id DESC";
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
        $item['platform'] = $item['platform'] ?? '';
        $item['update_type'] = $item['update_type'] ?? $item['type'];
        $item['force_update'] = (int)($item['force_update'] ?? 0);
        // 兼容前端 v.file_size 字段（表中无该列时显示空）
        $item['file_size'] = $item['file_size'] ?? '';
        
        // 确保下载URL是完整的
        // 三种历史写法都要兼容：完整URL / 带路径的 /doo/server/downloads/x.apk / 纯文件名 x.apk
        if (!empty($item['download_url'])) {
            $u = trim($item['download_url']);
            if (preg_match('#^https?://#i', $u)) {
                $item['downloadUrl'] = $u;
            } else {
                // DOWNLOAD_BASE_URL 本身已含 /downloads/，这里只补文件名，别再加一层
                $baseUrl = rtrim(Config::get('api.download_base_url', ''), '/');
                if ($baseUrl === '') {
                    $baseUrl = 'http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . '/doo/server/downloads';
                } elseif (substr($baseUrl, -9) !== 'downloads') {
                    $baseUrl .= '/downloads';
                }
                $item['downloadUrl'] = $baseUrl . '/' . basename($u);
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
    // 捕获异常
    // 返回500错误状态码
    http_response_code(500);
    // 返回错误信息
    echo json_encode(array("message" => "获取失败", "code" => 500, "error" => $e->getMessage()), JSON_UNESCAPED_UNICODE);
}
?>
