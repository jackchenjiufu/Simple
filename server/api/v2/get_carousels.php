<?php
/**
 * v2/get_carousels.php — 轮播图列表（v2 真实实现）
 *
 * 与 v1 的差异：
 *  - 独立实现（不再转发 v1），保留 link_type/link_id/link_url 与图片 URL 规范化
 *  - 响应多 is_active 字段；数值字段归一为 int
 *  - 支持 limit/offset/page/page_size（默认不传 = 返回全部启用轮播，与 v1 一致），返回顶层 pagination
 *  - 缓存 key carousels:v2:list（TTL 600s，仍受后台 carousels:* 失效覆盖）
 *  - 异常不回传内部信息
 */
require_once __DIR__ . '/../../config/ApiV2.php';
require_once __DIR__ . '/../../config/Cache.php';

ApiV2::boot();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    if (!headers_sent()) header('Allow: GET, OPTIONS');
    ApiV2::fail(405, '不支持的请求方法');
    exit;
}

/** 轮播图片 URL 规范化：修复 /doo//doo 双斜杠；补全协议（// 开头） */
function v2_normalize_carousel_image($url) {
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
    $db = ApiV2::db();

    // 查询所有启用的轮播图：跳转字段 + 稳定排序（sort 相同按 id）
    $rows = Cache::remember('carousels:v2:list', 600, function () use ($db) {
        $query = "SELECT id, title, author, image_url, sort_order, is_active, link_type, link_id, link_url
                  FROM carousels WHERE is_active = 1 ORDER BY sort_order ASC, id ASC";
        $stmt = $db->prepare($query);
        $stmt->execute();
        $out = array();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $linkType = (isset($row['link_type']) && $row['link_type'] !== null && $row['link_type'] !== '')
                ? (string)$row['link_type'] : 'none';
            $out[] = array(
                'id' => (int)$row['id'],
                'title' => (string)$row['title'],
                'author' => (string)$row['author'],
                'image' => v2_normalize_carousel_image($row['image_url']),
                'sort' => (int)$row['sort_order'],
                'link_type' => $linkType,
                'link_id' => isset($row['link_id']) ? (int)$row['link_id'] : 0,
                'link_url' => isset($row['link_url']) ? (string)$row['link_url'] : '',
                'is_active' => isset($row['is_active']) ? (int)$row['is_active'] : 1,
            );
        }
        return $out;
    });
    if (!is_array($rows)) $rows = array();

    $total = count($rows);
    $paging = ApiV2::parsePaging($_GET, 0, 100);
    $limit = $paging['limit'];
    $offset = $paging['offset'];
    if ($limit > 0) {
        $list = array_slice($rows, $offset, $limit);
    } elseif ($offset > 0) {
        $list = array_slice($rows, $offset);
    } else {
        $list = $rows;
    }
    $pagination = ApiV2::pagination($total, $limit, $offset);

    ApiV2::respond($list, '获取成功', 200, $pagination);
} catch (Throwable $e) {
    ApiV2::logError('get_carousels', $e);
    ApiV2::fail(500, '获取失败');
}
