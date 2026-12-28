<?php
/**
 * system_cache.php - 缓存与 API 版本状态管理（管理员）
 *
 * GET  action=status  → Redis 状态/配置/key 列表 + API 版本信息
 * POST action=flush   → 清空全部缓存（doo:* 前缀）
 * POST action=forget  → 按 pattern 前缀清空（pattern 必填）
 *
 * 鉴权：admin_auth.php 统一 Session/Token 双模式
 */
require_once __DIR__ . '/../config/Session.php';
Session::start();
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");
header("Access-Control-Allow-Origin: *");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/admin_auth.php';
checkAdminAuth();

require_once __DIR__ . '/../config/Config.php';
require_once __DIR__ . '/../config/Cache.php';

$method = $_SERVER['REQUEST_METHOD'];
$input = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
$action = isset($_GET['action']) ? trim($_GET['action']) : (isset($input['action']) ? trim($input['action']) : 'status');

try {
    if ($action === 'flush' && $method === 'POST') {
        $n = Cache::flushAll();
        echo json_encode(array('code' => 200, 'message' => '已清空缓存（' . $n . ' 个 key）', 'data' => array('flushed' => $n)), JSON_UNESCAPED_UNICODE);
    } elseif ($action === 'forget' && $method === 'POST') {
        $pattern = trim($input['pattern'] ?? '');
        if ($pattern === '') {
            http_response_code(400);
            echo json_encode(array('code' => 400, 'message' => 'pattern 不能为空'), JSON_UNESCAPED_UNICODE);
        } else {
            Cache::forget($pattern);
            echo json_encode(array('code' => 200, 'message' => '已按前缀清空: ' . $pattern, 'data' => array('pattern' => $pattern)), JSON_UNESCAPED_UNICODE);
        }
    } elseif ($action === 'del_key' && $method === 'POST') {
        // 单个 key 删除：仅允许操作本前缀（doo:）内的 key，防误删
        $key = trim($input['key'] ?? '');
        $prefix = (string)Config::get('redis.prefix', 'doo:');
        if ($key === '' || strpos($key, $prefix) !== 0) {
            http_response_code(400);
            echo json_encode(array('code' => 400, 'message' => 'key 无效（仅支持 ' . $prefix . ' 前缀的缓存 key）'), JSON_UNESCAPED_UNICODE);
        } else {
            $r = Cache::raw();
            $n = ($r !== null) ? $r->del($key) : 0;
            echo json_encode(array('code' => 200, 'message' => '已删除 ' . $n . ' 个 key', 'data' => array('deleted' => $n)), JSON_UNESCAPED_UNICODE);
        }
    } else {
        echo json_encode(array('code' => 200, 'message' => '成功', 'data' => buildStatus()), JSON_UNESCAPED_UNICODE);
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(array('code' => 500, 'message' => '操作失败: ' . $e->getMessage()), JSON_UNESCAPED_UNICODE);
}

/**
 * 组装缓存 + 版本状态
 */
function buildStatus() {
    $info = array(
        'redis' => array(
            'enabled'    => (bool)Config::get('redis.enabled', true),
            'host'       => (string)Config::get('redis.host', '127.0.0.1'),
            'port'       => (int)Config::get('redis.port', 6379),
            'prefix'     => (string)Config::get('redis.prefix', 'doo:'),
            'extension'  => class_exists('Redis'),
            'connected'  => false,
            'server_ver' => '',
            'stats'      => null
        ),
        'api' => array(
            'config_version' => (string)Config::get('api.version', '1.0.0'),
            'routing_mode'   => 'nginx-direct',
            'v2_files'       => array()
        )
    );

    // Redis 可用性 + 服务器版本 + 运行信息 + key 统计
    if (Cache::isAvailable()) {
        $info['redis']['connected'] = true;
        $info['redis']['stats'] = Cache::stats();
        $r = Cache::raw();
        if ($r !== null) {
            try {
                $all = $r->info();
                $info['redis']['server_ver'] = isset($all['redis_version']) ? $all['redis_version'] : '';
                $info['redis']['memory_used'] = isset($all['used_memory_human']) ? $all['used_memory_human'] : '';
                $info['redis']['clients'] = isset($all['connected_clients']) ? (int)$all['connected_clients'] : 0;
                $info['redis']['uptime'] = isset($all['uptime_in_seconds']) ? (int)$all['uptime_in_seconds'] : 0;
                $hits = isset($all['keyspace_hits']) ? (int)$all['keyspace_hits'] : 0;
                $misses = isset($all['keyspace_misses']) ? (int)$all['keyspace_misses'] : 0;
                $total = $hits + $misses;
                $info['redis']['keyspace_hits'] = $hits;
                $info['redis']['keyspace_misses'] = $misses;
                $info['redis']['hit_rate'] = $total > 0 ? round($hits / $total * 100, 1) : 100.0;
            } catch (Exception $e) { /* 忽略 */ }
        }
    }

    // API 路由模式：以真实 Web 服务器为准（nginx 下 .htaccess 不生效，即使文件存在）
    $serverSoft = strtolower($_SERVER['SERVER_SOFTWARE'] ?? '');
    $info['api']['server_software'] = $_SERVER['SERVER_SOFTWARE'] ?? '';
    if (strpos($serverSoft, 'apache') !== false) {
        $info['api']['routing_mode'] = 'apache-htaccess';
    } else {
        // nginx 及其他环境：物理文件直服；.htaccess 是否存在仅供参考
        $info['api']['routing_mode'] = 'nginx-direct';
        $info['api']['htaccess_exists'] = file_exists(__DIR__ . '/.htaccess');
    }

    // v2 接口清单
    $v2Dir = __DIR__ . '/v2';
    if (is_dir($v2Dir)) {
        foreach (glob($v2Dir . '/*.php') as $f) {
            $info['api']['v2_files'][] = basename($f);
        }
        sort($info['api']['v2_files']);
    }

    return $info;
}
