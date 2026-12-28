<?php
/**
 * API 管理 - 列出所有已注册路由
 */
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/../config/Session.php';
Session::start();
require_once __DIR__ . '/admin_auth.php';
checkAdminAuth();

// 读取 index.php 路由表
$indexFile = __DIR__ . '/index.php';
$content = file_get_contents($indexFile);

// 提取文件路由列表
preg_match_all("/case '([a-z_]+)'/", $content, $fileMatches);
$allRoutes = array_unique($fileMatches[1]);

// v2 目录已创建的转发文件
$v2Dir = __DIR__ . '/v2';
$v2Files = array();
if (is_dir($v2Dir)) {
    foreach (glob($v2Dir . '/*.php') as $f) $v2Files[] = basename($f);
}

// 当前 API 版本（api_settings.api_version 或 Config）
$apiVersion = 'v1';
try {
    require_once __DIR__ . '/../config/Database.php';
    $db = (new Database())->getConnection();
    $st = $db->prepare("SELECT svalue FROM api_settings WHERE skey = 'api_version'");
    $st->execute();
    $v = $st->fetchColumn();
    if ($v) $apiVersion = $v;
} catch (Exception $e) { /* 忽略，默认 v1 */ }

$restfulCases = ['auth', 'users', 'content', 'carousels'];

// API 完整信息：分组 -> [name => desc]
$apiDocs = [
    '🔐 认证' => [
        'login' => '用户登录（POST）',
        'register' => '用户注册（POST）',
        'forgot_password' => '忘记密码-发送重置邮件（POST）',
        'reset_password' => '重置密码（POST）',
        'change_password' => '修改密码（POST）',
        'delete_account' => '注销账号（DELETE）',
        'admin_login' => '管理员登录（POST）',
        'admin_logout' => '管理员登出（POST）',
    ],
    '👤 用户' => [
        'get_users' => '用户列表（GET）',
        'update_user' => '更新用户信息（PUT）',
        'user_level' => '用户等级管理（GET/PUT）',
        'update_user_level' => '更新用户等级（PUT）',
    ],
    '📄 内容' => [
        'content' => '内容 CRUD（GET/POST/PUT/DELETE）',
        'feed' => '内容 Feed 流（GET）',
        'feedback' => '提交/查询反馈（GET/POST）',
        'get_articles' => '文章列表（GET）',
        'get_user_articles' => '用户文章列表（GET）',
        'simple_articles' => '简化文章列表（GET）',
        'upload_article' => '发布文章（POST）',
        'delete_article' => '删除文章（DELETE）',
    ],
    '⭐ 收藏' => [
        'get_collections' => '收藏列表（GET）',
        'add_collection' => '添加收藏（POST）',
    ],
    '🖼 轮播公告' => [
        'get_carousels' => '轮播图列表（GET）',
        'announcements' => '公告 CRUD（GET/POST）',
    ],
    '📁 文件' => [
        'upload' => '通用文件上传（POST）',
        'upload_image' => '图片上传（POST）',
        'files' => '文件列表/删除（GET/DELETE）',
        'files_preview' => '文件预览（GET）',
        'files_upload' => '文件上传（POST）',
        'get_images' => '图片列表（GET）',
        'import_images' => '批量导入图片（POST）',
        'download_proxy' => '下载代理（GET）',
        'upload_version' => '上传版本包（POST）',
        'delete_version' => '删除版本（DELETE）',
        'get_versions' => '版本列表（GET）',
    ],
    '⏱ 加班' => [
        'overtime' => '加班记录 CRUD（GET/POST/PUT/DELETE）',
    ],
    '🕷 爬虫' => [
        'crawl_douyin_hotsearch' => '抖音热榜爬虫（GET）',
        'crawl_hotsearch' => '热搜爬虫（GET）',
        'crawl_images' => 'Picsum 随机图爬虫（GET）',
    ],
    '⚙️ 系统' => [
        'deploy' => '远程部署（POST）',
        'ai_proxy' => 'AI 聊天代理/配置管理（POST）',
        'system_monitor' => '服务器/数据库/API 监控（GET）',
        'check_update' => 'App 版本更新检查（GET/POST）',
        'check_database' => '数据库连接检查（GET）',
        'check_app_data' => 'App 数据检查（GET）',
        'check_admin' => '管理员状态检查（GET）',
        'check_admin_setup' => '管理员设置检查（GET）',
        'check_users_table' => '用户表检查（GET）',
        'check_created_at_format' => '创建时间格式检查（GET）',
        'test_connection' => '连接测试（GET）',
        'test_articles' => '文章测试（GET）',
        'test_content_system' => '内容系统测试（GET）',
        'init_database' => '初始化数据库（GET）',
        'init_images_table' => '初始化图片表（GET）',
        'reset_admin' => '重置管理员账号（GET）',
        'setup_admin_role' => '设置管理员角色（GET）',
        'create_content_table' => '创建内容表（GET）',
        'create_logs_table' => '创建日志表（GET）',
        'update_users_created_at' => '批量更新用户创建时间（GET）',
    ],
    '🛠 管理后台' => [
        'admin_users' => '用户管理（GET/POST/PUT/DELETE）',
        'admin_content' => '内容管理（GET/POST/PUT/DELETE）',
        'admin_carousels' => '轮播管理（GET/POST/PUT/DELETE）',
        'admin_follows' => '关注管理（GET/DELETE）',
        'admin_messages' => '私信管理（GET/DELETE）',
        'admin_stats' => '数据统计（GET）',
        'admin_logs' => '操作日志（GET）',
        'admin_articles' => '文章管理（GET/PUT/DELETE）',
        'admin_feedback' => '反馈管理（GET/PUT/DELETE）',
        'admin_permissions' => '权限管理（GET/POST/PUT/DELETE）',
        'admin_overtime' => '加班管理（GET/POST/PUT/DELETE）',
        'admin_apis' => 'API 列表查询（GET）',
    ],
    '🔧 运维' => [
        'migrate_feedback' => '反馈表结构迁移（GET）',
        'wgt_manager' => 'WGT 热更新包管理（GET/POST/DELETE）',
    ],
];

