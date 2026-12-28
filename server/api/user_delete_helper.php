<?php
/**
 * 注销账号：真正删除用户数据 的共享助手
 * 供 delete_account.php 与 login.php（冷静期到期后清除）复用
 * 注意：按各表真实字段处理，且仅删除实际存在的表，避免整体失败
 */
function purgeUserData($pdo, $userId) {
    $userId = (int)$userId;
    // 删除用户前先失效其 token 缓存（否则已删用户的 token 在缓存 TTL 内仍会被认作登录）
    require_once __DIR__ . '/../config/TokenAuth.php';
    TokenAuth::forgetUserToken($pdo, $userId);
    $has = function ($t) use ($pdo) { return (bool)$pdo->query("SHOW TABLES LIKE '" . $t . "'")->fetchColumn(); };

    // 一对一 user_id 表
    foreach (['collections', 'content', 'feedback', 'overtime', 'salary_config', 'files'] as $t) {
        if ($has($t)) {
            $pdo->prepare("DELETE FROM `" . $t . "` WHERE user_id = ?")->execute([$userId]);
        }
    }
    // messages：双向（我发的 + 发给我的）
    if ($has('messages')) {
        $pdo->prepare("DELETE FROM messages WHERE sender_id = ? OR receiver_id = ?")->execute([$userId, $userId]);
    }
    // follows：双向（我关注的 + 关注我的）
    if ($has('follows')) {
        $pdo->prepare("DELETE FROM follows WHERE follower_id = ? OR following_id = ?")->execute([$userId, $userId]);
    }
    // admin_logs 等其他表若存在也清理
    foreach (['admin_logs'] as $t) {
        if ($has($t)) {
            $pdo->prepare("DELETE FROM `" . $t . "` WHERE user_id = ?")->execute([$userId]);
        }
    }
    // 最后删除用户本身
    $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$userId]);
}
