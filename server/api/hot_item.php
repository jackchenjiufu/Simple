<?php
/**
 * hot_item.php — 热榜条目详情接口（草案，拟 OpenAPI v1.0.6）
 *
 * GET 参数：
 *   article_id  必填 int  热榜文章 articles.id
 *   item_no     选填 int  榜单序号（1 起）；传了返回单条，不传返回该文章全部条目
 *
 * 匿名可读（与 get_articles.php 一致）；图片 image_url 返回本站绝对地址（无图时为 ''）。
 * 数据由 sql/fetch_hot_item_details.php 每日 08:40 抓取写入 hot_item_details。
 */
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/../config/Database.php';

function fail($httpCode, $message) {
    http_response_code($httpCode);
    echo json_encode(['code' => $httpCode, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit();
}

/** 本站相对路径 → 绝对 URL（带端口，与 upload.php 同规则） */
function abs_url($rel) {
    if ($rel === '') return '';
    if (preg_match('#^https?://#i', $rel)) return $rel;
    $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $port = $_SERVER['SERVER_PORT'] ?? '';
    if ($host !== '' && strpos($host, ':') === false && !in_array((string)$port, ['80', '443'], true)) {
        $host .= ':' . $port;
    }
    return $protocol . '://' . $host . $rel;
}

/** 正文 HTML 里的站内相对图片路径 → 绝对 URL（v1.0.7 content） */
function abs_content($html) {
    if ($html === null || $html === '') return '';
    return preg_replace_callback('/\bsrc="(\/doo\/server\/uploads\/[^"]+)"/i', function ($m) {
        return 'src="' . abs_url($m[1]) . '"';
    }, $html);
}

try {
    $pdo = (new Database())->getConnection();
} catch (Exception $e) {
    fail(500, '数据库连接失败');
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    fail(405, '仅支持 GET');
}

$articleIdRaw = isset($_GET['article_id']) ? trim((string)$_GET['article_id']) : '';
if ($articleIdRaw === '') fail(400, '缺少参数 article_id');
if (!ctype_digit($articleIdRaw) || (int)$articleIdRaw <= 0) fail(400, '参数 article_id 无效');
$articleId = (int)$articleIdRaw;

$hasItemNo = isset($_GET['item_no']) && $_GET['item_no'] !== '';
$itemNo = 0;
if ($hasItemNo) {
    $itemNoRaw = trim((string)$_GET['item_no']);
    if (!ctype_digit($itemNoRaw) || (int)$itemNoRaw <= 0) fail(400, '参数 item_no 无效');
    $itemNo = (int)$itemNoRaw;
}

try {
    if ($hasItemNo) {
        $st = $pdo->prepare("SELECT article_id, item_no, source, title, summary, content, image_url, source_url, fetched_at
                             FROM hot_item_details WHERE article_id = ? AND item_no = ? LIMIT 1");
        $st->execute([$articleId, $itemNo]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) fail(404, '未找到该热榜条目');
        echo json_encode([
            'code' => 200,
            'message' => 'success',
            'data' => [
                'article_id' => (int)$row['article_id'],
                'item_no' => (int)$row['item_no'],
                'source' => $row['source'],
                'title' => $row['title'],
                'summary' => $row['summary'],
                'content' => abs_content($row['content'] ?? ''),
                'image_url' => abs_url($row['image_url']),
                'source_url' => $row['source_url'],
                'fetched_at' => $row['fetched_at'],
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit();
    }

    $st = $pdo->prepare("SELECT article_id, item_no, source, title, summary, content, image_url, source_url, fetched_at
                         FROM hot_item_details WHERE article_id = ? ORDER BY item_no ASC");
    $st->execute([$articleId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) fail(404, '未找到该热榜条目');

    $items = [];
    $source = '';
    $fetchedAt = '';
    foreach ($rows as $row) {
        if ($source === '') $source = $row['source'];
        if ($fetchedAt === '') $fetchedAt = $row['fetched_at'];
        $items[] = [
            'item_no' => (int)$row['item_no'],
            'title' => $row['title'],
            'summary' => $row['summary'],
            'content' => abs_content($row['content'] ?? ''),
            'image_url' => abs_url($row['image_url']),
            'source_url' => $row['source_url'],
        ];
    }
    echo json_encode([
        'code' => 200,
        'message' => 'success',
        'data' => [
            'article_id' => $articleId,
            'source' => $source,
            'total' => count($items),
            'fetched_at' => $fetchedAt,
            'items' => $items,
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Exception $e) {
    fail(500, '查询失败');
}
