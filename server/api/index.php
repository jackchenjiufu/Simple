<?php
/**
 * Simple Server — 统一 API 入口
 *
 * 所有 /api/* 请求通过 .htaccess rewrite 进入此文件。
 * 中间件链（CORS → 日志 → 错误）统一处理，然后路由到具体处理器。
 *
 * 路由策略:
 *   - RESTful 路由（auth/login, users/1, content）→ 内置 Service 处理器
 *   - 传统文件路由（login.php, follow.php）→ 内部 require 原文件
 */
// 安全启动会话（避免被 require 的子文件重复触发 E_NOTICE）
if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/../config/Session.php';
    Session::start();
}

// === 引导：加载核心组件 ===
require_once __DIR__ . '/../config/Config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../middleware/CorsMiddleware.php';
require_once __DIR__ . '/../middleware/LogMiddleware.php';
require_once __DIR__ . '/../middleware/ErrorMiddleware.php';
require_once __DIR__ . '/../middleware/AuthMiddleware.php';
require_once __DIR__ . '/../config/TokenAuth.php';
require_once __DIR__ . '/../services/UserService.php';
require_once __DIR__ . '/../services/ContentService.php';

// === 数据库与服务 ===
$database = new Database();
$db = $database->getConnection();
$userService = new UserService($db);
$contentService = new ContentService($db);

// === 构建中间件链: CORS → 日志 → 错误 ===
$corsMiddleware = new CorsMiddleware($db);
$logMiddleware = new LogMiddleware($db);
$errorMiddleware = new ErrorMiddleware($db);
$corsMiddleware->setNext($logMiddleware)->setNext($errorMiddleware);

// === 获取请求数据（延迟读取，避免消耗 php://input 导致下游文件路由读不到）===
$requestMethod = $_SERVER['REQUEST_METHOD'];
$requestUri = $_SERVER['REQUEST_URI'];

// 初始化为空数组，不在此处读取 php://input
// 下游 RESTful 处理器在需要时自行读取，文件路由也各自读取
$requestData = [];

// === 运行中间件链（OPTIONS 预检在 CORS 中间件中处理并 exit）===
$corsMiddleware->handle($requestData);

// === Bearer Token 认证（App 端 Authorization 头 → auth_token）===
// 使「Token 认证」真正生效：持有有效 auth_token 的请求即使无 session cookie，也能识别用户。
// session 已存在时不做覆盖；token 无效时静默忽略，由各接口自行判断登录态。
resolveBearerAuth($db);

// === 解析路由 ===
// .htaccess 传入 __route 参数，如 ?__route=login.php&id=1
// 也支持 RESTful URL: /api/auth/login, /api/users/1, /api/content
$route = $_GET['__route'] ?? '';

if (empty($route)) {
    // 尝试从 URI 直接解析（RESTful 风格）
    $path = parse_url($requestUri, PHP_URL_PATH);
    // 移除 /api/ 前缀以及项目路径前缀
    $path = preg_replace('#^.*/api/#', '', $path);
    $route = $path;
}

unset($_GET['__route']); // 清理内部参数，避免干扰下游

// routes(): ['login', 'register', 'content', 'users/1', 'auth/login']
$route = preg_replace('/\.php$/', '', trim($route, '/'));
$segments = explode('/', $route);

// === API 版本解析 ===
// URL 路径版本：/api/v2/login.php → __route=v2/login.php → segments[0]='v2'
$apiVersion = 1;
if (isset($segments[0]) && preg_match('/^v(\d+)$/', $segments[0], $m)) {
    $apiVersion = (int)$m[1];
    array_shift($segments);
}

$resource = $segments[0] ?? '';
$resourceId = $segments[1] ?? null;

// === 版本响应头（中间件链已构建、任何业务输出之前）===
header('X-API-Version: v' . $apiVersion);

