<?php
/**
 * notifications.php — 通知中心（OpenAPI v1.0.0）
 *
 * GET  ?page=&page_size=&type=all|comment|like|follow|system
 *      → data {list, total, page, page_size, has_more, unread_count}
 *      notifications 表（comment/like/follow）+ announcements（is_active=1，type=system，source=announcement，is_read=1）合并，
 *      按 created_at DESC 排序分页；unread_count 只统计 notifications 未读（公告不计未读）。
 * POST {action: read(ids int[] 1-100) | read_all} → data {unread_count}
 *
 * 鉴权：Authorization: Bearer <token>（或 Session），未登录 401。
 */

require_once __DIR__ . '/cors_headers.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/notification_helper.php';

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(200); exit; }

$db = (new Database())->getConnection();
$uid = apiAuthUser($db);
if ($uid <= 0) {
    http_response_code(401);
    echo json_encode(array("message" => "请先登录", "code" => 401), JSON_UNESCAPED_UNICODE);
    exit;
}

function notifUnreadCount($db, $uid) {
    $st = $db->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
    $st->execute(array($uid));
    return (int)$st->fetchColumn();
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $type = isset($_GET['type']) && $_GET['type'] !== '' ? $_GET['type'] : 'all';
    if (!in_array($type, array('all', 'comment', 'like', 'follow', 'system'), true)) {
        http_response_code(400);
        echo json_encode(array("message" => "type 参数无效", "code" => 400), JSON_UNESCAPED_UNICODE);
        exit;
    }
    $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
    $pageSize = isset($_GET['page_size']) && $_GET['page_size'] !== '' ? (int)$_GET['page_size'] : 20;
    $pageSize = max(1, min(50, $pageSize));

    $items = array();

    if ($type === 'all' || in_array($type, array('comment', 'like', 'follow'), true)) {
        $sql = "SELECT n.id, n.type, n.actor_user_id, n.content_id, n.comment_id, n.is_read, n.created_at,
                       u.nickname AS actor_nickname, u.avatar AS actor_avatar,
                       c.content AS comment_content, ct.title AS content_title
                FROM notifications n
                LEFT JOIN users u ON n.actor_user_id = u.id
                LEFT JOIN comments c ON n.comment_id = c.id
                LEFT JOIN content ct ON n.content_id = ct.id
                WHERE n.user_id = ?";
        $params = array($uid);
        if ($type !== 'all') {
            $sql .= " AND n.type = ?";
            $params[] = $type;
        }
        $sql .= " ORDER BY n.created_at DESC, n.id DESC";
        $st = $db->prepare($sql);
        $st->execute($params);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $actorId = $r['actor_user_id'] !== null ? (int)$r['actor_user_id'] : null;
            $actorName = $r['actor_nickname'] ?: ($actorId ? ('用户' . $actorId) : '系统');
            if ($r['type'] === 'comment') {
                $title = $actorName . ' 评论了你的内容';
                $preview = strip_tags((string)$r['comment_content']);
            } elseif ($r['type'] === 'like') {
                $title = $actorName . ' 赞了你的内容';
                $preview = strip_tags((string)$r['content_title']);
            } else {
                $title = $actorName . ' 关注了你';
                $preview = '';
            }
            $items[] = array(
                'id' => (int)$r['id'],
                'source' => 'notification',
                'type' => $r['type'],
                'is_read' => (int)$r['is_read'],
                'actor_user_id' => $actorId,
                'actor_nickname' => $actorName,
                'actor_avatar' => $r['actor_avatar'] ?: '',
                'content_id' => $r['content_id'] !== null ? (int)$r['content_id'] : null,
                'comment_id' => $r['comment_id'] !== null ? (int)$r['comment_id'] : null,
                'title' => $title,
                'content' => mb_substr($preview, 0, 100, 'UTF-8'),
                'created_at' => date('Y-m-d H:i:s', strtotime($r['created_at'])),
            );
        }
    }

    if ($type === 'all' || $type === 'system') {
        $st = $db->prepare("SELECT id, title, content, created_at FROM announcements WHERE is_active = 1 ORDER BY created_at DESC, id DESC");
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $items[] = array(
                'id' => (int)$a['id'],
                'source' => 'announcement',
                'type' => 'system',
                'is_read' => 1, // 公告无 per-user 已读，固定已读、不计未读
                'actor_user_id' => null,
                'actor_nickname' => '',
                'actor_avatar' => '',
                'content_id' => null,
                'comment_id' => null,
                'title' => $a['title'],
                'content' => mb_substr(strip_tags((string)$a['content']), 0, 100, 'UTF-8'),
                'created_at' => date('Y-m-d H:i:s', strtotime($a['created_at'])),
            );
        }
    }

    usort($items, function ($a, $b) {
        $c = strcmp($b['created_at'], $a['created_at']);
        if ($c !== 0) return $c;
        return $b['id'] <=> $a['id'];
    });

    $total = count($items);
    $offset = ($page - 1) * $pageSize;
    $slice = array_slice($items, $offset, $pageSize);
    $hasMore = ($offset + $pageSize) < $total;

    echo json_encode(array(
        "message" => "获取成功",
        "code" => 200,
        "data" => array(
            'list' => array_values($slice),
            'total' => $total,
            'page' => $page,
            'page_size' => $pageSize,
            'has_more' => $hasMore,
            'unread_count' => notifUnreadCount($db, $uid),
        )
    ), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) $input = array();
    $action = isset($input['action']) ? $input['action'] : '';
    if ($action === 'read') {
        $ids = isset($input['ids']) && is_array($input['ids']) ? $input['ids'] : array();
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($v) { return $v > 0; })));
        if (empty($ids)) {
            http_response_code(400);
            echo json_encode(array("message" => "缺少通知ID", "code" => 400), JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (count($ids) > 100) {
            http_response_code(400);
            echo json_encode(array("message" => "一次最多标记100条", "code" => 400), JSON_UNESCAPED_UNICODE);
            exit;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0 AND id IN ($ph)");
        $st->execute(array_merge(array($uid), $ids));
        echo json_encode(array(
            "message" => "已标记已读",
            "code" => 200,
            "data" => array('unread_count' => notifUnreadCount($db, $uid))
        ), JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($action === 'read_all') {
        $st = $db->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0");
        $st->execute(array($uid));
        echo json_encode(array(
            "message" => "已全部标记已读",
            "code" => 200,
            "data" => array('unread_count' => notifUnreadCount($db, $uid))
        ), JSON_UNESCAPED_UNICODE);
        exit;
    }
    http_response_code(400);
    echo json_encode(array("message" => "无效的操作", "code" => 400), JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(405);
echo json_encode(array("message" => "不支持的请求方法", "code" => 405), JSON_UNESCAPED_UNICODE);
