<?php
/**
 * 动态流接口
 * 返回用户关注内容的时间线
 * GET /api/feed.php?user_id=xxx&page=1&limit=10
 */

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../config/Config.php';

header('Content-Type: application/json; charset=utf-8');

// 获取请求参数
$user_id = isset($_GET['user_id']) ? intval($_GET['user_id']) : 0;
$page    = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$limit   = isset($_GET['limit']) ? min(50, max(1, intval($_GET['limit']))) : 10;
$offset  = ($page - 1) * $limit;

if ($user_id <= 0) {
    echo json_encode(['code' => 400, 'message' => '缺少用户ID']);
    exit;
}

try {
    $db = new Database();
    $db = $db->getConnection();

    // 获取用户关注列表
    $stmt = $db->prepare("SELECT following_id FROM follows WHERE follower_id = ?");
    $stmt->execute([$user_id]);
    $following = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (empty($following)) {
        echo json_encode([
            'code' => 200,
            'message' => '成功',
            'data' => [
                'items' => [],
                'total' => 0,
                'page'  => $page,
                'limit' => $limit,
                'has_more' => false
            ]
        ]);
        exit;
    }

    // 构建占位符
    $placeholders = implode(',', array_fill(0, count($following), '?'));

    // 查询关注者的内容（来自 content 表，修复：原代码错误地查询了已删除的 videos 表）
    $sql = "SELECT c.id, c.user_id, c.title, c.content, c.image_url, c.video_url, c.likes, c.comments, c.created_at,
                   u.username, u.avatar
            FROM content c
            LEFT JOIN users u ON c.user_id = u.id
            WHERE c.user_id IN ($placeholders) AND c.status IN ('published', 'draft')
            ORDER BY c.created_at DESC
            LIMIT ? OFFSET ?";

    $params = array_merge($following, [$limit, $offset]);
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 格式化输出
    foreach ($items as &$item) {
        $item['image_url'] = $item['image_url'] ?? '';
        $item['video_url'] = $item['video_url'] ?? '';
        $item['created_at'] = date('Y-m-d H:i:s', strtotime($item['created_at']));
    }
    unset($item);

    // 获取总数
    $countSql = "SELECT COUNT(*) FROM content c
                 WHERE c.user_id IN ($placeholders) AND c.status = 1";
    $stmt = $db->prepare($countSql);
    $stmt->execute($following);
    $total = intval($stmt->fetchColumn());

    echo json_encode([
        'code' => 200,
        'message' => '成功',
        'data' => [
            'items' => $items,
            'total' => $total,
            'page'  => $page,
            'limit' => $limit,
            'has_more' => ($offset + $limit) < $total
        ]
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    echo json_encode([
        'code' => 500,
        'message' => '服务器内部错误'
    ]);
}
