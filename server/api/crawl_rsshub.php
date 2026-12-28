<?php
/**
 * crawl_rsshub.php — RSSHub 新来源抓取（36氪快讯 / 掘金热榜 / 少数派 Matrix / B站热搜）
 *
 * 请求：GET ?source=36kr|juejin|sspai|bilibili
 * 鉴权：checkAdminAuth()（admin_token query 或 X-Admin-Token 头，与现有 crawl_*.php 一致）
 *
 * 入库口径（技术负责人确认）：
 *  - 每条 feed item 落一篇 articles：title = item.title；content = feed 的 content_html
 *    （无则 content_text/summary，保留图片并做白名单净化）；created_at = item.date_published（转东八区）；
 *    excerpt = 纯文本前 200 字；category = 源名；tags = "源名,热榜"；status=published；无热度字段。
 *  - 去重：同账号 + 同 category + 同标题 7 天内已存在则跳过。
 */
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/admin_auth.php';
checkAdminAuth();

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../config/Cache.php';

const RSSHUB_BASE = 'http://127.0.0.1:1200';
const RSSHUB_SOURCES = [
    '36kr'     => ['category' => '36氪',   'label' => '36氪快讯',      'author' => '36氪小编',   'route' => '/36kr/newsflashes',           'log' => 'crawl_rsshub_36kr.log'],
    'juejin'   => ['category' => '掘金',   'label' => '掘金热榜',      'author' => '掘金小编',   'route' => '/juejin/trending/all/weekly', 'log' => 'crawl_rsshub_juejin.log'],
    'sspai'    => ['category' => '少数派', 'label' => '少数派 Matrix', 'author' => '少数派小编', 'route' => '/sspai/matrix',              'log' => 'crawl_rsshub_sspai.log'],
    'bilibili' => ['category' => 'B站',    'label' => 'B站热搜',       'author' => 'B站小编',    'route' => '/bilibili/hot-search',        'log' => 'crawl_rsshub_bilibili.log'],
];

function rsshub_fail($http, $msg, $logFile = null) {
    if ($logFile) {
        @file_put_contents(__DIR__ . '/' . $logFile, date('Y-m-d H:i:s') . " - 错误: {$msg}\n", FILE_APPEND);
    }
    http_response_code($http);
    echo json_encode(['code' => $http, 'message' => $msg], JSON_UNESCAPED_UNICODE);
    exit();
}

/** 正文 HTML 白名单净化（保留图片；去脚本/事件/iframe 等） */
function rsshub_sanitize($html) {
    $html = trim((string)$html);
    if ($html === '') return '';
    if (strpos($html, '<') === false) {
        return '<p>' . nl2br(htmlspecialchars($html, ENT_QUOTES | ENT_HTML5, 'UTF-8')) . '</p>';
    }
    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body><div id="rs-root">' . $html . '</div></body></html>', LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    $xp = new DOMXPath($doc);
    foreach ($xp->query('//script|//style|//iframe|//noscript|//form|//input|//button|//svg|//canvas|//video|//audio|//object|//embed') as $n) {
        if ($n->parentNode) $n->parentNode->removeChild($n);
    }
    $allow = ['p','br','h1','h2','h3','h4','ul','ol','li','strong','b','em','i','blockquote','a','img','figure','figcaption','table','thead','tbody','tr','td','th','code','pre','hr','span','div','section'];
    $nodes = [];
    foreach ($xp->query('//div[@id="rs-root"]//*') as $n) { $nodes[] = $n; }
    foreach ($nodes as $n) {
        if (!$n->parentNode) continue;
        $tag = strtolower($n->nodeName);
        if (!in_array($tag, $allow, true)) {
            while ($n->firstChild) { $n->parentNode->insertBefore($n->firstChild, $n); }
            $n->parentNode->removeChild($n);
            continue;
        }
        $attrs = [];
        foreach ($n->attributes as $a) { $attrs[] = $a->nodeName; }
        foreach ($attrs as $an) {
            $anl = strtolower($an);
            $keep = ($tag === 'img' && in_array($anl, ['src', 'alt'], true))
                 || ($tag === 'a' && in_array($anl, ['href'], true));
            if (!$keep) $n->removeAttribute($an);
        }
        if ($tag === 'img') {
            $src = trim((string)$n->getAttribute('src'));
            if ($src === '' || stripos($src, 'data:') === 0) { $n->parentNode->removeChild($n); continue; }
            if (strpos($src, '//') === 0) $n->setAttribute('src', 'https:' . $src);
            $n->setAttribute('loading', 'lazy');
        }
        if ($tag === 'a') {
            $href = $n->getAttribute('href');
            if ($href === '' || !preg_match('#^https?://#i', $href)) $n->removeAttribute('href');
            else { $n->setAttribute('rel', 'nofollow noopener'); $n->setAttribute('target', '_blank'); }
        }
    }
    $root = $xp->query('//div[@id="rs-root"]')->item(0);
    if (!$root) return '';
    $out = '';
    foreach ($root->childNodes as $c) { $out .= $doc->saveHTML($c); }
    return trim($out);
}

