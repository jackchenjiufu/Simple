<?php
/**
 * comments.php - 文章评论区 API
 *
 * 功能：
 * - GET    获取文章评论列表（分页，关联用户昵称/头像/等级）
 * - POST   发表评论 / 回复评论（需登录，Bearer token 或 Session）
 * - DELETE 删除自己的评论（软删，需登录）
 *
 * 鉴权方式（与 login.php 的 auth_token 机制配套）：
 * 1. Authorization: Bearer <token> → 比对 users.auth_token（App 原生环境）
 * 2. PHP Session $_SESSION['user_id']（Web 环境）
 */

require_once __DIR__ . '/cors_headers.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../config/RateLimiter.php';
require_once __DIR__ . '/notification_helper.php';
require_once __DIR__ . '/sensitive_words_helper.php';

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$database = new Database();
$db = $database->getConnection();

/**
 * 解析当前登录用户
 * @return int 用户ID，未登录返回 0
 */
function authenticateUser($db) {
    // 1. Bearer Token（App 端）
    $headers = function_exists('getallheaders') ? getallheaders() : array();
    $auth = isset($headers['Authorization']) ? $headers['Authorization'] : '';
    if (preg_match('/Bearer\s+(\S+)/i', $auth, $m)) {
        // 多设备登录：users.auth_token（主 token）或 user_tokens（其它设备）
        $stmt = $db->prepare("SELECT id FROM users WHERE auth_token = ? UNION ALL SELECT user_id AS id FROM user_tokens WHERE token = ? LIMIT 1");
        $stmt->execute(array($m[1], $m[1]));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return (int)$row['id'];
        }
    }
    // 2. Session（Web 端）
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (!empty($_SESSION['user_id'])) {
        return (int)$_SESSION['user_id'];
    }
    return 0;
}

/**
 * 检查文章是否存在
 */
function articleExists($db, $articleId) {
    $stmt = $db->prepare("SELECT id FROM articles WHERE id = ? AND status = 'published' LIMIT 1");
    $stmt->execute(array($articleId));
    return $stmt->fetch(PDO::FETCH_ASSOC) ? true : false;
}

/**
 * 检查内容（图片/视频，content 表）是否存在
 */
function contentExists($db, $contentId) {
    $stmt = $db->prepare("SELECT id FROM content WHERE id = ? AND status = 'published' LIMIT 1");
    $stmt->execute(array($contentId));
    return $stmt->fetch(PDO::FETCH_ASSOC) ? true : false;
}

/**
 * 判断用户是否为管理员（可置顶评论）
 * @return bool
 */
function isAdminUser($db, $userId) {
    if ($userId <= 0) return false;
    $stmt = $db->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
    $stmt->execute(array($userId));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return false;
    return in_array($row['role'], array('admin', 'super_admin'), true);
}

/**
 * 评论列表查询（含用户信息）
 * @param int $targetId   文章ID 或 内容ID
 * @param string $type    目标类型：'article' | 'content'
 */
