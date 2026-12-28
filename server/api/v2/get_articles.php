<?php
/**
 * get_articles.php - 获取文章列表API接口
 * 分类取自 tags 第一个标签，支持按标签筛选
 */

header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once __DIR__ . '/../config/Database.php';
// 引入缓存类（Redis 不可用时自动静默降级，不影响业务）
require_once __DIR__ . '/../config/Cache.php';

try {
    $database = new Database();
    $pdo = $database->getConnection();
} catch (Exception $e) {
    echo json_encode(['code' => 500, 'message' => '数据库连接失败']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 20;
        if ($limit < 1) $limit = 20;
        if ($limit > 50) $limit = 50;
        $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;
        $category = isset($_GET['category']) ? trim($_GET['category']) : '';
        $keyword = (isset($_GET['keyword']) && is_string($_GET['keyword'])) ? trim($_GET['keyword']) : '';
        if ($keyword !== '') $keyword = mb_substr($keyword, 0, 50, 'UTF-8');

        // 分类筛选：用 tags 第一个标签作为分类；keyword（v1.0.4）按 title/excerpt/content LIKE 叠加
        $where = '';
        $bindings = [];
        if ($category !== '' && $category !== 'all') {
            $where = ' WHERE (a.tags LIKE ? OR a.tags = ?)';
            $bindings[] = $category . ',%';
            $bindings[] = $category;
        }
        if ($keyword !== '') {
            $kwLike = '%' . str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $keyword) . '%';
            $where .= ($where === '' ? ' WHERE ' : ' AND ') . '(a.title LIKE ? OR a.excerpt LIKE ? OR a.content LIKE ?)';
            $bindings[] = $kwLike;
            $bindings[] = $kwLike;
            $bindings[] = $kwLike;
        }

        // 缓存 key：分类（空或 all 统一为 all）+ limit + offset + keyword，TTL 600 秒
        $cacheCategory = ($category === '' || $category === 'all') ? 'all' : $category;
        $cacheKeyword = $keyword === '' ? 'all' : md5($keyword);
        $cacheKey = 'articles:list:' . $cacheCategory . ':' . $limit . ':' . $offset . ':' . $cacheKeyword;

        // 一次缓存文章列表（level 处理后）+ 总数 + 分类统计；未命中时按原逻辑完整执行后回填
        $cached = Cache::remember($cacheKey, 600, function () use ($pdo, $where, $bindings, $limit, $offset, $category) {
            // 查询文章列表
            $sql = "SELECT a.*, u.avatar AS author_avatar, u.role AS author_role, u.level AS manual_level,
                    u.online_seconds AS author_online,
                    (SELECT COUNT(*) FROM articles a2 WHERE a2.user_id = a.user_id) AS author_count,
                    (SELECT COUNT(*) FROM comments c WHERE c.user_id = a.user_id AND c.status = 0 AND CHAR_LENGTH(c.content) >= 10) AS author_comments
                    FROM articles a LEFT JOIN users u ON a.user_id = u.id{$where} ORDER BY a.created_at DESC LIMIT ? OFFSET ?";
            $stmt = $pdo->prepare($sql);
            $paramIdx = 1;
            foreach ($bindings as $val) {
                $stmt->bindValue($paramIdx++, $val);
            }
            $stmt->bindValue($paramIdx++, $limit, PDO::PARAM_INT);
            $stmt->bindValue($paramIdx++, $offset, PDO::PARAM_INT);
            $stmt->execute();
            $articles = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // 用户等级：手动 level > 0 用指定值；否则按成长值计算
            // 成长值 = 发帖数×20 + 有效评论数(≥10字,未删)×2 + 在线时长÷10分钟（每10分钟1成长值）
            require_once __DIR__ . '/level_helper.php';
            foreach ($articles as &$art) {
                $cnt = isset($art['author_count']) ? (int)$art['author_count'] : 0;
                $cmts = isset($art['author_comments']) ? (int)$art['author_comments'] : 0;
                $online = isset($art['author_online']) ? (int)$art['author_online'] : 0;
                $manual = isset($art['manual_level']) ? (int)$art['manual_level'] : 0;
                $growth = growthFromCounts($cnt, $cmts, $online);
                if ($manual > 0) {
                    $art['author_level'] = min(10, $manual);
                } else {
                    $art['author_level'] = levelFromGrowth($growth);
                }
                unset($art['manual_level'], $art['author_online'], $art['author_comments']);
            }
            unset($art);

            // 获取总数（与列表同一套 WHERE 条件：category + keyword）
            if ($where !== '') {
                $countSql = "SELECT COUNT(*) FROM articles a" . $where;
                $countStmt = $pdo->prepare($countSql);
                $countStmt->execute($bindings);
            } else {
                $countSql = "SELECT COUNT(*) FROM articles";
                $countStmt = $pdo->prepare($countSql);
                $countStmt->execute();
            }
            $total = $countStmt->fetchColumn();

            // 获取分类列表（从 tags 第一个标签提取）
            $catSql = "SELECT
                        SUBSTRING_INDEX(tags, ',', 1) as cat_name,
                        COUNT(*) as count
                       FROM articles
                       WHERE tags IS NOT NULL AND tags != ''
                       GROUP BY cat_name
                       ORDER BY count DESC";
            $catStmt = $pdo->prepare($catSql);
            $catStmt->execute();
            $categories = $catStmt->fetchAll(PDO::FETCH_ASSOC);

            // 合成缓存载荷：文章列表 + 总数 + 分类统计
            return array(
                'articles' => $articles,
                'total' => $total,
                'categories' => $categories
            );
        });

        // 命中缓存时直接解构使用；未命中时为回调返回值（与原逻辑结果一致）
        $articles = $cached['articles'];
        $total = $cached['total'];
        $categories = $cached['categories'];

        // 处理标签和日期
        foreach ($articles as &$article) {
            if (!empty($article['tags'])) {
                $tagList = explode(',', $article['tags']);
                $article['tags'] = $tagList;
                $article['cat'] = $tagList[0]; // 第一个标签作为分类名
            } else {
                $article['tags'] = array();
                $article['cat'] = '';
            }
            $article['date'] = date('Y-m-d', strtotime($article['created_at']));
            $article['excerpt'] = mb_substr(strip_tags($article['content']), 0, 100) . '...';
        }
        unset($article);

        http_response_code(200);
        echo json_encode(array(
            "message" => "获取文章列表成功",
            "code" => 200,
            "data" => array(
                "articles" => $articles,
                "total" => (int)$total,
                "limit" => $limit,
                "offset" => $offset,
                "categories" => $categories
            )
        ), JSON_UNESCAPED_UNICODE);

    } catch (Exception $e) {
        http_response_code(400);
        echo json_encode(array(
            "message" => $e->getMessage(),
            "code" => 400
        ), JSON_UNESCAPED_UNICODE);
    }
} else {
    http_response_code(405);
    echo json_encode(array(
        "message" => "不支持的请求方法",
        "code" => 405
    ), JSON_UNESCAPED_UNICODE);
}
?>
