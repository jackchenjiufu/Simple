<?php
/**
 * content_collections.php - 内容收藏（v1 新接口，新表 content_collections）
 *
 * GET  ?page=&page_size=     我的收藏列表（按收藏时间倒序）
 * POST { content_id }        收藏 toggle
 * 依据：OpenAPI 定稿 v1.0.0 / PRD v1.0 §5.3
 *
 * - 需登录（Authorization: Bearer，其次 Session）
 * - 旧图片收藏（collections / get_collections.php / add_collection.php）不动
 * - 列表条目字段同 ContentItem（复用 source_name_helper.php 的 contentFormatItem），另加 collected_at
 */

require_once __DIR__ . '/cors_headers.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/source_name_helper.php';

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit();
}

/** 解析当前登录用户（Bearer 优先，其次 Session） */
function collectionsAuthUser($db) {
    $auth = '';
    if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $auth = $_SERVER['HTTP_AUTHORIZATION'];
    } elseif (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (isset($headers['Authorization'])) $auth = $headers['Authorization'];
    }
    if (preg_match('/Bearer\s+(\S+)/i', (string)$auth, $m)) {
        $stmt = $db->prepare("SELECT id FROM users WHERE auth_token = ? UNION ALL SELECT user_id AS id FROM user_tokens WHERE token = ? LIMIT 1");
        $stmt->execute(array($m[1], $m[1]));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) return (int)$row['id'];
    }
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
        @session_start();
    }
    return !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
}

function collectionsRespond($code, $message, $data = null) {
    http_response_code($code);
    echo json_encode(array('code' => $code, 'message' => $message, 'data' => $data), JSON_UNESCAPED_UNICODE);
    exit();
}

try {
    $db = (new Database())->getConnection();
} catch (Exception $e) {
    collectionsRespond(500, "服务器繁忙，请稍后再试");
}

$uid = collectionsAuthUser($db);
if ($uid <= 0) {
    collectionsRespond(401, "未登录");
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';

if ($method === 'GET') {
    $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
    $pageSize = isset($_GET['page_size']) ? (int)$_GET['page_size'] : 20;
    if ($pageSize < 1) $pageSize = 20;
    if ($pageSize > 50) $pageSize = 50;
    $offset = ($page - 1) * $pageSize;

    $countStmt = $db->prepare("SELECT COUNT(*) FROM content_collections cc INNER JOIN content c ON c.id = cc.content_id AND c.status = 'published' WHERE cc.user_id = ?");
    $countStmt->execute(array($uid));
    $total = (int)$countStmt->fetchColumn();

    $sql = "SELECT c.*, u.username AS author, cc.created_at AS collected_at
            FROM content_collections cc
            INNER JOIN content c ON c.id = cc.content_id AND c.status = 'published'
            LEFT JOIN users u ON u.id = c.user_id
            WHERE cc.user_id = ?
            ORDER BY cc.created_at DESC, cc.id DESC
            LIMIT ? OFFSET ?";
    $stmt = $db->prepare($sql);
    $stmt->bindValue(1, $uid, PDO::PARAM_INT);
    $stmt->bindValue(2, $pageSize, PDO::PARAM_INT);
    $stmt->bindValue(3, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $list = array();
    foreach ($rows as $row) {
        $item = contentFormatItem($row, $db);
        $list[] = $item;
    }

    collectionsRespond(200, "获取成功", array(
        'list'      => $list,
        'total'     => $total,
        'page'      => $page,
        'page_size' => $pageSize,
        'has_more'  => ($offset + $pageSize) < $total,
    ));
}

if ($method === 'POST') {
    $input = json_decode(file_get_contents("php://input"), true);
    if (!is_array($input)) $input = array();
    $contentId = isset($input['content_id']) ? (int)$input['content_id'] : 0;

    if ($contentId <= 0) {
        collectionsRespond(400, "缺少 content_id");
    }

    $stmt = $db->prepare("SELECT id FROM content WHERE id = ? AND status = 'published' LIMIT 1");
    $stmt->execute(array($contentId));
    if (!$stmt->fetchColumn()) {
        collectionsRespond(404, "内容不存在或未发布");
    }

    $stmt = $db->prepare("SELECT id FROM content_collections WHERE user_id = ? AND content_id = ? LIMIT 1");
    $stmt->execute(array($uid, $contentId));
    $existing = $stmt->fetchColumn();

    if ($existing) {
        $del = $db->prepare("DELETE FROM content_collections WHERE id = ?");
        $del->execute(array((int)$existing));
        $collected = false;
        $message = "已取消收藏";
    } else {
        try {
            $ins = $db->prepare("INSERT INTO content_collections (user_id, content_id) VALUES (?, ?)");
            $ins->execute(array($uid, $contentId));
        } catch (PDOException $e) {
            // 并发下唯一键冲突视为已收藏（幂等）
            if ($e->getCode() !== '23000') {
                collectionsRespond(500, "操作失败，请稍后再试");
            }
        }
        $collected = true;
        $message = "已收藏";
    }

    $cntStmt = $db->prepare("SELECT COUNT(*) FROM content_collections WHERE content_id = ?");
    $cntStmt->execute(array($contentId));
    $collectCount = (int)$cntStmt->fetchColumn();

    collectionsRespond(200, $message, array(
        'collected'     => $collected,
        'collect_count' => $collectCount,
    ));
}

collectionsRespond(405, "方法不允许");