// RESTful 路由
$restfulDocs = [
    'auth' => ['desc' => '认证 RESTful 路由（login/register/logout）', 'methods' => ['POST']],
    'users' => ['desc' => '用户 RESTful 路由（列表/详情/更新）', 'methods' => ['GET', 'PUT']],
    'content' => ['desc' => '内容 RESTful 路由（列表/详情/创建/更新/删除）', 'methods' => ['GET', 'POST', 'PUT', 'DELETE']],
    'carousels' => ['desc' => '轮播图 RESTful 路由（列表）', 'methods' => ['GET']],
];

$result = [];
foreach ($apiDocs as $groupName => $apis) {
    $items = [];
    foreach ($apis as $name => $desc) {
        $isRESTful = in_array($name, $restfulCases);
        $exists = in_array($name, $allRoutes) || $isRESTful;

        if ($isRESTful && isset($restfulDocs[$name])) {
            $methods = $restfulDocs[$name]['methods'];
        } else {
            // 从 desc 末尾提取 HTTP 方法
            preg_match_all('/\b(GET|POST|PUT|DELETE)\b/', $desc, $m);
            $methods = !empty($m[0]) ? array_values(array_unique($m[0])) : ['GET'];
        }

        $items[] = [
            'name' => $name,
            'path' => $isRESTful ? "/api/{$name}/..." : "/api/{$name}.php",
            'methods' => $methods,
            'desc' => $desc,
            'exists' => $exists,
            'v2' => in_array($name . '.php', $v2Files) || file_exists($v2Dir . '/' . $name . '.php')
        ];
    }
    $result[] = ['group' => $groupName, 'count' => count($items), 'items' => $items];
}

echo json_encode([
    'code' => 200,
    'data' => $result,
    'total' => count($allRoutes) + count($restfulCases),
    'api_version' => $apiVersion,
    'v2_count' => count($v2Files)
], JSON_UNESCAPED_UNICODE);
