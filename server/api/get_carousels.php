<?php
// 设置CORS头，允许跨域请求
// 设置响应内容类型为JSON
header("Content-Type: application/json; charset=UTF-8");

// 引入数据库连接类
include_once __DIR__ . '/../config/Database.php';
// 引入缓存类（Redis 不可用时自动静默降级，不影响业务）
require_once __DIR__ . '/../config/Cache.php';

/** 轮播图片 URL 规范化：修复 /doo//doo 双斜杠；补全协议（// 开头） */
function normalizeCarouselImage($url) {
    $url = trim((string)$url);
    if ($url === '') return $url;
    // 协议相对 // 开头 → 补 https:
    if (strpos($url, '//') === 0) $url = 'https:' . $url;
    // 修复路径双斜杠 //doo/（端口后/路径中），不破坏 http:// 协议
    if (strpos($url, '//doo/') !== false) {
        $url = preg_replace('#([^:])//doo/#', '$1/doo/', $url);
    }
    return $url;
}

try {
    // 创建数据库实例
    $database = new Database();
    // 获取数据库连接
    $db = $database->getConnection();

    // 从缓存读取轮播图列表（600 秒），未命中时执行查询并回填缓存
    $result = Cache::remember('carousels:list', 600, function () use ($db) {
        // 查询所有启用的轮播图：跳转字段 + 稳定排序（sort 相同按 id）
        $query = "SELECT id, title, author, image_url as image, sort_order as sort, link_type, link_id, link_url FROM carousels WHERE is_active = 1 ORDER BY sort_order ASC, id ASC";
        $stmt = $db->prepare($query);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        // 图片 URL 规范化：修复 /doo//doo 双斜杠等路径问题
        foreach ($rows as &$row) {
            $row['image'] = normalizeCarouselImage($row['image']);
            $row['link_type'] = isset($row['link_type']) ? $row['link_type'] : 'none';
            $row['link_id'] = isset($row['link_id']) ? (int)$row['link_id'] : 0;
            $row['link_url'] = isset($row['link_url']) ? $row['link_url'] : '';
        }
        unset($row);
        return $rows;
    });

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