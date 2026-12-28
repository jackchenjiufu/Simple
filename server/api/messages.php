<?php
/**
 * messages.php - 私聊 API（最小可用版）
 *
 * 功能（统一入口，POST 带 action）：
 * - action=conversations  会话列表（含对方昵称/头像/角色/最后消息/未读数/拉黑状态）
 * - action=messages       某个会话的消息列表（分页，仅会话双方可见）
 * - action=send           发送文本消息（≤500字，敏感词过滤）
 * - action=read           标记会话已读
 * - action=block          拉黑用户
 * - action=unblock        取消拉黑
 * - action=report         举报消息（reported=1，管理端可见）
 *
 * 鉴权：Authorization: Bearer <users.auth_token>（App 端）或 Session（Web 端）
 * 与 comments.php / login.php 的 token 机制一致。
 */

require_once __DIR__ . '/cors_headers.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../config/RateLimiter.php';
require_once __DIR__ . '/../config/TokenAuth.php';

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$database = new Database();
$db = $database->getConnection();

/** 解析当前登录用户 */
function authenticateUser($db) {
    $headers = function_exists('getallheaders') ? getallheaders() : array();
    $auth = isset($headers['Authorization']) ? $headers['Authorization'] : '';
    if (preg_match('/Bearer\s+(\S+)/i', $auth, $m)) {
        $tokenUser = TokenAuth::findUserByToken($db, $m[1]);
        if ($tokenUser) return (int)$tokenUser['id'];
    }
    if (session_status() === PHP_SESSION_NONE) {
        require_once __DIR__ . '/../config/Session.php';
        Session::start();
    }
    if (!empty($_SESSION['user_id'])) return (int)$_SESSION['user_id'];
    return 0;
}

/** 获取用户基本信息（昵称/头像/角色），返回 false 表示用户不存在 */
function getUserInfo($db, $userId) {
    $stmt = $db->prepare("SELECT id, username, nickname, avatar, role FROM users WHERE id = ? LIMIT 1");
    $stmt->execute(array($userId));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return false;
    $row['id'] = (int)$row['id'];
    return $row;
}

/** 获取/创建会话，返回 [conversation_id, peer_id] */
function getOrCreateConversation($db, $uid, $peerId) {
    $a = min($uid, $peerId);
    $b = max($uid, $peerId);
    $stmt = $db->prepare("SELECT id FROM conversations WHERE user_a = ? AND user_b = ? LIMIT 1");
    $stmt->execute(array($a, $b));
    $cid = $stmt->fetchColumn();
    if ($cid) return array((int)$cid, $peerId);
    $ins = $db->prepare("INSERT INTO conversations (user_a, user_b) VALUES (?, ?)");
    $ins->execute(array($a, $b));
    return array((int)$db->lastInsertId(), $peerId);
}

/** 校验消息内容：转义 + 长度限制 */
function sanitizeContent($content) {
    $content = trim((string)$content);
    if ($content === '') return '';
    // HTML 实体转义，防 XSS / 脚本注入
    $content = htmlspecialchars($content, ENT_QUOTES, 'UTF-8');
    // 截断超长
    if (mb_strlen($content, 'UTF-8') > 500) {
        $content = mb_substr($content, 0, 500, 'UTF-8');
    }
    return $content;
}

/** 简单敏感词过滤（命中返回 true） */
function containsSensitiveWord($content) {
    $words = array('赌博', '博彩', '代开发票', '办证', '裸聊', '约炮', '枪支', '毒品', '传销', '刷单');
    foreach ($words as $w) {
        if (mb_strpos($content, $w) !== false) return true;
    }
    return false;
}

/**
 * 通知内部 WebSocket 服务（127.0.0.1:1885，见 websocket/ws-server.js）向指定用户推送。
 * 尽力而为：连接超时 0.5s、总超时 1.5s，任何失败静默忽略，绝不阻塞/影响消息发送；
 * App 端仍保留轮询兜底。
 */
function pushWsEvent($userId, $payload) {
    $body = json_encode(array(
        'userId' => (string)$userId,
        'data' => $payload,
    ), JSON_UNESCAPED_UNICODE);
    if ($body === false) return;

    if (function_exists('curl_init')) {
        $ch = curl_init('http://127.0.0.1:1885');
        if ($ch === false) return;
        curl_setopt_array($ch, array(
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 500,
            CURLOPT_TIMEOUT_MS => 1500,
            CURLOPT_NOSIGNAL => 1,
        ));
        @curl_exec($ch);
        @curl_close($ch);
        return;
    }

    // 未安装 curl 扩展时的兜底（流超时 1s）
    $ctx = stream_context_create(array(
        'http' => array(
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => $body,
            'timeout' => 1,
            'ignore_errors' => true,
        ),
    ));
    @file_get_contents('http://127.0.0.1:1885', false, $ctx);
}

