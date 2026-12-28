<?php
/**
 * v2/get_articles.php - 文章列表（v2 真实实现）
 *
 * 与 v1 的差异：
 *  - 分页：支持 page/page_size 与 limit/offset（limit 上限 100，默认 20），排序增加 id 兜底保证翻页稳定
 *  - 响应：保留 v1 data 字段（articles/total/limit/offset/categories），新增顶层 pagination 与 data.page/page_size
 *  - 安全：分类参数长度校验 + LIKE 通配符转义；异常不回传内部信息
 *  - 性能：v2 独立缓存 key articles:v2:list:*（仍受后台 articles:* 失效覆盖），TTL 600s
 *  - 字段：数值字段归一为 int；excerpt 仅在超过 100 字时追加省略号
 */
require_once __DIR__ . '/../../config/ApiV2.php';
require_once __DIR__ . '/../../config/Cache.php';
require_once dirname(__DIR__) . '/level_helper.php';

ApiV2::boot();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    if (!headers_sent()) header('Allow: GET, OPTIONS');
    ApiV2::fail(405, '不支持的请求方法');
    exit;
}

try {
    $db = ApiV2::db();

    $category = (isset($_GET['category']) && is_string($_GET['category'])) ? trim($_GET['category']) : '';
    if (mb_strlen($category) > 100) {
        ApiV2::fail(400, '分类参数过长');
        exit;
    }
    $hasCategory = ($category !== '' && $category !== 'all');

    $paging = ApiV2::parsePaging($_GET, 20, 100);
    $limit = $paging['limit'];
    $offset = $paging['offset'];

    $cacheCategory = $hasCategory ? $category : 'all';
    $cacheKey = 'articles:v2:list:' . md5($cacheCategory) . ':' . $limit . ':' . $offset;

    $cached = Cache::remember($cacheKey, 600, function () use ($db, $hasCategory, $category, $limit, $offset) {
        // 分类筛选：用 tags 第一个标签作为分类；LIKE 通配符已转义（ESCAPE '!'）
        $where = '';
        $bindings = array();
        if ($hasCategory) {
            $where = " WHERE (a.tags LIKE ? ESCAPE '!' OR a.tags = ?)";
            $bindings[] = ApiV2::escapeLike($category) . ',%';
            $bindings[] = $category;
        }

        // 查询文章列表（字段与 v1 一致：a.* + 作者头像/角色/等级/发帖数）
        $sql = "SELECT a.*, u.avatar AS author_avatar, u.role AS author_role, u.level AS manual_level,
                       u.online_seconds AS author_online,
                       (SELECT COUNT(*) FROM articles a2 WHERE a2.user_id = a.user_id) AS author_count,
                       (SELECT COUNT(*) FROM comments c WHERE c.user_id = a.user_id AND c.status = 0 AND CHAR_LENGTH(c.content) >= 10) AS author_comments
                FROM articles a LEFT JOIN users u ON a.user_id = u.id{$where}
                ORDER BY a.created_at DESC, a.id DESC LIMIT ? OFFSET ?";
        $stmt = $db->prepare($sql);
        $paramIdx = 1;
        foreach ($bindings as $val) {
            $stmt->bindValue($paramIdx++, $val);
        }
        $stmt->bindValue($paramIdx++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($paramIdx++, $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 用户等级：手动 level > 0 用指定值；否则按成长值计算
        // 成长值 = 发帖数×20 + 有效评论数(≥10字,未删)×2 + 在线时长÷10分钟
        $articles = array();
        foreach ($rows as $art) {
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

            // 标签数组 + 首标签作为分类名
            $tagList = array();
            if (isset($art['tags']) && $art['tags'] !== null && $art['tags'] !== '') {
                foreach (explode(',', (string)$art['tags']) as $t) {
                    $t = trim($t);
                    if ($t !== '') $tagList[] = $t;
                }
            }
            $art['tags'] = $tagList;
            $art['cat'] = count($tagList) > 0 ? $tagList[0] : '';
            $art['date'] = !empty($art['created_at']) ? date('Y-m-d', strtotime((string)$art['created_at'])) : '';

            $plain = strip_tags(isset($art['content']) ? (string)$art['content'] : '');
            $art['excerpt'] = mb_strlen($plain) > 100 ? mb_substr($plain, 0, 100) . '...' : $plain;

            // 数值字段类型归一（字段名与 v1 保持一致）
            if (isset($art['id'])) $art['id'] = (int)$art['id'];
            if (isset($art['user_id'])) $art['user_id'] = (int)$art['user_id'];
            $art['author_count'] = $cnt;
            $art['author_level'] = (int)$art['author_level'];
            $articles[] = $art;
        }

        // 总数
        if ($hasCategory) {
            $countStmt = $db->prepare("SELECT COUNT(*) FROM articles WHERE (tags LIKE ? ESCAPE '!' OR tags = ?)");
            $countStmt->execute(array(ApiV2::escapeLike($category) . ',%', $category));
        } else {
            $countStmt = $db->prepare("SELECT COUNT(*) FROM articles");
            $countStmt->execute();
        }
        $total = (int)$countStmt->fetchColumn();

        // 分类列表（从 tags 第一个标签提取）
        $catStmt = $db->prepare("SELECT SUBSTRING_INDEX(tags, ',', 1) AS cat_name, COUNT(*) AS count
                                 FROM articles
                                 WHERE tags IS NOT NULL AND tags != ''
                                 GROUP BY cat_name
                                 ORDER BY count DESC");
        $catStmt->execute();
        $categories = array();
        foreach ($catStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $categories[] = array(
                'cat_name' => (string)$row['cat_name'],
                'count' => (int)$row['count'],
            );
        }

        return array(
            'articles' => $articles,
            'total' => $total,
            'categories' => $categories,
        );
    });

    $total = isset($cached['total']) ? (int)$cached['total'] : 0;
    $pagination = ApiV2::pagination($total, $limit, $offset);

    ApiV2::respond(array(
        'articles' => isset($cached['articles']) ? $cached['articles'] : array(),
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset,
        'page' => $pagination['page'],
        'page_size' => $pagination['page_size'],
        'categories' => isset($cached['categories']) ? $cached['categories'] : array(),
    ), '获取文章列表成功', 200, $pagination);
} catch (Throwable $e) {
    ApiV2::logError('get_articles', $e);
    ApiV2::fail(500, '获取文章列表失败');
}