function rsshub_to_cst($datePublished) {
    $dp = trim((string)$datePublished);
    if ($dp === '') return null;
    try {
        $dt = new DateTime($dp);
        $dt->setTimezone(new DateTimeZone('Asia/Shanghai'));
        $ts = $dt->getTimestamp();
        if ($ts <= 0 || $ts > time() + 86400 * 2) return null;
        return $dt->format('Y-m-d H:i:s');
    } catch (Throwable $e) {
        return null;
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    rsshub_fail(405, '不支持的请求方法');
}

$source = isset($_GET['source']) ? trim((string)$_GET['source']) : '';
if ($source === '' || !isset(RSSHUB_SOURCES[$source])) {
    rsshub_fail(400, '缺少或未知的 source（可选：36kr / juejin / sspai / bilibili）');
}
$cfg = RSSHUB_SOURCES[$source];
$logFile = $cfg['log'];

try {
    $pdo = (new Database())->getConnection();
} catch (Exception $e) {
    rsshub_fail(500, '数据库连接失败', $logFile);
}

try {
    // 1) 拉 RSSHub jsonfeed
    $url = RSSHUB_BASE . $cfg['route'] . '?format=json';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 25,
        CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_USERAGENT => 'SimpleDOO-RSSHub-Crawler/1.0',
        CURLOPT_HTTPHEADER => ['Accept: application/feed+json, application/json'],
    ]);
    $body = curl_exec($ch);
    $curlErr = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false || $httpCode !== 200) {
        throw new Exception("RSSHub 请求失败（http={$httpCode} " . mb_substr($curlErr, 0, 80) . "）");
    }
    $json = json_decode($body, true);
    if (!is_array($json) || empty($json['items']) || !is_array($json['items'])) {
        throw new Exception('RSSHub 返回为空或无 items');
    }

    // 2) 小编账号
    $st = $pdo->prepare("SELECT id FROM users WHERE username = 'rsshub_editor' LIMIT 1");
    $st->execute();
    $editorId = (int)$st->fetchColumn();
    if ($editorId <= 0) throw new Exception('缺少 rsshub_editor 账号');

    $ins = $pdo->prepare("INSERT INTO articles (title, content, excerpt, author, tags, category, user_id, created_at, status)
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'published')");
    $dup = $pdo->prepare("SELECT id FROM articles WHERE user_id = ? AND category = ? AND title = ?
                          AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) LIMIT 1");

    // 3) 逐条 feed item 落一篇文章
    $total = 0; $inserted = 0; $skipped = 0; $sample = null;
    foreach ($json['items'] as $it) {
        $t = trim((string)($it['title'] ?? ''));
        if ($t === '') continue;
        if (++$total > 50) break;
        $t = mb_substr($t, 0, 250, 'UTF-8');

        $dup->execute([$editorId, $cfg['category'], $t]);
        if ($dup->fetchColumn()) { $skipped++; continue; }

        $raw = (string)($it['content_html'] ?? '');
        if (trim($raw) === '') $raw = (string)($it['content_text'] ?? '');
        if (trim($raw) === '') $raw = (string)($it['summary'] ?? '');
        if (trim($raw) === '') $raw = $t;
        $content = rsshub_sanitize($raw);
        if ($content === '') $content = '<p>' . htmlspecialchars($t, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</p>';

        $plain = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $excerpt = mb_substr($plain, 0, 200, 'UTF-8');

        $createdAt = rsshub_to_cst($it['date_published'] ?? ($it['date_modified'] ?? ''));
        if ($createdAt === null) $createdAt = date('Y-m-d H:i:s');

        $ins->execute([
            $t, $content, $excerpt, $cfg['author'], $cfg['category'] . ',热榜', $cfg['category'],
            $editorId, $createdAt,
        ]);
        $nid = (int)$pdo->lastInsertId();
        $inserted++;
        if ($sample === null) {
            $sample = ['id' => $nid, 'title' => $t, 'created_at' => $createdAt, 'content_len' => mb_strlen($content, 'UTF-8')];
        }
    }

    if ($inserted > 0) Cache::forget('articles:*');

    $logMsg = date('Y-m-d H:i:s') . " - {$source} 抓取完成：feed_items={$total} inserted={$inserted} skipped={$skipped}\n";
    @file_put_contents(__DIR__ . '/' . $logFile, $logMsg, FILE_APPEND);

    echo json_encode([
        'code' => 200,
        'message' => '抓取完成',
        'data' => [
            'source' => $source,
            'category' => $cfg['category'],
            'feed_items' => $total,
            'inserted' => $inserted,
            'skipped' => $skipped,
            'sample' => $sample,
        ],
    ], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    rsshub_fail(502, $e->getMessage(), $logFile);
}