$uid = authenticateUser($db);
if ($uid <= 0) {
    http_response_code(401);
    echo json_encode(array("code" => 401, "message" => "未登录", "data" => null));
    exit();
}

$action = isset($_POST['action']) ? $_POST['action'] : (isset($_GET['action']) ? $_GET['action'] : '');

switch ($action) {

    // ============ 会话列表 ============
    case 'conversations':
        $sql = "SELECT c.*,
                       (SELECT COUNT(*) FROM messages m WHERE m.conversation_id = c.id) AS msg_count
                FROM conversations c
                WHERE c.user_a = :uid_a OR c.user_b = :uid_b
                ORDER BY c.last_time DESC, c.id DESC";
        $stmt = $db->prepare($sql);
        $stmt->execute(array(':uid_a' => $uid, ':uid_b' => $uid));
        $convs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $result = array();
        foreach ($convs as $c) {
            $peerId = ((int)$c['user_a'] === $uid) ? (int)$c['user_b'] : (int)$c['user_a'];
            $peer = getUserInfo($db, $peerId);
            if (!$peer) continue;
            // 未读数：我是 user_a 读 unread_a，是 user_b 读 unread_b
            $unread = ((int)$c['user_a'] === $uid) ? (int)$c['unread_a'] : (int)$c['unread_b'];
            // 拉黑状态
            $bStmt = $db->prepare("SELECT id FROM user_blocks WHERE user_id = ? AND blocked_id = ? LIMIT 1");
            $bStmt->execute(array($uid, $peerId));
            $blocked = $bStmt->fetchColumn() ? true : false;
            $result[] = array(
                'conversation_id' => (int)$c['id'],
                'peer' => array(
                    'id' => (int)$peer['id'],
                    'username' => $peer['username'],
                    'nickname' => $peer['nickname'] ? $peer['nickname'] : $peer['username'],
                    'avatar' => $peer['avatar'],
                    'role' => $peer['role'],
                ),
                'last_message' => $c['last_message'],
                'last_sender_id' => (int)$c['last_sender_id'],
                'last_time' => $c['last_time'],
                'unread' => $unread,
                'blocked' => $blocked,
                'msg_count' => (int)$c['msg_count'],
            );
        }
        echo json_encode(array("code" => 200, "message" => "获取成功", "data" => $result), JSON_UNESCAPED_UNICODE);
        break;

    // ============ 会话消息列表 ============
    case 'messages':
        $cid = isset($_GET['conversation_id']) ? (int)$_GET['conversation_id'] : 0;
        $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
        $limit = isset($_GET['limit']) ? max(1, min(50, (int)$_GET['limit'])) : 20;
        if ($cid <= 0) {
            http_response_code(400);
            echo json_encode(array("code" => 400, "message" => "缺少会话ID", "data" => null));
            break;
        }
        // 越权校验：只有会话双方能看
        $cStmt = $db->prepare("SELECT user_a, user_b FROM conversations WHERE id = ? LIMIT 1");
        $cStmt->execute(array($cid));
        $conv = $cStmt->fetch(PDO::FETCH_ASSOC);
        if (!$conv || !in_array($uid, array((int)$conv['user_a'], (int)$conv['user_b']), true)) {
            http_response_code(403);
            echo json_encode(array("code" => 403, "message" => "无权查看该会话", "data" => null));
            break;
        }
        $offset = ($page - 1) * $limit;
        $stmt = $db->prepare("SELECT id, sender_id, receiver_id, content, is_read, reported, created_at
                              FROM messages WHERE conversation_id = ? ORDER BY id DESC LIMIT ? OFFSET ?");
        $stmt->bindValue(1, $cid, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->bindValue(3, $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $peerId = ((int)$conv['user_a'] === $uid) ? (int)$conv['user_b'] : (int)$conv['user_a'];
        $peer = getUserInfo($db, $peerId);
        // 对方拉黑我了吗
        $bStmt = $db->prepare("SELECT id FROM user_blocks WHERE user_id = ? AND blocked_id = ? LIMIT 1");
        $bStmt->execute(array($peerId, $uid));
        $peerBlockedMe = $bStmt->fetchColumn() ? true : false;
        echo json_encode(array(
            "code" => 200,
            "message" => "获取成功",
            "data" => array(
                'messages' => array_reverse($rows), // 倒序回来变正序
                'peer' => $peer ? array(
                    'id' => (int)$peer['id'],
                    'username' => $peer['username'],
                    'nickname' => $peer['nickname'] ? $peer['nickname'] : $peer['username'],
                    'avatar' => $peer['avatar'],
                    'role' => $peer['role'],
                ) : null,
                'peer_blocked_me' => $peerBlockedMe,
                'page' => $page,
                'has_more' => count($rows) >= $limit,
            )
        ), JSON_UNESCAPED_UNICODE);
        break;

    // ============ 发送消息 ============
    case 'send':
        $peerId = isset($_POST['to_user_id']) ? (int)$_POST['to_user_id'] : 0;
        $content = isset($_POST['content']) ? $_POST['content'] : '';
        if ($peerId <= 0) {
            http_response_code(400);
            echo json_encode(array("code" => 400, "message" => "缺少接收人", "data" => null));
            break;
        }
        if ($peerId === $uid) {
            http_response_code(400);
            echo json_encode(array("code" => 400, "message" => "不能给自己发消息", "data" => null));
            break;
        }
        $content = sanitizeContent($content);
        if ($content === '') {
            http_response_code(400);
            echo json_encode(array("code" => 400, "message" => "消息内容不能为空", "data" => null));
            break;
        }
        // 敏感词
        if (containsSensitiveWord($content)) {
            http_response_code(400);
            echo json_encode(array("code" => 400, "message" => "消息包含敏感内容", "data" => null));
            break;
        }
        // 限流：同 IP 每分钟最多 30 条消息
        $rl = new RateLimiter($db, 30, 1);
        if ($rl->isRateLimited('chat_send')) {
            http_response_code(429);
            echo json_encode(array("code" => 429, "message" => "发送太频繁，请稍后再试", "data" => null));
            break;
        }
        // 对方存在？
        $peer = getUserInfo($db, $peerId);
        if (!$peer) {
            http_response_code(404);
            echo json_encode(array("code" => 404, "message" => "用户不存在", "data" => null));
            break;
        }
        // 双向拉黑拦截
        foreach (array(array($uid, $peerId), array($peerId, $uid)) as $pair) {
            $bStmt = $db->prepare("SELECT id FROM user_blocks WHERE user_id = ? AND blocked_id = ? LIMIT 1");
            $bStmt->execute(array($pair[0], $pair[1]));
            if ($bStmt->fetchColumn()) {
                http_response_code(403);
                echo json_encode(array("code" => 403, "message" => "无法发送：存在拉黑关系", "data" => null));
                break 2;
            }
        }

        $rl->recordAttempt('chat_send');
        list($cid, $peerId2) = getOrCreateConversation($db, $uid, $peerId);

        // 写入消息
        $ins = $db->prepare("INSERT INTO messages (conversation_id, sender_id, receiver_id, content, is_read, reported) VALUES (?, ?, ?, ?, 0, 0)");
        $ins->execute(array($cid, $uid, $peerId, $content));
        $msgId = (int)$db->lastInsertId();
        $createdAt = date('Y-m-d H:i:s');

        // 更新会话摘要 + 未读
        if ($uid === (int)min($uid, $peerId)) {
            $upd = "UPDATE conversations SET last_message = ?, last_sender_id = ?, last_time = NOW(), unread_a = 0, unread_b = unread_b + 1 WHERE id = ?";
        } else {
            $upd = "UPDATE conversations SET last_message = ?, last_sender_id = ?, last_time = NOW(), unread_b = 0, unread_a = unread_a + 1 WHERE id = ?";
        }
        $uStmt = $db->prepare($upd);
        $uStmt->execute(array($content, $uid, $cid));

        // 实时推送给接收方（失败静默，不影响发送结果）
        pushWsEvent($peerId, array(
            'type' => 'message',
            'conversation_id' => $cid,
            'message' => array(
                'id' => $msgId,
                'sender_id' => $uid,
                'receiver_id' => $peerId,
                'content' => $content,
                'is_read' => 0,
                'reported' => 0,
                'created_at' => $createdAt,
            ),
        ));

        echo json_encode(array(
            "code" => 200,
            "message" => "发送成功",
            "data" => array('id' => $msgId, 'conversation_id' => $cid, 'created_at' => $createdAt)
        ), JSON_UNESCAPED_UNICODE);
        break;

    // ============ 标记已读 ============
    case 'read':
        $cid = isset($_POST['conversation_id']) ? (int)$_POST['conversation_id'] : 0;
        if ($cid <= 0) {
            http_response_code(400);
            echo json_encode(array("code" => 400, "message" => "缺少会话ID", "data" => null));
            break;
        }
        $cStmt = $db->prepare("SELECT user_a, user_b FROM conversations WHERE id = ? LIMIT 1");
        $cStmt->execute(array($cid));
        $conv = $cStmt->fetch(PDO::FETCH_ASSOC);
        if (!$conv || !in_array($uid, array((int)$conv['user_a'], (int)$conv['user_b']), true)) {
            http_response_code(403);
            echo json_encode(array("code" => 403, "message" => "无权操作该会话", "data" => null));
            break;
        }
        $field = ((int)$conv['user_a'] === $uid) ? 'unread_a' : 'unread_b';
        $stmt = $db->prepare("UPDATE conversations SET {$field} = 0 WHERE id = ?");
        $stmt->execute(array($cid));
        // 顺带把未读消息标为已读
        $rStmt = $db->prepare("UPDATE messages SET is_read = 1 WHERE conversation_id = ? AND receiver_id = ? AND is_read = 0");
        $rStmt->execute(array($cid, $uid));
        echo json_encode(array("code" => 200, "message" => "已读", "data" => null));
        break;

    // ============ 拉黑 ============
    case 'block':
        $peerId = isset($_POST['user_id']) ? (int)$_POST['user_id'] : 0;
        if ($peerId <= 0 || $peerId === $uid) {
            http_response_code(400);
            echo json_encode(array("code" => 400, "message" => "参数错误", "data" => null));
            break;
        }
        if (!getUserInfo($db, $peerId)) {
            http_response_code(404);
            echo json_encode(array("code" => 404, "message" => "用户不存在", "data" => null));
            break;
        }
        $ins = $db->prepare("INSERT IGNORE INTO user_blocks (user_id, blocked_id) VALUES (?, ?)");
        $ins->execute(array($uid, $peerId));
        echo json_encode(array("code" => 200, "message" => "已拉黑", "data" => null));
        break;

    // ============ 取消拉黑 ============
    case 'unblock':
        $peerId = isset($_POST['user_id']) ? (int)$_POST['user_id'] : 0;
        if ($peerId <= 0) {
            http_response_code(400);
            echo json_encode(array("code" => 400, "message" => "参数错误", "data" => null));
            break;
        }
        $del = $db->prepare("DELETE FROM user_blocks WHERE user_id = ? AND blocked_id = ?");
        $del->execute(array($uid, $peerId));
        echo json_encode(array("code" => 200, "message" => "已取消拉黑", "data" => null));
        break;

    // ============ 举报消息 ============
    case 'report':
        $msgId = isset($_POST['message_id']) ? (int)$_POST['message_id'] : 0;
        if ($msgId <= 0) {
            http_response_code(400);
            echo json_encode(array("code" => 400, "message" => "缺少消息ID", "data" => null));
            break;
        }
        // 只能举报与自己相关的会话消息
        $stmt = $db->prepare("SELECT m.id, c.user_a, c.user_b FROM messages m JOIN conversations c ON m.conversation_id = c.id WHERE m.id = ? LIMIT 1");
        $stmt->execute(array($msgId));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            http_response_code(404);
            echo json_encode(array("code" => 404, "message" => "消息不存在", "data" => null));
            break;
        }
        if (!in_array($uid, array((int)$row['user_a'], (int)$row['user_b']), true)) {
            http_response_code(403);
            echo json_encode(array("code" => 403, "message" => "无权举报该消息", "data" => null));
            break;
        }
        $upd = $db->prepare("UPDATE messages SET reported = 1 WHERE id = ?");
        $upd->execute(array($msgId));
        echo json_encode(array("code" => 200, "message" => "已举报，管理员会尽快处理", "data" => null));
        break;

    default:
        http_response_code(400);
        echo json_encode(array("code" => 400, "message" => "未知操作", "data" => null));
        break;
}