function fetchComments($db, $targetId, $page, $limit, $type = 'article', $viewerId = 0) {
    $offset = ($page - 1) * $limit;
    $col = ($type === 'content') ? 'content_id' : 'article_id';

    // 服务端拉黑生效：列表过滤当前用户已拉黑用户发表的评论
    $blockedIds = array();
    if ($viewerId > 0) {
        $bSt = $db->prepare("SELECT blocked_id FROM user_blocks WHERE user_id = ?");
        $bSt->execute(array($viewerId));
        foreach ($bSt->fetchAll(PDO::FETCH_COLUMN) as $b) $blockedIds[] = (int)$b;
    }
    $blockSql = '';
    if (!empty($blockedIds)) {
        $blockSql = " AND c.user_id NOT IN (" . implode(',', array_fill(0, count($blockedIds), '?')) . ")";
    }

    // 总数（仅统计未删除的顶层评论 + 回复；同样过滤被拉黑方）
    $countStmt = $db->prepare("SELECT COUNT(*) FROM comments c WHERE c.$col = ? AND c.status = 0" . $blockSql);
    $countStmt->execute(array_merge(array($targetId), $blockedIds));
    $total = (int)$countStmt->fetchColumn();

    // 列表：置顶评论在前，其余按时间正序；LEFT JOIN 父评论取被回复者昵称
    $sql = "SELECT c.id, c.article_id, c.content_id, c.user_id, c.content, c.parent_id, c.is_top, c.created_at,
                   u.nickname, u.avatar, u.role, u.level,
                   pu.nickname AS reply_to_nickname
            FROM comments c
            LEFT JOIN users u ON c.user_id = u.id
            LEFT JOIN comments p ON c.parent_id > 0 AND p.id = c.parent_id
            LEFT JOIN users pu ON p.user_id = pu.id
            WHERE c.$col = ? AND c.status = 0" . $blockSql . "
            ORDER BY c.is_top DESC, c.created_at ASC, c.id ASC
            LIMIT ? OFFSET ?";
    $stmt = $db->prepare($sql);
    $bindIdx = 1;
    foreach (array_merge(array($targetId), $blockedIds) as $v) {
        $stmt->bindValue($bindIdx++, (int)$v, PDO::PARAM_INT);
    }
    $stmt->bindValue($bindIdx++, (int)$limit, PDO::PARAM_INT);
    $stmt->bindValue($bindIdx++, (int)$offset, PDO::PARAM_INT);
    $stmt->execute();
    $list = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($list as &$item) {
        $item['id'] = (int)$item['id'];
        $item['user_id'] = (int)$item['user_id'];
        $item['parent_id'] = (int)$item['parent_id'];
        $item['is_top'] = (int)$item['is_top'];
        $item['nickname'] = $item['nickname'] ?: ('用户' . $item['user_id']);
        $item['avatar'] = $item['avatar'] ?: '';
        $item['role'] = $item['role'] ?: 'user';
        $item['level'] = (int)$item['level'];
        $item['time'] = date('m-d H:i', strtotime($item['created_at']));
        $item['reply_to_nickname'] = (isset($item['reply_to_nickname']) && $item['reply_to_nickname'] !== null && $item['reply_to_nickname'] !== '')
            ? $item['reply_to_nickname'] : null;
    }
    unset($item);

    return array('list' => $list, 'total' => $total);
}

$method = $_SERVER['REQUEST_METHOD'];

