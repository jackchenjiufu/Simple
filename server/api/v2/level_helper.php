<?php
/**
 * level_helper.php - 等级成长值计算核心
 *
 * 等级机制（2026-08-02 升级为三维度）：
 *   成长值 = 发帖数 × 20 + 有效评论数 × 2 + 在线时长(秒) ÷ 600
 *   - 有效评论：字数 >= 10 且未被删除（status=0）
 *   - 在线时长：心跳接口累加 users.online_seconds
 *   - 手动等级（users.level > 0）优先于自动计算，最高 10 级
 *
 * 等级阈值（成长值）：20, 60, 120, 200, 320, 500, 750, 1100, 1600, 2400
 * 用法：require_once __DIR__ . '/level_helper.php'; 后调用 calcUserGrowth($db, $userId)
 */

if (!defined('LEVEL_THRESHOLDS')) {
    define('LEVEL_THRESHOLDS', array(20, 60, 120, 200, 320, 500, 750, 1100, 1600, 2400));
}

/**
 * 计算用户成长值与等级
 * @param PDO $db
 * @param int $userId
 * @return array|null 返回 null 表示用户不存在
 */
function calcUserGrowth($db, $userId) {
    $userId = (int)$userId;
    if ($userId <= 0) return null;

    // 发帖数
    $stmt = $db->prepare("SELECT COUNT(*) FROM articles WHERE user_id = ?");
    $stmt->execute(array($userId));
    $posts = (int)$stmt->fetchColumn();

    // 有效评论数（未删除 + 字数>=10）
    $stmt = $db->prepare(
        "SELECT COUNT(*) FROM comments
         WHERE user_id = ? AND status = 0 AND CHAR_LENGTH(content) >= 10"
    );
    $stmt->execute(array($userId));
    $validComments = (int)$stmt->fetchColumn();

    // 在线秒数 + 手动等级
    $stmt = $db->prepare("SELECT online_seconds, level FROM users WHERE id = ? LIMIT 1");
    $stmt->execute(array($userId));
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) return null;
    $onlineSeconds = (int)$user['online_seconds'];
    $manualLevel = (int)$user['level'];

    // 成长值
    $growth = $posts * 20 + $validComments * 2 + (int)floor($onlineSeconds / 600);

    // 等级映射
    $level = 0;
    foreach (LEVEL_THRESHOLDS as $i => $need) {
        if ($growth >= $need) $level = $i + 1;
    }
    $isManual = false;
    if ($manualLevel > 0) {
        $level = min(10, $manualLevel);
        $isManual = true;
    }

    // 下一级所需
    $nextNeed = 0;
    $remaining = 0;
    if ($level < 10) {
        $nextNeed = LEVEL_THRESHOLDS[$level];
        $remaining = max(0, $nextNeed - $growth);
    }

    return array(
        'user_id' => $userId,
        'posts' => $posts,
        'valid_comments' => $validComments,
        'online_seconds' => $onlineSeconds,
        'growth' => $growth,
        'level' => $level,
        'is_manual' => $isManual,
        'manual_level' => $manualLevel,
        'next_need' => $nextNeed,
        'remaining' => $remaining,
        'thresholds' => defined('LEVEL_THRESHOLDS') ? LEVEL_THRESHOLDS : array()
    );
}

/**
 * 仅算成长值数值（不查手动等级，用于列表批量场景）
 * @param int $posts 发帖数
 * @param int $validComments 有效评论数
 * @param int $onlineSeconds 在线秒数
 * @return int 成长值
 */
function growthFromCounts($posts, $validComments, $onlineSeconds) {
    return (int)$posts * 20 + (int)$validComments * 2 + (int)floor((int)$onlineSeconds / 600);
}

/**
 * 成长值 → 等级
 */
function levelFromGrowth($growth) {
    $level = 0;
    foreach (LEVEL_THRESHOLDS as $i => $need) {
        if ($growth >= $need) $level = $i + 1;
    }
    return $level;
}
