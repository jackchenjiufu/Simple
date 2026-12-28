<?php
/**
 * v2/announcements.php - 公告（v2 真实实现）
 *
 * 读：POST action=get_announcements（兼容 v1 调用方）；也支持 GET 直接获取列表
 * 写：create_announcement / update_announcement / delete_announcement（admin_auth 权限 manage_announcements）
 *
 * 与 v1 的差异：
 *  - 读接口默认返回全部（兼容公告详情页按 id 查找），可选 limit/offset/page/page_size，返回顶层 pagination
 *  - 字段类型归一（id 为 int）；写接口做长度/必填/存在性校验
 *  - 异常不回传内部信息（v1 会带 error 字段）
 *  - 缓存 key announcements:v2:list（TTL 300s），写后 Cache::forget('announcements:*') 同时清理 v1/v2 缓存
 */
require_once __DIR__ . '/../../config/ApiV2.php';
require_once __DIR__ . '/../../config/Cache.php';

ApiV2::boot();

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'POST') {
    if (!headers_sent()) header('Allow: GET, POST, OPTIONS');
    ApiV2::fail(405, '不支持的请求方法');
    exit;
}

$input = ($method === 'POST') ? ApiV2::body() : array();
$action = (isset($_GET['action']) && is_string($_GET['action'])) ? trim($_GET['action']) : '';
if ($action === '' && isset($input['action']) && is_string($input['action'])) $action = trim($input['action']);
if ($action === '') $action = 'get_announcements';

try {
    $db = ApiV2::db();

    // ===== 读取公告列表 =====
    if ($action === 'get_announcements') {
        $all = Cache::remember('announcements:v2:list', 300, function () use ($db) {
            $stmt = $db->prepare("SELECT id, title, content, created_at FROM announcements ORDER BY created_at DESC, id DESC");
            $stmt->execute();
            $rows = array();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $rows[] = array(
                    'id' => (int)$r['id'],
                    'title' => (string)$r['title'],
                    'content' => (string)$r['content'],
                    'created_at' => (string)$r['created_at'],
                );
            }
            return $rows;
        });
        if (!is_array($all)) $all = array();

        $paging = ApiV2::parsePaging($_GET, 0, 100);
        $limit = $paging['limit'];
        $offset = $paging['offset'];
        $total = count($all);
        if ($limit > 0) {
            $items = array_slice($all, $offset, $limit);
        } elseif ($offset > 0) {
            $items = array_slice($all, $offset);
        } else {
            $items = $all;
        }
        $pagination = ApiV2::pagination($total, $limit, $offset);

        ApiV2::respond($items, '获取成功', 200, $pagination);
        exit;
    }

    // ===== 写操作：仅 POST + 管理员鉴权 =====
    if ($method !== 'POST') {
        if (!headers_sent()) header('Allow: POST, OPTIONS');
        ApiV2::fail(405, '写操作仅支持 POST');
        exit;
    }
    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }
    require_once dirname(__DIR__) . '/admin_auth.php';
    checkAdminAuth('manage_announcements');

    if ($action === 'create_announcement') {
        $title = (isset($input['title']) && is_string($input['title'])) ? trim($input['title']) : '';
        $content = (isset($input['content']) && is_string($input['content'])) ? trim($input['content']) : '';
        if ($title === '' || $content === '') {
            ApiV2::fail(400, '标题和内容不能为空');
            exit;
        }
        if (mb_strlen($title) > 255) {
            ApiV2::fail(400, '标题过长（最多 255 字）');
            exit;
        }
        if (mb_strlen($content) > 60000) {
            ApiV2::fail(400, '内容过长');
            exit;
        }
        $stmt = $db->prepare("INSERT INTO announcements (title, content, created_at) VALUES (?, ?, NOW())");
        $stmt->execute(array($title, $content));
        $newId = (int)$db->lastInsertId();
        Cache::forget('announcements:*');
        ApiV2::respond(array('id' => $newId, 'title' => $title, 'content' => $content), '创建成功', 201);
        exit;
    }

    if ($action === 'update_announcement') {
        $id = ApiV2::intParam($input, 'id', 0);
        $title = (isset($input['title']) && is_string($input['title'])) ? trim($input['title']) : '';
        $content = (isset($input['content']) && is_string($input['content'])) ? trim($input['content']) : '';
        if ($id <= 0 || $title === '' || $content === '') {
            ApiV2::fail(400, '标题和内容不能为空');
            exit;
        }
        if (mb_strlen($title) > 255) {
            ApiV2::fail(400, '标题过长（最多 255 字）');
            exit;
        }
        if (mb_strlen($content) > 60000) {
            ApiV2::fail(400, '内容过长');
            exit;
        }
        $exists = $db->prepare("SELECT id FROM announcements WHERE id = ? LIMIT 1");
        $exists->execute(array($id));
        if (!$exists->fetch(PDO::FETCH_ASSOC)) {
            ApiV2::fail(404, '公告不存在');
            exit;
        }
        $stmt = $db->prepare("UPDATE announcements SET title = ?, content = ? WHERE id = ?");
        $stmt->execute(array($title, $content, $id));
        Cache::forget('announcements:*');
        ApiV2::respond(array('id' => $id, 'title' => $title, 'content' => $content), '更新成功', 200);
        exit;
    }

    if ($action === 'delete_announcement') {
        $id = ApiV2::intParam($input, 'id', 0);
        if ($id <= 0) {
            ApiV2::fail(400, 'ID不能为空');
            exit;
        }
        $stmt = $db->prepare("DELETE FROM announcements WHERE id = ?");
        $stmt->execute(array($id));
        Cache::forget('announcements:*');
        ApiV2::respond(array('id' => $id, 'deleted' => $stmt->rowCount() > 0), '删除成功', 200);
        exit;
    }

    ApiV2::fail(400, '无效的操作');
} catch (Throwable $e) {
    ApiV2::logError('announcements', $e);
    ApiV2::fail(500, '操作失败');
}