// ============ GET：评论列表 ============
if ($method === 'GET') {
    $type = isset($_GET['type']) && $_GET['type'] === 'content' ? 'content' : 'article';
    $targetId = 0;
    if ($type === 'content') {
        $targetId = isset($_GET['content_id']) ? (int)$_GET['content_id'] : 0;
        if ($targetId <= 0) {
            http_response_code(400);
            echo json_encode(array("message" => "缺少 content_id", "code" => 400), JSON_UNESCAPED_UNICODE);
            exit;
        }
    } else {
        $targetId = isset($_GET['article_id']) ? (int)$_GET['article_id'] : 0;
        if ($targetId <= 0) {
            http_response_code(400);
            echo json_encode(array("message" => "缺少 article_id", "code" => 400), JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
    $limit = isset($_GET['limit']) ? max(1, min(50, (int)$_GET['limit'])) : 20;
    $viewerId = authenticateUser($db);

    try {
        $data = fetchComments($db, $targetId, $page, $limit, $type, $viewerId);
        echo json_encode(array(
            "message" => "获取成功",
            "code" => 200,
            "data" => $data['list'],
            "total" => $data['total'],
            "page" => $page,
            "limit" => $limit
        ), JSON_UNESCAPED_UNICODE);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(array("message" => "服务器错误", "code" => 500), JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ============ POST：发表评论 ============
if ($method === 'POST') {
    $userId = authenticateUser($db);
    if ($userId <= 0) {
        http_response_code(401);
        echo json_encode(array("message" => "请先登录", "code" => 401), JSON_UNESCAPED_UNICODE);
        exit;
    }

    // === 禁言校验：status=2 或 mute_expire 未过期 → 禁止评论（过期自动解除） ===
    $muteStmt = $db->prepare("SELECT status, mute_expire FROM users WHERE id = ? LIMIT 1");
    $muteStmt->execute(array($userId));
    $mu = $muteStmt->fetch(PDO::FETCH_ASSOC);
    if ($mu) {
        $muExpire = isset($mu['mute_expire']) ? $mu['mute_expire'] : null;
        $muActive = (!empty($muExpire) && $muExpire !== '0000-00-00 00:00:00' && $muExpire !== '0000-00-00 00:00:00.000000');
        $isMuted = false;
        if ((int)$mu['status'] === 2) {
            // 永久禁言（expire 为空）或未到期
            if (!$muActive || strtotime($muExpire) >= time()) {
                $isMuted = true;
            } else {
                // 已过期 → 自动解除
                $db->prepare("UPDATE users SET status = 0, mute_expire = NULL WHERE id = ?")->execute(array($userId));
            }
        } elseif ($muActive && strtotime($muExpire) >= time()) {
            $isMuted = true;
        }
        if ($isMuted) {
            $end = $muActive ? date('Y-m-d H:i', strtotime($muExpire)) : '永久';
            http_response_code(403);
            echo json_encode(array("message" => "你已被禁言，解除时间：" . $end, "code" => 403), JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    $input = json_decode(file_get_contents("php://input"), true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    // === 置顶 / 取消置顶（仅管理员） ===
    if (isset($input['action']) && $input['action'] === 'pin') {
        if (!isAdminUser($db, $userId)) {
            http_response_code(403);
            echo json_encode(array("message" => "无权限操作", "code" => 403), JSON_UNESCAPED_UNICODE);
            exit;
        }
        $commentId = isset($input['comment_id']) ? (int)$input['comment_id'] : 0;
        $pinned = isset($input['pinned']) ? (int)$input['pinned'] : 0;
        if ($commentId <= 0) {
            http_response_code(400);
            echo json_encode(array("message" => "缺少评论ID", "code" => 400), JSON_UNESCAPED_UNICODE);
            exit;
        }
        try {
            $stmt = $db->prepare("SELECT id, article_id FROM comments WHERE id = ? AND status = 0 LIMIT 1");
            $stmt->execute(array($commentId));
            $comment = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$comment) {
                http_response_code(404);
                echo json_encode(array("message" => "评论不存在", "code" => 404), JSON_UNESCAPED_UNICODE);
                exit;
            }
            $db->prepare("UPDATE comments SET is_top = ? WHERE id = ?")
                ->execute(array($pinned ? 1 : 0, $commentId));
            echo json_encode(array(
                "message" => $pinned ? "已置顶" : "已取消置顶",
                "code" => 200,
                "data" => array("id" => $commentId, "is_top" => $pinned ? 1 : 0)
            ), JSON_UNESCAPED_UNICODE);
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(array("message" => "服务器错误", "code" => 500), JSON_UNESCAPED_UNICODE);
        }
        exit;
    }

    $type = isset($input['type']) && $input['type'] === 'content' ? 'content' : 'article';
    $targetId = 0;
    if ($type === 'content') {
        $targetId = isset($input['content_id']) ? (int)$input['content_id'] : 0;
    } else {
        $targetId = isset($input['article_id']) ? (int)$input['article_id'] : 0;
    }
    $content = isset($input['content']) ? trim((string)$input['content']) : '';
    $parentId = isset($input['parent_id']) ? (int)$input['parent_id'] : 0;

    if ($targetId <= 0 || $content === '') {
        http_response_code(400);
        echo json_encode(array("message" => "参数不完整", "code" => 400), JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 内容长度限制
    if (mb_strlen($content) > 500) {
        http_response_code(400);
        echo json_encode(array("message" => "评论不能超过500字", "code" => 400), JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 敏感词校验（词表与 messages.php 一致）
    if (containsSensitiveWord($content)) {
        http_response_code(400);
        echo json_encode(array("message" => "内容包含敏感词", "code" => 400), JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        // 目标必须存在
        if ($type === 'content') {
            if (!contentExists($db, $targetId)) {
                http_response_code(404);
                echo json_encode(array("message" => "内容不存在", "code" => 404), JSON_UNESCAPED_UNICODE);
                exit;
            }
        } else {
            if (!articleExists($db, $targetId)) {
                http_response_code(404);
                echo json_encode(array("message" => "文章不存在", "code" => 404), JSON_UNESCAPED_UNICODE);
                exit;
            }
        }

        // 回复的父评论必须存在且属于同一目标
        if ($parentId > 0) {
            $col = ($type === 'content') ? 'content_id' : 'article_id';
            $pStmt = $db->prepare("SELECT id FROM comments WHERE id = ? AND $col = ? AND status = 0 LIMIT 1");
            $pStmt->execute(array($parentId, $targetId));
            if (!$pStmt->fetch()) {
                http_response_code(400);
                echo json_encode(array("message" => "被回复的评论不存在", "code" => 400), JSON_UNESCAPED_UNICODE);
                exit;
            }
        }

        // 被拉黑校验：内容/文章作者（或回复的父评论作者）拉黑了当前用户 → 403
        $pAuthorId = 0;
        if ($parentId > 0) {
            $pAuthorSt = $db->prepare("SELECT user_id FROM comments WHERE id = ? LIMIT 1");
            $pAuthorSt->execute(array($parentId));
            $pAuthorId = (int)$pAuthorSt->fetchColumn();
        }
        $authorSt = $db->prepare(($type === 'content')
            ? "SELECT user_id FROM content WHERE id = ? LIMIT 1"
            : "SELECT user_id FROM articles WHERE id = ? LIMIT 1");
        $authorSt->execute(array($targetId));
        $authorId = (int)$authorSt->fetchColumn();
        foreach (array_unique(array_filter(array($authorId, $pAuthorId))) as $targetAuthor) {
            if ($targetAuthor === $userId) continue;
            $blkSt = $db->prepare("SELECT id FROM user_blocks WHERE user_id = ? AND blocked_id = ? LIMIT 1");
            $blkSt->execute(array($targetAuthor, $userId));
            if ($blkSt->fetchColumn()) {
                http_response_code(403);
                echo json_encode(array("message" => "你已被对方拉黑，无法评论", "code" => 403), JSON_UNESCAPED_UNICODE);
                exit;
            }
        }

        // 1 秒防连点：同一用户两次评论间隔 < 1 秒返回 429
        $lastSt = $db->prepare("SELECT created_at FROM comments WHERE user_id = ? ORDER BY id DESC LIMIT 1");
        $lastSt->execute(array($userId));
        $lastAt = $lastSt->fetchColumn();
        if ($lastAt && (time() - strtotime($lastAt)) < 1) {
            http_response_code(429);
            echo json_encode(array("message" => "评论太频繁，请稍后再试", "code" => 429), JSON_UNESCAPED_UNICODE);
            exit;
        }

        // 限流：同 IP 5 分钟内最多 20 条评论
        $rateLimiter = new RateLimiter($db, 20, 5);
        if ($rateLimiter->isRateLimited('comment')) {
            http_response_code(429);
            echo json_encode(array("message" => "评论过于频繁，请稍后再试", "code" => 429), JSON_UNESCAPED_UNICODE);
            exit;
        }

        // 写入评论（纯文本存储，前端插值渲染，杜绝 XSS）
        $safeContent = htmlspecialchars($content, ENT_QUOTES, 'UTF-8');
        if ($type === 'content') {
            $insertStmt = $db->prepare(
                "INSERT INTO comments (content_id, user_id, content, parent_id, status)
                 VALUES (?, ?, ?, ?, 0)"
            );
            $insertStmt->execute(array($targetId, $userId, $safeContent, $parentId));
        } else {
            $insertStmt = $db->prepare(
                "INSERT INTO comments (article_id, user_id, content, parent_id, status)
                 VALUES (?, ?, ?, ?, 0)"
            );
            $insertStmt->execute(array($targetId, $userId, $safeContent, $parentId));
        }
        $commentId = (int)$db->lastInsertId();

        $rateLimiter->recordAttempt('comment');

        // 更新评论计数
        if ($type === 'content') {
            $db->prepare("UPDATE content SET comments = comments + 1 WHERE id = ?")
                ->execute(array($targetId));
        } else {
            $db->prepare("UPDATE articles SET comments = comments + 1 WHERE id = ?")
                ->execute(array($targetId));
        }

        // 通知：评论 → 内容/文章作者；回复 → 父评论作者（不通知自己；未读去重）
        $notifContentId = ($type === 'content') ? $targetId : null;
        if ($authorId > 0) {
            createNotification($db, $authorId, 'comment', $userId, $notifContentId, $commentId);
        }
        if ($parentId > 0 && $pAuthorId > 0) {
            createNotification($db, $pAuthorId, 'comment', $userId, $notifContentId, $commentId);
        }

        // 返回新评论（含用户信息）
        $newComment = fetchComments($db, $targetId, 1, 500, $type);
        $created = null;
        foreach ($newComment['list'] as $c) {
            if ($c['id'] === $commentId) {
                $created = $c;
                break;
            }
        }

        http_response_code(200);
        echo json_encode(array(
            "message" => "评论成功",
            "code" => 200,
            "data" => $created,
            "total" => $newComment['total']
        ), JSON_UNESCAPED_UNICODE);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(array("message" => "服务器错误", "code" => 500), JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ============ DELETE：删除自己的评论 ============
if ($method === 'DELETE') {
    $userId = authenticateUser($db);
    if ($userId <= 0) {
        http_response_code(401);
        echo json_encode(array("message" => "请先登录", "code" => 401), JSON_UNESCAPED_UNICODE);
        exit;
    }

    $commentId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($commentId <= 0) {
        http_response_code(400);
        echo json_encode(array("message" => "缺少评论ID", "code" => 400), JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $stmt = $db->prepare("SELECT id, article_id, content_id, user_id, status FROM comments WHERE id = ? LIMIT 1");
        $stmt->execute(array($commentId));
        $comment = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$comment) {
            http_response_code(404);
            echo json_encode(array("message" => "评论不存在", "code" => 404), JSON_UNESCAPED_UNICODE);
            exit;
        }

        // 只能删除自己的评论
        if ((int)$comment['user_id'] !== $userId) {
            http_response_code(403);
            echo json_encode(array("message" => "无权删除他人评论", "code" => 403), JSON_UNESCAPED_UNICODE);
            exit;
        }

        $isContent = $comment['content_id'] > 0;
        $targetId = $isContent ? (int)$comment['content_id'] : (int)$comment['article_id'];
        $targetCol = $isContent ? 'content_id' : 'article_id';
        $targetTable = $isContent ? 'content' : 'articles';
        // 物理删除：先删子评论（回复），再删主评论
        $db->prepare("DELETE FROM comments WHERE parent_id = ?")->execute(array($commentId));
        $db->prepare("DELETE FROM comments WHERE id = ?")->execute(array($commentId));
        // 同步评论计数（重算该目标现有评论数）
        $cntStmt = $db->prepare("SELECT COUNT(*) FROM comments WHERE $targetCol = ? AND status = 0");
        $cntStmt->execute(array($targetId));
        $newCount = (int)$cntStmt->fetchColumn();
        $db->prepare("UPDATE $targetTable SET comments = ? WHERE id = ?")
            ->execute(array($newCount, $targetId));

        echo json_encode(array(
            "message" => "删除成功",
            "code" => 200
        ), JSON_UNESCAPED_UNICODE);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(array("message" => "服务器错误", "code" => 500), JSON_UNESCAPED_UNICODE);
    }
    exit;
}

http_response_code(405);
echo json_encode(array("message" => "不支持的请求方法", "code" => 405), JSON_UNESCAPED_UNICODE);
