<?php
/**
 * admin_api_monitor.php - API 响应时间实时监控（独立模块）
 *
 * 对「当前生效的 API 版本」做内部回环 HTTP 探测，返回每个端点的响应时间、
 * HTTP 状态、返回大小，供前端「接口监控」页面展示。
 * 探测目标由 api_settings.api_version 决定：
 *   v4 → http://127.0.0.1:3120/api/v4/<name>            (Go 引擎)
 *   v3 → http://127.0.0.1:3100/api/v3/<name>            (NestJS；get_carousels→carousels、get_articles→articles)
 *   v2 → http://127.0.0.1:7070/doo/server/api/v2/<name>.php
 *   v1 → http://127.0.0.1:7070/doo/server/api/<name>.php
 * 探测 token：库里 super_admin 的 auth_token（v1~v4 都认用户 token），取不到回退全局 ADMIN_TOKEN。
 *
 * 鉴权：checkAdminAuth('view_stats') —— 仅 admin/super_admin 可看。
 * 使用：GET/POST admin_api_monitor.php?admin_token=xxx&admin_uid=xxx
 */
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../admin_auth.php';
checkAdminAuth('view_stats');

// 当前生效版本 + 探测 token
$ver = 'v2';
$tk = '';
try {
    $db = (new Database())->getConnection();
    $st = $db->prepare("SELECT svalue FROM api_settings WHERE skey = 'api_version'");
    $st->execute();
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row && !empty($row['svalue'])) { $ver = $row['svalue']; }
    $st2 = $db->prepare("SELECT auth_token FROM users WHERE role = 'super_admin' AND auth_token IS NOT NULL AND auth_token <> '' ORDER BY id LIMIT 1");
    $st2->execute();
    $r2 = $st2->fetch(PDO::FETCH_ASSOC);
    if ($r2 && !empty($r2['auth_token'])) { $tk = $r2['auth_token']; }
} catch (Exception $e) {
    // 数据库异常 → 退回旧行为（v2 + 全局 token）
}
if ($tk === '') {
    $tk = getenv('ADMIN_TOKEN') ?: (Config::get('api.admin_token', '') ?: '');
}

// 各版本探测基址 + 名字映射
$bases = array(
    'v4' => array('base' => 'http://127.0.0.1:3120/api/v4/',            'ext' => '',     'map' => array()),
    'v3' => array('base' => 'http://127.0.0.1:3100/api/v3/',            'ext' => '',     'map' => array('get_carousels' => 'carousels', 'get_articles' => 'articles')),
    'v2' => array('base' => 'http://127.0.0.1:7070/doo/server/api/v2/', 'ext' => '.php', 'map' => array()),
    'v1' => array('base' => 'http://127.0.0.1:7070/doo/server/api/',    'ext' => '.php', 'map' => array()),
);
if (!isset($bases[$ver])) { $ver = 'v2'; }
$b = $bases[$ver];
$u = function ($name, $q = '') use ($b) {
    if (isset($b['map'][$name])) { $name = $b['map'][$name]; }
    return $b['base'] . $name . $b['ext'] . ($q !== '' ? '?' . $q : '');
};

// 各探测端点：只测只读/幂等接口，避免探测产生副作用
$endpoints = array(
    array('name' => '轮播',     'url' => $u('get_carousels'),                   'method' => 'GET'),
    array('name' => '公告',     'url' => $u('announcements'),                   'method' => 'POST', 'json' => true, 'data' => array('action' => 'get_announcements')),
    array('name' => '图片推荐', 'url' => $u('recommend_images'),                'method' => 'GET'),
    array('name' => '文章列表', 'url' => $u('get_articles', 'limit=5'),         'method' => 'GET'),
    array('name' => '后台统计', 'url' => $u('admin_stats'),                     'method' => 'GET'),
    array('name' => '系统监控', 'url' => $u('system_monitor', 'type=overview'), 'method' => 'GET'),
    array('name' => '用户列表', 'url' => $u('admin_users', 'page=1&limit=3'),   'method' => 'GET'),
    array('name' => '轮播管理', 'url' => $u('admin_carousels', 'page=1&limit=3'), 'method' => 'GET'),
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
        'version' => $ver,
        'total_ms' => $total,
        'ok_count' => $okCount,
        'total_count' => count($results),
        'slow' => $slow,
        'interfaces' => $results,
    )
), JSON_UNESCAPED_UNICODE);
