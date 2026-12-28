<?php
// v2 验证接口：轮播图列表（API 版本控制 /api/v2/get_carousels.php）
// 本文件位于 api/v2/ 子目录，所有相对 require 需用 dirname(__DIR__) 上溯到 api/ 后拼接
require_once dirname(__DIR__) . '/../config/Database.php';
require_once dirname(__DIR__) . '/../config/Cache.php';

// 设置响应内容类型为 JSON
header("Content-Type: application/json; charset=UTF-8");

try {
    // 创建数据库实例并获取连接（缓存回调中使用）
    $database = new Database();
    $db = $database->getConnection();

    // 查询所有启用的轮播图，按排序字段升序排列；用 Cache::remember 缓存 600 秒
    // 缓存不可用时自动静默降级走数据库，回调异常由下方 try/catch 兜底
    $result = Cache::remember('carousels:list', 600, function () use ($db) {
        $query = "SELECT id, title, author, image_url as image, sort_order as sort FROM carousels WHERE is_active = 1 ORDER BY sort_order ASC";
        $stmt = $db->prepare($query);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    });

    // 返回200成功状态码
    http_response_code(200);
    // 返回JSON响应（结构与 v1 get_carousels.php 一致：code/message/data）
    echo json_encode(array("message" => "获取成功", "code" => 200, "data" => $result), JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    // 捕获异常（缓存降级或数据库异常均由此兜底，不影响业务）
    // 返回500错误状态码
    http_response_code(500);
    // 返回错误信息
    echo json_encode(array("message" => "获取失败", "code" => 500, "error" => $e->getMessage()), JSON_UNESCAPED_UNICODE);
}