// === 资源名白名单校验（只允许字母/数字/下划线，防路径穿越与畸形路由）===
if ($resource !== '' && !preg_match('/^[A-Za-z0-9_]+$/', $resource)) {
    http_response_code(404);
    echo json_encode(['code' => 404, 'message' => '资源不存在: ' . $resource], JSON_UNESCAPED_UNICODE);
    exit;
}

// === 路由分发 ===
try {
// API 版本 >= 2 且 v2/<resource>.php 存在时，优先加载 v2 真实实现（对所有资源生效，
// 包括下方 switch 里的 RESTful 路由与文件路由）；没有 v2 文件的接口继续走 v1 fallback。
$v2File = ($apiVersion >= 2 && $resource !== '') ? __DIR__ . '/v2/' . $resource . '.php' : '';
if ($v2File !== '' && is_file($v2File)) {
    require $v2File;
} else {
switch ($resource) {
    // ── RESTful 路由（已有 Service 层的核心模块）──
    case 'auth':
        handleAuth($requestMethod, $resourceId, $requestData);
        break;
    case 'users':
        handleUsers($requestMethod, $resourceId, $requestData);
        break;
    case 'content':
        handleContent($requestMethod, $resourceId, $requestData);
        break;
    case 'carousels':
        handleCarousels($requestMethod, $resourceId, $requestData);
        break;

    // ── 传统 .php 文件路由（内部 require，中间件已就绪）──
    case 'login':
    case 'register':
    case 'forgot_password':
    case 'reset_password':
    case 'change_password':
    case 'delete_account':
    case 'get_users':
    case 'update_user':
    case 'user_level':
    case 'update_user_level':
    case 'get_collections':
    case 'add_collection':
    case 'get_carousels':
    case 'feed':
    case 'feedback':
    case 'announcements':
    case 'upload':
    case 'upload_image':
    case 'files':
    case 'files_preview':
    case 'files_upload':
    case 'get_images':
    case 'import_images':
    case 'download_proxy':
    case 'overtime':
    case 'deploy':
    case 'ai_proxy':
    case 'cors_headers':
    case 'system_monitor':
    case 'check_update':
    case 'check_database':
    case 'check_app_data':
    case 'check_admin':
    case 'check_admin_setup':
    case 'check_users_table':
    case 'check_created_at_format':
    case 'test_connection':
    case 'test_articles':
    case 'test_content_system':
    case 'init_database':
    case 'init_images_table':
    case 'reset_admin':
    case 'setup_admin_role':
    case 'create_content_table':
    case 'create_logs_table':
    case 'get_articles':
    case 'get_user_articles':
    case 'get_versions':
    case 'simple_articles':
    case 'upload_article':
    case 'upload_version':
    case 'delete_article':
    case 'delete_version':
    case 'update_users_created_at':
    case 'crawl_douyin_hotsearch':
    case 'crawl_hotsearch':
    case 'crawl_images':
    case 'logout':
    case 'admin_login':
    case 'admin_logout':
    case 'admin_users':
    case 'admin_content':
    case 'admin_carousels':
    case 'admin_follows':
    case 'admin_messages':
    case 'admin_stats':
    case 'admin_logs':
    case 'admin_articles':
    case 'admin_feedback':
    case 'admin_permissions':
    case 'admin_overtime':
    case 'admin_apis':
    case 'migrate_feedback':
    case 'wgt_manager':
    case 'online_count':
    case 'save_file':
    case 'upload_file':
    case 'upload_hotupdate':
    case 'update_version':
    case 'admin_my_permissions':
    case 'splash_config':
    case 'article_authors':
    case 'admin_comments':
    case 'heartbeat':
    case 'user_growth':
    case 'public_roles':
    case 'comments':
    case 'report':
    case 'admin_reports':
    case 'messages':
    case 'auto_reply_feedback':
    case 'crawl_hackernews_hotsearch':
    case 'crawl_intl_news':
    case 'crawl_rednote_hotsearch':
    case 'crawl_toutiao_hotsearch':
    case 'crawl_zhihu_hotsearch':
    case 'admin_v2api':
    case 'api_version':
    case 'admin_api_version':
    case 'system_cache':
        $file = __DIR__ . '/' . $resource . '.php';
        // v2 优先已在 switch 之前统一处理（见上方 $v2File），此处为 v1 fallback
        if (file_exists($file)) {
            require $file;
        } else {
            http_response_code(404);
            echo json_encode(['code' => 404, 'message' => '接口文件不存在'], JSON_UNESCAPED_UNICODE);
        }
        break;

    default:
        // ── 透明分发：任何未显式路由的 *.php 接口，按文件存在直接 require ──
        // 消除「switch 白名单漏收 → 404」的隐患：
        // 只要 api/x.php 在磁盘上，就透明放行（v2 优先已在 switch 之前统一处理）。
        // 这使 nginx 重写进本引擎后，所有现存/新增接口都不会被 default 吞掉。
        $file = __DIR__ . '/' . $resource . '.php';
        if (is_file($file)) {
            require $file;
        } else {
            http_response_code(404);
            echo json_encode([
                'code' => 404,
                'message' => '资源不存在: ' . $resource
            ], JSON_UNESCAPED_UNICODE);
        }
        break;
}
}
} catch (Throwable $e) {
    // 统一兜底：处理器内未捕获的异常/错误 → JSON 500（细节仅在调试模式暴露）
    http_response_code(500);
    $resp500 = ['code' => 500, 'message' => '服务器内部错误'];
    if (Config::get('api.debug', false)) {
        $resp500['error'] = ['type' => get_class($e), 'message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()];
    }
    echo json_encode($resp500, JSON_UNESCAPED_UNICODE);
}

// ══════════════════════════════════════════
// 处理器函数（直接调用 Service 层，不走旧文件）
// ══════════════════════════════════════════

/**
 * 读取 JSON 请求体（延迟读取，避免与文件路由争抢 php://input）
 */
function readJsonBody() {
    $raw = file_get_contents('php://input');
    return json_decode($raw, true) ?: [];
}

/**
 * 认证处理: auth/login, auth/register, auth/logout
 */
function handleAuth($method, $id, $data = null) {
    global $userService;
    if ($data === null) $data = readJsonBody();

    switch ($id) {
        case 'login':
            if ($method !== 'POST') { methodNotAllowed(); return; }
            $username = $data['username'] ?? '';
            $password = $data['password'] ?? '';
            if (empty($username) || empty($password)) {
                http_response_code(400);
                echo json_encode(['code' => 400, 'message' => '用户名和密码不能为空'], JSON_UNESCAPED_UNICODE);
                return;
            }
            $user = $userService->login($username, $password);
            if ($user) {
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['nickname'] = $user['nickname'];
                $_SESSION['token'] = bin2hex(random_bytes(32));
                http_response_code(200);
                echo json_encode([
                    'code' => 200,
                    'message' => '登录成功',
                    'data' => ['user' => $user, 'token' => $_SESSION['token']]
                ], JSON_UNESCAPED_UNICODE);
            } else {
                http_response_code(401);
                echo json_encode(['code' => 401, 'message' => '用户名或密码错误'], JSON_UNESCAPED_UNICODE);
            }
            break;

        case 'register':
            if ($method !== 'POST') { methodNotAllowed(); return; }
            $username = $data['username'] ?? '';
            $password = $data['password'] ?? '';
            $nickname = $data['nickname'] ?? null;
            if (empty($username) || empty($password)) {
                http_response_code(400);
                echo json_encode(['code' => 400, 'message' => '用户名和密码不能为空'], JSON_UNESCAPED_UNICODE);
                return;
            }
            $user = $userService->register($username, $password, $nickname);
            if ($user) {
                http_response_code(201);
                echo json_encode(['code' => 201, 'message' => '注册成功', 'data' => $user], JSON_UNESCAPED_UNICODE);
            } else {
                http_response_code(400);
                echo json_encode(['code' => 400, 'message' => '用户名已存在'], JSON_UNESCAPED_UNICODE);
            }
            break;

        case 'logout':
            if ($method !== 'POST') { methodNotAllowed(); return; }
            // 带 Bearer token 时一并作废该 token（清 Redis 缓存 + 置空 users.auth_token）
            $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
            if ($authHeader !== '' && stripos($authHeader, 'Bearer ') === 0) {
                $tk = trim(substr($authHeader, 7));
                if ($tk !== '') {
                    try {
                        $dbOut = (new Database())->getConnection();
                        TokenAuth::revokeToken($dbOut, $tk);
                    } catch (Throwable $e) {
                        TokenAuth::forgetToken($tk);
                    }
                }
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_destroy();
            }
            http_response_code(200);
            echo json_encode(['code' => 200, 'message' => '登出成功'], JSON_UNESCAPED_UNICODE);
            break;

        default:
            http_response_code(404);
            echo json_encode(['code' => 404, 'message' => '认证资源不存在'], JSON_UNESCAPED_UNICODE);
            break;
    }
}

/**
 * 用户处理: GET users (列表), GET users/1 (详情), PUT users/1 (更新)
 */
function handleUsers($method, $id, $data = null) {
    global $userService;
    if ($data === null) $data = readJsonBody();
    // 兼容 /api/users.php?id=1 风格
    if (!$id && isset($_GET['id'])) $id = (int)$_GET['id'];

    switch ($method) {
        case 'GET':
            if ($id) {
                $user = $userService->getUserInfo($id);
                if ($user) {
                    http_response_code(200);
                    echo json_encode(['code' => 200, 'message' => '获取成功', 'data' => $user], JSON_UNESCAPED_UNICODE);
                } else {
                    http_response_code(404);
                    echo json_encode(['code' => 404, 'message' => '用户不存在'], JSON_UNESCAPED_UNICODE);
                }
            } else {
                $page = (int)($_GET['page'] ?? 1);
                $pageSize = (int)($_GET['pageSize'] ?? 10);
                $result = $userService->getUserList($page, $pageSize);
                http_response_code(200);
                echo json_encode(['code' => 200, 'message' => '获取成功', 'data' => $result], JSON_UNESCAPED_UNICODE);
            }
            break;

        case 'PUT':
            if (!$id) {
                http_response_code(400);
                echo json_encode(['code' => 400, 'message' => '缺少用户ID'], JSON_UNESCAPED_UNICODE);
                return;
            }
            $userId = $_SESSION['user_id'] ?? null;
            if (!$userId) { unauthorized(); return; }
            if ((int)$userId !== (int)$id) {
                http_response_code(403);
                echo json_encode(['code' => 403, 'message' => '无权修改其他用户信息'], JSON_UNESCAPED_UNICODE);
                return;
            }
            $success = $userService->updateUserInfo($id, $data);
            http_response_code($success ? 200 : 400);
            echo json_encode([
                'code' => $success ? 200 : 400,
                'message' => $success ? '更新成功' : '更新失败'
            ], JSON_UNESCAPED_UNICODE);
            break;

        default:
            methodNotAllowed();
            break;
    }
}

/**
 * 内容处理: GET content (列表/详情), POST (创建), PUT (更新), DELETE (删除)
 */
function handleContent($method, $id, $data = null) {
    global $contentService;
    if ($data === null) $data = readJsonBody();
    // 兼容 /api/content.php?id=1 风格
    if (!$id && isset($_GET['id'])) $id = (int)$_GET['id'];

    switch ($method) {
        case 'GET':
            if ($id) {
                $content = $contentService->getContentDetail($id);
                if ($content) {
                    http_response_code(200);
                    echo json_encode(['code' => 200, 'message' => '获取成功', 'data' => $content], JSON_UNESCAPED_UNICODE);
                } else {
                    http_response_code(404);
                    echo json_encode(['code' => 404, 'message' => '内容不存在'], JSON_UNESCAPED_UNICODE);
                }
            } else {
                $filters = [];
                if (isset($_GET['type'])) $filters['type'] = $_GET['type'];
                if (isset($_GET['category'])) $filters['category'] = $_GET['category'];
                if (isset($_GET['status'])) $filters['status'] = $_GET['status'];
                $page = (int)($_GET['page'] ?? 1);
                $pageSize = (int)($_GET['pageSize'] ?? 10);
                $result = $contentService->getContentList($filters, $page, $pageSize);
                http_response_code(200);
                echo json_encode(['code' => 200, 'message' => '获取成功', 'data' => $result], JSON_UNESCAPED_UNICODE);
            }
            break;

        case 'POST':
            $userId = $_SESSION['user_id'] ?? null;
            if (!$userId) { unauthorized(); return; }
            if (empty($data['title'])) {
                http_response_code(400);
                echo json_encode(['code' => 400, 'message' => '标题不能为空'], JSON_UNESCAPED_UNICODE);
                return;
            }
            $content = $contentService->createContent($data, $userId);
            http_response_code($content ? 201 : 400);
            echo json_encode([
                'code' => $content ? 201 : 400,
                'message' => $content ? '创建成功' : '创建失败',
                'data' => $content
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'PUT':
            if (!$id) {
                http_response_code(400);
                echo json_encode(['code' => 400, 'message' => '缺少内容ID'], JSON_UNESCAPED_UNICODE);
                return;
            }
            $userId = $_SESSION['user_id'] ?? null;
            if (!$userId) { unauthorized(); return; }
            $success = $contentService->updateContent($id, $data, $userId);
            http_response_code($success ? 200 : 400);
            echo json_encode([
                'code' => $success ? 200 : 400,
                'message' => $success ? '更新成功' : '更新失败'
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'DELETE':
            if (!$id) {
                http_response_code(400);
                echo json_encode(['code' => 400, 'message' => '缺少内容ID'], JSON_UNESCAPED_UNICODE);
                return;
            }
            $userId = $_SESSION['user_id'] ?? null;
            if (!$userId) { unauthorized(); return; }
            $success = $contentService->deleteContent($id, $userId);
            http_response_code($success ? 200 : 400);
            echo json_encode([
                'code' => $success ? 200 : 400,
                'message' => $success ? '删除成功' : '删除失败'
            ], JSON_UNESCAPED_UNICODE);
            break;

        default:
            methodNotAllowed();
            break;
    }
}

/**
 * 轮播图处理
 */
function handleCarousels($method, $id, $data) {
    global $contentService;

    if ($method === 'GET') {
        $limit = (int)($_GET['limit'] ?? 5);
        $carousels = $contentService->getCarousels($limit);
        http_response_code(200);
        echo json_encode(['code' => 200, 'message' => '获取成功', 'data' => $carousels], JSON_UNESCAPED_UNICODE);
    } else {
        methodNotAllowed();
    }
}

// === 辅助函数 ===
function methodNotAllowed() {
    http_response_code(405);
    echo json_encode(['code' => 405, 'message' => '不支持的请求方法'], JSON_UNESCAPED_UNICODE);
}

/**
 * 从 Authorization: Bearer <token> 解析用户并同步到 session
 * @param PDO $db 数据库连接
 */
function resolveBearerAuth($db) {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if ($auth === '' || stripos($auth, 'Bearer ') !== 0) return;
    $token = trim(substr($auth, 7));
    if ($token === '' || strlen($token) < 32 || !ctype_xdigit($token)) return;
    // token → 用户走 TokenAuth（Redis 缓存优先，未命中/Redis 不可用查库）
    $u = TokenAuth::findUserByToken($db, $token);
    if ($u && !isset($_SESSION['user_id'])) {
        $_SESSION['user_id'] = (int)$u['id'];
        $_SESSION['username'] = isset($u['username']) ? $u['username'] : '';
    }
}
function unauthorized() {
    http_response_code(401);
    echo json_encode(['code' => 401, 'message' => '未授权访问'], JSON_UNESCAPED_UNICODE);
}
