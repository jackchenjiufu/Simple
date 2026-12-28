<?php
/**
 * user_growth.php - 用户成长值明细 API
 *
 * GET: /user_growth.php?user_id=35
 * 返回：发帖数 / 有效评论数 / 在线时长 / 成长值 / 等级 / 升级进度
 *
 * 等级机制见 level_helper.php（发帖×20 + 有效评论×2 + 在线每10分钟+1）
 */

require_once __DIR__ . '/cors_headers.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/level_helper.php';

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

$database = new Database();
$db = $database->getConnection();

$userId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
if ($userId <= 0) {
    http_response_code(400);
    echo json_encode(array("message" => "缺少 user_id", "code" => 400), JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $growth = calcUserGrowth($db, $userId);
    if ($growth === null) {
        http_response_code(404);
        echo json_encode(array("message" => "用户不存在", "code" => 404), JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 拆分成长值构成（给前端展示用）
    $fromPosts = $growth['posts'] * 20;
    $fromComments = $growth['valid_comments'] * 2;
    $fromOnline = (int)floor($growth['online_seconds'] / 600);

    // 升级进度条（当前级→下一级）
    $percent = 100;
    if ($growth['level'] < 10) {
        $curNeed = $growth['level'] > 0 ? $growth['thresholds'][$growth['level'] - 1] : 0;
        $nextNeed = $growth['thresholds'][$growth['level']];
        $percent = $nextNeed > $curNeed
            ? (int)round(($growth['growth'] - $curNeed) / ($nextNeed - $curNeed) * 100)
            : 0;
        $percent = max(0, min(100, $percent));
    }

    echo json_encode(array(
        "message" => "获取成功",
        "code" => 200,
        "data" => array(
            "user_id" => $growth['user_id'],
            "posts" => $growth['posts'],
            "valid_comments" => $growth['valid_comments'],
            "online_seconds" => $growth['online_seconds'],
            "online_hours" => round($growth['online_seconds'] / 3600, 1),
            "growth" => $growth['growth'],
            "level" => $growth['level'],
            "is_manual" => $growth['is_manual'],
            "breakdown" => array(
                "from_posts" => $fromPosts,
                "from_comments" => $fromComments,
                "from_online" => $fromOnline
            ),
            "next_need" => $growth['next_need'],
            "remaining" => $growth['remaining'],
            "percent" => $percent
        )
    ), JSON_UNESCAPED_UNICODE);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(array("message" => "服务器错误", "code" => 500), JSON_UNESCAPED_UNICODE);
}
