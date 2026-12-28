<?php
/**
 * v2/site_info.php — 站点信息（v2 真实实现）
 *
 * 与 v1 的差异：
 *  - 不在请求路径执行 CREATE TABLE DDL；表缺失/异常时自动降级默认值
 *  - 单次查询 IN (...) + 缓存 300s（key site_info:v2；后台 admin_system_config 保存后清理 site_info:*）
 *  - service_url 按 HTTPS / X-Forwarded-Proto 动态选择协议，并过滤 Host 非法字符
 *  - 返回字段与 v1 兼容（site_name/site_desc/logo_url/api_version/service_url）
 */
require_once __DIR__ . '/../../config/ApiV2.php';
require_once __DIR__ . '/../../config/Cache.php';

ApiV2::boot();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    if (!headers_sent()) header('Allow: GET, OPTIONS');
    ApiV2::fail(405, '不支持的请求方法');
    exit;
}

$settings = Cache::remember('site_info:v2', 300, function () {
    $out = array('site_name' => 'DOO', 'site_desc' => '', 'logo_url' => '');
    try {
        $db = ApiV2::db();
        $stmt = $db->prepare("SELECT skey, svalue FROM api_settings WHERE skey IN ('site_name', 'site_desc', 'logo_url')");
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = (string)$row['skey'];
            if (array_key_exists($key, $out) && $row['svalue'] !== null) {
                $out[$key] = (string)$row['svalue'];
            }
        }
        if ($out['site_name'] === '') $out['site_name'] = 'DOO';
    } catch (Throwable $e) {
        ApiV2::logError('site_info', $e);
    }
    return $out;
});
if (!is_array($settings)) $settings = array('site_name' => 'DOO', 'site_desc' => '', 'logo_url' => '');

$host = isset($_SERVER['HTTP_HOST']) ? (string)$_SERVER['HTTP_HOST'] : '';
$host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', $host);
$isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
    || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
$serviceUrl = $host !== '' ? (($isHttps ? 'https' : 'http') . '://' . $host . '/doo') : '';

ApiV2::respond(array(
    'site_name' => isset($settings['site_name']) ? (string)$settings['site_name'] : 'DOO',
    'site_desc' => isset($settings['site_desc']) ? (string)$settings['site_desc'] : '',
    'logo_url' => isset($settings['logo_url']) ? (string)$settings['logo_url'] : '',
    'api_version' => (string)Config::get('api.version', '1.0.0'),
    'service_url' => $serviceUrl,
), '成功', 200);
