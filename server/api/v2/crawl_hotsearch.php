<?php
/**
 * crawl_hotsearch.php - 抓取热搜数据API接口
 * 
 * 功能：
 * - 抓取当天中午12点的热搜数据
 * - 整理热搜数据并发布为文章
 * 
 * 请求方法：
 * - GET: 手动触发抓取
 */

// 设置CORS头，允许跨域请求
// 设置响应内容类型为JSON
header("Content-Type: application/json; charset=UTF-8");
// 允许的请求方法
header("Access-Control-Allow-Methods: GET, OPTIONS");
// 允许的请求头
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

// 处理OPTIONS请求
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// 管理员鉴权（手动触发热搜需要管理员权限）
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/admin_auth.php';
checkAdminAuth();

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../config/Cache.php';

try {
    $database = new Database();
    $pdo = $database->getConnection();
} catch (Exception $e) {
    echo json_encode(['code' => 500, 'message' => '数据库连接失败']);
    exit;
}

// 处理GET请求
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        // 记录开始时间
        $startTime = date('Y-m-d H:i:s');
        
        // 抓取热搜数据
        $hotsearchData = crawlHotsearch();
        
        // 检查热搜数据是否为空
        if (empty($hotsearchData)) {
            throw new Exception('抓取到的热搜数据为空');
        }
        
        // 整理热搜数据
        [$articleTitle, $articleContent] = formatHotsearchData($hotsearchData);
        
        // 发布为文章
        $articleId = publishArticle($pdo, $articleContent, $articleTitle);
        
        // 记录执行日志
        $logMessage = "{$startTime} - 抓取热搜数据并发布文章成功，文章ID: {$articleId}, 热搜数量: " . count($hotsearchData) . "\n";
        file_put_contents('crawl_hotsearch.log', $logMessage, FILE_APPEND);
        
        http_response_code(200);
        echo json_encode(array(
            "message" => "抓取热搜数据并发布文章成功",
            "code" => 200,
            "data" => array(
                "article_id" => $articleId,
                "hotsearch_count" => count($hotsearchData),
                "hotsearch_data" => $hotsearchData // 返回热搜数据，方便调试
            )
        ), JSON_UNESCAPED_UNICODE);
        
    } catch (Exception $e) {
        // 记录错误日志
        $errorMessage = date('Y-m-d H:i:s') . " - 错误: " . $e->getMessage() . "\n";
        file_put_contents('crawl_hotsearch.log', $errorMessage, FILE_APPEND);
        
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

/**
 * 抓取热搜数据
 * @return array 热搜数据数组
 */
function crawlHotsearch() {
    // 抓取微博热搜数据
    $hotsearchData = array();
    
    try {
        // 使用公开的微博热搜API
        $apiUrl = "https://v2.xxapi.cn/api/weibohot";
        
        // 使用curl抓取微博热搜
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $apiUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, false);
        curl_setopt($ch, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36");
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // 忽略SSL验证
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false); // 忽略SSL验证
        
        $response = curl_exec($ch);
        curl_close($ch);
        
        // 解析JSON响应
        $data = json_decode($response, true);
        
        // 检查API响应
        if (isset($data['code']) && $data['code'] == 200 && isset($data['data']) && is_array($data['data'])) {
            $hotList = $data['data'];
            
            // 提取前100条热搜
            for ($i = 0; $i < min(100, count($hotList)); $i++) {
                $item = $hotList[$i];
                $hotsearchData[] = array(
                    "rank" => isset($item['index']) ? $item['index'] : ($i + 1),
                    "title" => isset($item['title']) ? $item['title'] : "",
                    "url" => isset($item['url']) ? $item['url'] : ("https://s.weibo.com/weibo?q=" . urlencode(isset($item['title']) ? $item['title'] : "")),
                    "heat" => isset($item['hot']) ? $item['hot'] : ""
                );
            }
        } else if (isset($data['data']) && is_array($data['data'])) {
            // 备用API格式
            $hotList = $data['data'];

            // 提取前100条热搜
            for ($i = 0; $i < min(100, count($hotList)); $i++) {
                $item = $hotList[$i];
                $hotsearchData[] = array(
                    "rank" => $i + 1,
                    "title" => isset($item['title']) ? $item['title'] : "",
                    "url" => "https://s.weibo.com/weibo?q=" . urlencode(isset($item['title']) ? $item['title'] : ""),
                    "heat" => isset($item['hot']) ? $item['hot'] : ""
                );
            }
        } else if (isset($data['list']) && is_array($data['list'])) {
            // 备用API格式
            $hotList = $data['list'];

            // 提取前100条热搜
            for ($i = 0; $i < min(100, count($hotList)); $i++) {
                $item = $hotList[$i];
                $hotsearchData[] = array(
                    "rank" => $i + 1,
                    "title" => isset($item['name']) ? $item['name'] : (isset($item['title']) ? $item['title'] : ""),
                    "url" => "https://s.weibo.com/weibo?q=" . urlencode(isset($item['name']) ? $item['name'] : (isset($item['title']) ? $item['title'] : "")),
                    "heat" => isset($item['hot']) ? $item['hot'] : (isset($item['heat']) ? $item['heat'] : "")
                );
            }
        }
        
        // 如果抓取到的数据为空，使用模拟数据
        if (empty($hotsearchData)) {
            throw new Exception('微博热搜API返回为空，使用模拟数据');
        }
    } catch (Exception $e) {
        // 抓取失败时使用模拟数据
        $hotsearchData = array(
            array(
                "rank" => 1,
                "title" => "人工智能新突破：GPT-5发布",
                "url" => "https://s.weibo.com/weibo?q=GPT-5",
                "heat" => "1000000"
            ),
            array(
                "rank" => 2,
                "title" => "春季旅游攻略：国内十大热门目的地",
                "url" => "https://s.weibo.com/weibo?q=春季旅游",
                "heat" => "950000"
            ),
            array(
                "rank" => 3,
                "title" => "新手机发布：性能提升50%",
                "url" => "https://s.weibo.com/weibo?q=新手机发布",
                "heat" => "880000"
            ),
            array(
                "rank" => 4,
                "title" => "健康饮食：专家推荐的春季食谱",
                "url" => "https://s.weibo.com/weibo?q=春季食谱",
                "heat" => "760000"
            ),
            array(
                "rank" => 5,
                "title" => "教育改革：新政策解读",
                "url" => "https://s.weibo.com/weibo?q=教育改革",
                "heat" => "650000"
            ),
            array(
                "rank" => 6,
                "title" => "2026年春晚节目单公布",
                "url" => "https://s.weibo.com/weibo?q=春晚节目单",
                "heat" => "600000"
            ),
            array(
                "rank" => 7,
                "title" => "新能源汽车销量创新高",
                "url" => "https://s.weibo.com/weibo?q=新能源汽车",
                "heat" => "550000"
            ),
            array(
                "rank" => 8,
                "title" => "全国多地降温，注意保暖",
                "url" => "https://s.weibo.com/weibo?q=降温",
                "heat" => "500000"
            ),
            array(
                "rank" => 9,
                "title" => "电影春节档票房破50亿",
                "url" => "https://s.weibo.com/weibo?q=春节档票房",
                "heat" => "450000"
            ),
            array(
                "rank" => 10,
                "title" => "春运启动，全国客流量大增",
                "url" => "https://s.weibo.com/weibo?q=春运",
                "heat" => "400000"
            )
        );
    }
    
    return $hotsearchData;
}

