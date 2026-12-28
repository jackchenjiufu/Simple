<?php
/**
 * notification_helper.php — 通知写入（评论/点赞/关注）+ 通用用户鉴权
 * 依据：OpenAPI v1.0.0（notifications 表）
 *
 * 规则：
 *  - 不给自己发通知；
 *  - 同一 (type, user_id, actor_user_id, content_id) 未读只留一条（查重后插入）；
 *  - system 公告不落表（由 notifications.php 合并 announcements 返回）。
 */

if (!function_exists('apiAuthUser')) {
    /**
     * 解析当前登录用户：Bearer token 优先（users.auth_token / user_tokens.token），其次 Session
     * @return int 用户ID，未登录 0
     */
    function apiAuthUser($db) {
        $auth = '';
        if (isset($_SERVER['HTTP_AUTHORIZATION'])) $auth = $_SERVER['HTTP_AUTHORIZATION'];
        elseif (function_exists('getallheaders')) {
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
}

if (!function_exists('createNotification')) {
    /**
     * 写入一条未读通知（自动去重 / 跳过自己）
     * @param PDO $db
     * @param int $userId     收件人
     * @param string $type    comment|like|follow
     * @param int $actorId    触发人
     * @param int|null $contentId
     * @param int|null $commentId
     * @return bool 是否新写入
     */
    function createNotification($db, $userId, $type, $actorId, $contentId = null, $commentId = null) {
        $userId = (int)$userId;
        $actorId = (int)$actorId;
        if ($userId <= 0 || $actorId <= 0 || $userId === $actorId) return false;
        if (!in_array($type, array('comment', 'like', 'follow'), true)) return false;

        $cid = ($contentId === null || (int)$contentId <= 0) ? null : (int)$contentId;
        $cmid = ($commentId === null || (int)$commentId <= 0) ? null : (int)$commentId;

        try {
            $chk = $db->prepare("SELECT id FROM notifications WHERE user_id = ? AND type = ? AND actor_user_id <=> ? AND content_id <=> ? AND is_read = 0 LIMIT 1");
            $chk->execute(array($userId, $type, $actorId, $cid));
            if ($chk->fetchColumn()) return false;

            $ins = $db->prepare("INSERT INTO notifications (user_id, type, actor_user_id, content_id, comment_id, is_read, created_at) VALUES (?, ?, ?, ?, ?, 0, NOW())");
            $ins->execute(array($userId, $type, $actorId, $cid, $cmid));
            return true;
        } catch (Exception $e) {
            // 通知写入失败不影响主业务
            return false;
        }
    }
}
