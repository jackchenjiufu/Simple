<?php
/**
 * user_blocks.php - 拉黑 / 黑名单（v1 新接口）
 *
 * GET  ?page=&page_size=     黑名单列表（分页）
 * POST { blocked_id }        拉黑 toggle
 * 依据：OpenAPI 定稿 v1.0.0 / PRD v1.0 §5.3
 *
 * - 需登录（Authorization: Bearer，其次 Session）
 * - 与 messages.php action=block/unblock 操作同一张 user_blocks 表
 * - 服务端生效（评论列表过滤/评论 403 在 comments.php，私信拒发在 messages.php）本文件不处理
 */

require_once __DIR__ . '/cors_headers.php';
require_once __DIR__ . '/../config/Database.php';

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit();
}

/** 解析当前登录用户（Bearer 优先，其次 Session） */
function blocksAuthUser($db) {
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

function blocksRespond($code, $message, $data = null) {
    http_response_code($code);
    echo json_encode(array('code' => $code, 'message' => $message, 'data' => $data), JSON_UNESCAPED_UNICODE);
    exit();
}

try {
    $db = (new Database())->getConnection();
} catch (Exception $e) {
    blocksRespond(500, "服务器繁忙，请稍后再试");
}

$uid = blocksAuthUser($db);
if ($uid <= 0) {
    blocksRespond(401, "未登录");
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';

if ($method === 'GET') {
    $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
    $pageSize = isset($_GET['page_size']) ? (int)$_GET['page_size'] : 20;
    if ($pageSize < 1) $pageSize = 20;
    if ($pageSize > 50) $pageSize = 50;
    $offset = ($page - 1) * $pageSize;

    $countStmt = $db->prepare("SELECT COUNT(*) FROM user_blocks WHERE user_id = ?");
    $countStmt->execute(array($uid));
    $total = (int)$countStmt->fetchColumn();

    $sql = "SELECT ub.id, ub.blocked_id, ub.created_at, u.username, u.nickname, u.avatar
            FROM user_blocks ub
            LEFT JOIN users u ON u.id = ub.blocked_id
            WHERE ub.user_id = ?
            ORDER BY ub.id DESC
            LIMIT ? OFFSET ?";
    $stmt = $db->prepare($sql);
    $stmt->bindValue(1, $uid, PDO::PARAM_INT);
    $stmt->bindValue(2, $pageSize, PDO::PARAM_INT);
    $stmt->bindValue(3, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $list = array();
    foreach ($rows as $row) {
        $nick = (isset($row['nickname']) && $row['nickname'] !== '') ? $row['nickname'] : (isset($row['username']) ? $row['username'] : '');
        $list[] = array(
            'id'         => (int)$row['id'],
            'blocked_id' => (int)$row['blocked_id'],
            'nickname'   => (string)$nick,
            'avatar'     => isset($row['avatar']) && $row['avatar'] !== null ? (string)$row['avatar'] : '',
            'created_at' => (string)$row['created_at'],
        );
    }

    blocksRespond(200, "获取成功", array(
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
    $blockedId = isset($input['blocked_id']) ? (int)$input['blocked_id'] : 0;

    if ($blockedId <= 0) {
        blocksRespond(400, "缺少 blocked_id");
    }
    if ($blockedId === $uid) {
        blocksRespond(400, "不能拉黑自己");
    }

    $stmt = $db->prepare("SELECT id FROM users WHERE id = ? LIMIT 1");
    $stmt->execute(array($blockedId));
    if (!$stmt->fetchColumn()) {
        blocksRespond(404, "目标用户不存在");
    }

    $stmt = $db->prepare("SELECT id FROM user_blocks WHERE user_id = ? AND blocked_id = ? LIMIT 1");
    $stmt->execute(array($uid, $blockedId));
    $existing = $stmt->fetchColumn();

    if ($existing) {
        $del = $db->prepare("DELETE FROM user_blocks WHERE id = ?");
        $del->execute(array((int)$existing));
        blocksRespond(200, "已取消拉黑", array('blocked' => false));
    }

    try {
        $ins = $db->prepare("INSERT INTO user_blocks (user_id, blocked_id) VALUES (?, ?)");
        $ins->execute(array($uid, $blockedId));
    } catch (PDOException $e) {
        // 并发下唯一键冲突视为已拉黑（幂等）
        if ($e->getCode() !== '23000') {
            blocksRespond(500, "操作失败，请稍后再试");
        }
    }
    blocksRespond(200, "已拉黑", array('blocked' => true));
}

blocksRespond(405, "方法不允许");
