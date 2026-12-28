<?php
// 启动session，用于管理员认证
require_once __DIR__ . '/../config/Session.php';
Session::start();
require_once __DIR__ . "/cors_headers.php";
require_once __DIR__ . '/admin_auth.php';
checkAdminAuth();

// 引入数据库连接类
include_once __DIR__ . '/../config/Database.php';
// 引入缓存类（Redis 不可用时自动静默降级）
require_once __DIR__ . '/../config/Cache.php';

// 创建数据库实例
$database = new Database();
// 获取数据库连接
$db = $database->getConnection();

// 获取请求方法（GET）
$method = $_SERVER['REQUEST_METHOD'];

// 根据请求方法执行不同操作
switch ($method) {
    // GET请求：获取统计数据
    case 'GET':
        // 获取查询参数
        $type = isset($_GET['type']) ? $_GET['type'] : 'overview';
        
        // 统计结果缓存 60 秒（Redis 不可用时 Cache 自动静默降级直查数据库）
        $statsCacheKey = 'admin_stats:' . (is_string($type) ? preg_replace('/[^a-zA-Z0-9_]/', '', $type) : 'other');
        $result = Cache::remember($statsCacheKey, 60, function () use ($db, $type) {
        $result = array();

        if ($type === 'overview') {
                    // 获取用户总数
                    try {
                        $userQuery = "SELECT COUNT(*) as total_users FROM users";
                        $userStmt = $db->prepare($userQuery);
                        $userStmt->execute();
                        $totalUsers = $userStmt->fetch(PDO::FETCH_ASSOC)['total_users'];
                    } catch (PDOException $e) {
                        $totalUsers = 0;
                    }
            
                    // 获取关注关系总数
                    try {
                        $followQuery = "SELECT COUNT(*) as total_follows FROM follows";
                        $followStmt = $db->prepare($followQuery);
                        $followStmt->execute();
                        $totalFollows = $followStmt->fetch(PDO::FETCH_ASSOC)['total_follows'];
                    } catch (PDOException $e) {
                        $totalFollows = 0;
                    }
            
                    // 获取内容总数
                    try {
                        $contentQuery = "SELECT COUNT(*) as total_content FROM content";
                        $contentStmt = $db->prepare($contentQuery);
                        $contentStmt->execute();
                        $totalContent = $contentStmt->fetch(PDO::FETCH_ASSOC)['total_content'];
                    } catch (PDOException $e) {
                        $totalContent = 0;
                    }

                    // 图片内容总数（有 image_url 的 content）
                    try {
                        $imageQuery = "SELECT COUNT(*) as total_images, SUM(recommended = 1) as recommended FROM content WHERE image_url != ''";
                        $imageRow = $db->query($imageQuery)->fetch(PDO::FETCH_ASSOC);
                        $totalImages = (int)$imageRow['total_images'];
                        $recommended = (int)$imageRow['recommended'];
                    } catch (PDOException $e) {
                        $totalImages = 0;
                        $recommended = 0;
                    }

                    // 评论/举报/行为总数
                    try { $totalComments = (int)$db->query("SELECT COUNT(*) FROM comments")->fetchColumn(); } catch (PDOException $e) { $totalComments = 0; }
                    try { $totalReports = (int)$db->query("SELECT COUNT(*) FROM reports")->fetchColumn(); } catch (PDOException $e) { $totalReports = 0; }
                    try { $totalBehaviors = (int)$db->query("SELECT COUNT(*) FROM user_behaviors")->fetchColumn(); } catch (PDOException $e) { $totalBehaviors = 0; }
                    // Goo 生态：内容点赞 / 浏览历史
                    try { $totalLikes = (int)$db->query("SELECT COUNT(*) FROM content_likes")->fetchColumn(); } catch (PDOException $e) { $totalLikes = 0; }
                    try { $totalBrowseHistory = (int)$db->query("SELECT COUNT(*) FROM browse_history")->fetchColumn(); } catch (PDOException $e) { $totalBrowseHistory = 0; }
            
                    // 获取文章总数（articles 表，App 文章系统）
                    try {
                        $articlesQuery = "SELECT COUNT(*) as total_articles FROM articles";
                        $articlesStmt = $db->prepare($articlesQuery);
                        $articlesStmt->execute();
                        $totalArticles = $articlesStmt->fetch(PDO::FETCH_ASSOC)['total_articles'];
                    } catch (PDOException $e) {
                        $totalArticles = 0;
                    }
            
                    // 获取消息总数
                    try {
                        $messageQuery = "SELECT COUNT(*) as total_messages FROM messages";
                        $messageStmt = $db->prepare($messageQuery);
                        $messageStmt->execute();
                        $totalMessages = $messageStmt->fetch(PDO::FETCH_ASSOC)['total_messages'];
                    } catch (PDOException $e) {
                        $totalMessages = 0;
                    }
            
                    // 获取今日新增用户
                    try {
                        $todayUsersQuery = "SELECT COUNT(*) as today_users FROM users WHERE DATE(created_at) = CURDATE()";
                        $todayUsersStmt = $db->prepare($todayUsersQuery);
                        $todayUsersStmt->execute();
                        $todayUsers = $todayUsersStmt->fetch(PDO::FETCH_ASSOC)['today_users'];
                    } catch (PDOException $e) {
                        $todayUsers = 0;
                    }
            
                    // 今日新增内容
                    try {
                        $todayContent = (int)$db->query("SELECT COUNT(*) FROM content WHERE DATE(created_at) = CURDATE()")->fetchColumn();
                    } catch (PDOException $e) {
                        $todayContent = 0;
                    }
            
                    // 获取近7天用户增长数据
                    try {
                        $userGrowthQuery = "SELECT DATE(created_at) as date, COUNT(*) as count FROM users WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 7 DAY) GROUP BY DATE(created_at) ORDER BY date";
                        $userGrowthStmt = $db->prepare($userGrowthQuery);
                        $userGrowthStmt->execute();
                        $userGrowth = $userGrowthStmt->fetchAll(PDO::FETCH_ASSOC);
                    } catch (PDOException $e) {
                        $userGrowth = array();
                    }

                    // 待处理反馈数
                    try {
                        $pendingFeedbackQuery = "SELECT COUNT(*) as total FROM feedback WHERE status = 'pending'";
                        $pendingFeedbackStmt = $db->prepare($pendingFeedbackQuery);
                        $pendingFeedbackStmt->execute();
                        $totalPendingFeedback = $pendingFeedbackStmt->fetch(PDO::FETCH_ASSOC)['total'];
                    } catch (PDOException $e) {
                        $totalPendingFeedback = 0;
                    }

                    // 最近动态（最近 5 条用户注册）
                    try {
                        $recentActivitiesQuery = "SELECT id, username, created_at FROM users ORDER BY created_at DESC LIMIT 5";
                        $recentActivitiesStmt = $db->prepare($recentActivitiesQuery);
                        $recentActivitiesStmt->execute();
                        $recentActivitiesRaw = $recentActivitiesStmt->fetchAll(PDO::FETCH_ASSOC);
                        $recentActivities = array();
                        foreach ($recentActivitiesRaw as $ra) {
                            $recentActivities[] = array(
                                "text" => "新用户注册：" . $ra['username'],
                                "created_at" => $ra['created_at']
                            );
                        }
                    } catch (PDOException $e) {
                        $recentActivities = array();
                    }

                    // 构建结果
                    $result = array(
                        "total_users" => $totalUsers,
                        "total_follows" => $totalFollows,
                        "total_content" => $totalContent,
                        "total_images" => $totalImages,
                        "recommended" => $recommended,
                        "total_comments" => $totalComments,
                        "total_reports" => $totalReports,
                        "total_behaviors" => $totalBehaviors,
                        "total_likes" => $totalLikes,
                        "total_browse_history" => $totalBrowseHistory,
                        "total_articles" => $totalArticles,
                        "total_messages" => $totalMessages,
                        "today_users" => $todayUsers,
                        "today_content" => $todayContent,
                        "total_pending_feedback" => $totalPendingFeedback,
                        "pending_feedback" => $totalPendingFeedback,
                        "user_growth" => $userGrowth,
                        "recent_activities" => $recentActivities
                    );
                } 
                // 图片分类分布（content 表按 category 分组；含推荐池内分布）
                else if ($type === 'category_dist') {
                    try {
                        $catQuery = "SELECT COALESCE(NULLIF(category, ''), '未分类') AS category, COUNT(*) AS count,
                                            SUM(recommended = 1) AS recommended
                                     FROM content WHERE image_url != '' AND status = 'published'
                                     GROUP BY category ORDER BY count DESC";
                        $cats = $db->query($catQuery)->fetchAll(PDO::FETCH_ASSOC);
                        $result = array(
                            'distribution' => array_map(function ($r) {
                                return array('category' => $r['category'], 'count' => (int)$r['count'], 'recommended' => (int)$r['recommended']);
                            }, $cats),
                            'total' => array_sum(array_column($cats, 'count')),
                            'recommended_total' => array_sum(array_column($cats, 'recommended'))
                        );
                    } catch (PDOException $e) {
                        $result = array('distribution' => array(), 'total' => 0, 'recommended_total' => 0);
                    }
                }
                // 行为数据统计（类型分布 + 近7日趋势）
                else if ($type === 'behavior_stats') {
                    try {
                        $typeQ = "SELECT type, COUNT(*) AS count FROM user_behaviors GROUP BY type ORDER BY count DESC";
                        $byType = $db->query($typeQ)->fetchAll(PDO::FETCH_ASSOC);
                        $trendQ = "SELECT DATE(FROM_UNIXTIME(timestamp/1000)) AS date, COUNT(*) AS count
                                   FROM user_behaviors WHERE timestamp >= (UNIX_TIMESTAMP(CURDATE()) - 6*86400)*1000
                                   GROUP BY date ORDER BY date";
                        $rawTrend = array();
                        $trendRows = $db->query($trendQ)->fetchAll(PDO::FETCH_ASSOC);
                        foreach ($trendRows as $t) $rawTrend[$t['date']] = (int)$t['count'];
                        $trend = array();
                        for ($i = 6; $i >= 0; $i--) {
                            $d = date('Y-m-d', strtotime("-{$i} day"));
                            $trend[] = array('date' => $d, 'count' => $rawTrend[$d] ?? 0);
                        }
                        $result = array(
                            'by_type' => $byType,
                            'trend' => $trend,
                            'total' => (int)$db->query("SELECT COUNT(*) FROM user_behaviors")->fetchColumn()
                        );
                    } catch (PDOException $e) {
                        $result = array('by_type' => array(), 'trend' => array(), 'total' => 0);
                    }
                }
                // 数据表统计（全部表行数/数据大小/索引大小）
                else if ($type === 'table_stats') {
                    try {
                        $tableQ = "SELECT TABLE_NAME AS name, TABLE_ROWS AS row_count,
                                                                  ROUND((DATA_LENGTH + INDEX_LENGTH) / 1024 / 1024, 2) AS total_mb,
                                                                  ROUND(DATA_LENGTH / 1024 / 1024, 2) AS data_mb,
                                                                  ROUND(INDEX_LENGTH / 1024 / 1024, 2) AS index_mb
                                                           FROM information_schema.TABLES
                                                           WHERE TABLE_SCHEMA = DATABASE()
                                                           ORDER BY TABLE_ROWS DESC";
                                                $tables = $db->query($tableQ)->fetchAll(PDO::FETCH_ASSOC);
                                                $result = array(
                                                    'tables' => $tables,
                                                    'total_rows' => array_sum(array_column($tables, 'row_count')),
                                                    'total_mb' => round(array_sum(array_column($tables, 'total_mb')), 2)
                                                );
                    } catch (PDOException $e) {
                        $result = array('tables' => array(), 'total_rows' => 0, 'total_mb' => 0);
                    }
                }
                // 获取活跃用户数据（按文章发布数量统计 TOP10 用户）
        else if ($type === 'active_users') {
            // 获取活跃用户 TOP
            try {
                $activeUsersQuery = "SELECT
                                        a.user_id,
                                        u.username,
                                        u.nickname,
                                        COUNT(*) as content_count
                                    FROM articles a
                                    LEFT JOIN users u ON a.user_id = u.id
                                    GROUP BY a.user_id
                                    ORDER BY content_count DESC
                                    LIMIT 10";
                $activeUsersStmt = $db->prepare($activeUsersQuery);
                $activeUsersStmt->execute();
                $result = $activeUsersStmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (PDOException $e) {
                $result = array();
            }
        }
        // 获取内容类型统计（按标题关键词分类）
        else if ($type === 'content_types') {
            // 获取内容类型分布
            try {
                $contentTypesQuery = "SELECT
                    CASE
                        WHEN title LIKE '%微博热搜%' THEN '微博热搜'
                        WHEN title LIKE '%抖音热榜%' THEN '抖音热榜'
                        WHEN title LIKE '%头条热榜%' THEN '头条热榜'
                        WHEN title LIKE '%知乎热榜%' THEN '知乎热榜'
                        WHEN title LIKE '%小红书热榜%' THEN '小红书热榜'
                        WHEN title LIKE '%HackerNews%' THEN 'HackerNews'
                        WHEN title LIKE '%国际新闻%' THEN '国际新闻'
                        ELSE '其他文章'
                    END as type,
                    COUNT(*) as count
                    FROM articles
                    GROUP BY type
                    ORDER BY count DESC";
                $contentTypesStmt = $db->prepare($contentTypesQuery);
                $contentTypesStmt->execute();
                $result = $contentTypesStmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (PDOException $e) {
                $result = array();
            }
        }
        // 获取近7天版本下载量（按天分组，无下载的天补 0）
        else if ($type === 'version_downloads') {
            $dl = array();
            try {
                $dlQuery = "SELECT DATE_FORMAT(created_at, '%Y-%m-%d') as date, COUNT(*) as count
                            FROM app_version_downloads
                            WHERE created_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
                            GROUP BY date ORDER BY date";
                $dlStmt = $db->prepare($dlQuery);
                $dlStmt->execute();
                foreach ($dlStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $dl[$row['date']] = (int)$row['count'];
                }
            } catch (PDOException $e) {
                $dl = array();
            }
            $result = array();
            for ($i = 6; $i >= 0; $i--) {
                $d = date('Y-m-d', strtotime("-{$i} day"));
                $result[] = array('date' => $d, 'count' => isset($dl[$d]) ? $dl[$d] : 0);
            }
        }

        return $result;
        });

        // 返回200成功状态码
        http_response_code(200);
        // 无 view_stats 权限（如 editor）只返回文章相关统计
        if (is_array($result) && isset($result['total_articles']) && !hasPermission($db, 'view_stats')) {
            $result = array('total_articles' => $result['total_articles']);
        }
        // 返回JSON响应
        echo json_encode(array("message" => "获取成功", "code" => 200, "data" => $result));
        break;

    // 其他请求方法：返回405方法不允许
    default:
        http_response_code(405);
        // 返回JSON响应
        echo json_encode(array("message" => "方法不允许", "code" => 405));
        break;
}
?>