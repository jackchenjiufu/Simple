<?php
/**
 * admin_api_monitor.php - API 响应时间实时监控（独立模块）
 *
 * 功能：对线上真实的 API 端点做内部回环 HTTP 探测，返回每个端点的
 *       响应时间、HTTP 状态、返回大小，供前端「接口监控」页面展示。
 *       实时反映各接口当前健康度（可抓出 recommend=1.3s 这类偶发慢接口）。
 *
 * 鉴权：checkAdminAuth('view_stats') —— 仅 admin/super_admin 可看。
 * 使用：GET/POST admin_api_monitor.php?admin_token=xxx&admin_uid=xxx
 *       可选参数 action=probe（默认）触发一次探测。
 */
require_once __DIR__ . '/../../config/Session.php';
Session::start();
require_once __DIR__ . '/../admin_auth.php';
checkAdminAuth('view_stats');

// 全局管理员 Token（探测内部接口鉴权用）
$tk = getenv('ADMIN_TOKEN') ?: (Config::get('api.admin_token', '') ?: '');

// 内部回环基址（探测要从本机发，避免走外网/防火墙）
$base = 'http://127.0.0.1:7070/doo/server/api/v2/';

// 各探测端点：只测只读/幂等接口，避免探测产生副作用
$endpoints = array(
    array('name' => '轮播',              'url' => $base . 'get_carousels.php',                             'method' => 'GET'),
    array('name' => '公告',              'url' => $base . 'announcements.php',      'method' => 'POST', 'json' => true, 'data' => array('action' => 'get_announcements')),
    array('name' => '图片推荐',          'url' => $base . 'recommend_images.php',                          'method' => 'GET'),
    array('name' => '文章列表',          'url' => $base . 'get_articles.php?limit=5',                     'method' => 'GET'),
    array('name' => '后台统计',          'url' => $base . 'admin_stats.php',                              'method' => 'GET'),
    array('name' => '系统监控',          'url' => $base . 'system_monitor.php?type=overview',             'method' => 'GET'),
    array('name' => '用户列表',          'url' => $base . 'admin_users.php?page=1&limit=3',               'method' => 'GET'),
    array('name' => '轮播管理',          'url' => $base . 'admin_carousels.php?page=1&limit=3',           'method' => 'GET'),
);

function probe($ep, $tk) {
    $sep = (strpos($ep['url'], '?') === false) ? '?' : '&';
    $url = $ep['url'] . $sep . 'admin_token=' . urlencode($tk);
    $ch = curl_init($url);
    $opts = array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_USERAGENT => 'doo-api-monitor/1.0',
    );
    if (strtoupper($ep['method']) === 'POST') {
        $opts[CURLOPT_POST] = true;
        if (!empty($ep['data'])) {
            $opts[CURLOPT_POSTFIELDS] = !empty($ep['json'])
                ? json_encode($ep['data'], JSON_UNESCAPED_UNICODE)
                : http_build_query($ep['data']);
            if (!empty($ep['json'])) {
                $opts[CURLOPT_HTTPHEADER] = array('Content-Type: application/json');
            }
        }
    }
    curl_setopt_array($ch, $opts);
    $start = microtime(true);
    $body = curl_exec($ch);
    $time = round((microtime(true) - $start) * 1000, 1);
    $info = curl_getinfo($ch);
    $err = curl_error($ch);
    curl_close($ch);

    $code = isset($info['http_code']) ? (int)$info['http_code'] : 0;
    $size = $body === false ? 0 : strlen($body);
    $status = 'ok';
    if ($err !== '') { $status = 'err'; }
    elseif ($code === 0) { $status = 'timeout'; }
    elseif ($code >= 500) { $status = 'err'; }
    elseif ($code >= 400) { $status = 'warn'; }

    return array(
        'name' => $ep['name'],
        'url' => $ep['url'],
        'method' => $ep['method'],
        'time_ms' => $time,
        'http' => $code,
        'size' => $size,
        'status' => $status,
        'error' => $err,
        'time' => date('H:i:s'),
    );
}

$results = array();
foreach ($endpoints as $ep) {
    $results[] = probe($ep, $tk);
}

// 汇总：总耗时 + 慢接口统计
usort($results, function ($a, $b) { return $b['time_ms'] <=> $a['time_ms']; });
$total = round(array_sum(array_column($results, 'time_ms')), 1);
$slow = array_values(array_filter($results, function ($r) { return $r['time_ms'] > 500 || $r['status'] !== 'ok'; }));
$okCount = count(array_filter($results, function ($r) { return $r['status'] === 'ok'; }));

http_response_code(200);
echo json_encode(array(
    'code' => 200,
    'message' => 'ok',
    'data' => array(
        'probed_at' => date('Y-m-d H:i:s'),
        'total_ms' => $total,
        'ok_count' => $okCount,
        'total_count' => count($results),
        'slow' => $slow,
        'interfaces' => $results,
    )
), JSON_UNESCAPED_UNICODE);