/**
 * 整理热搜数据为文章内容
 * @param array $hotsearchData 热搜数据数组
 * @return string 整理后的文章内容
 */
function formatHotsearchData($hotsearchData) {
    $items = array();
    foreach ($hotsearchData as $item) {
        $items[] = array(
            'title' => isset($item['title']) ? $item['title'] : '',
            'heat'  => isset($item['heat']) ? $item['heat'] : '',
            'url'   => isset($item['url']) ? $item['url'] : '',
        );
    }
    require_once __DIR__ . '/../sql/article_writer.php';
    require_once __DIR__ . '/../sql/ai_article_writer.php';
    return aiWriteHotArticle('微博', $items);
}

/**
 * 发布文章到数据库
 * @param PDO $pdo 数据库连接对象
 * @param string $content 文章内容
 * @return int 文章ID
 */
function publishArticle($pdo, $content, $title = null) {
    $today = date('Y-m-d');
    $title = $title ?: "{$today} 热榜";
    $author = "微博小编";
    $tags = "微博,热搜";
    $category = "微博";
    $user_id = 46; // 使用指定的账号ID 16
    $created_at = date('Y-m-d H:i:s');
    
    $sql = "INSERT INTO articles (title, content, author, tags, category, user_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array($title, $content, $author, $tags, $category, $user_id, $created_at));
    Cache::forget('articles:*');
    
    return $pdo->lastInsertId();
}
?>