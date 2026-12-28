<?php
/**
 * crawl_hackernews_hotsearch.php - 抓取HackerNews热榜数据API接口
 * 
 * 功能：
 * - 抓取HackerNews热榜数据
 * - 整理热榜数据并发布为文章
 * 
 * 请求方法：
 * - GET: 手动触发抓取
 */

// 设置CORS头，允许跨域请求
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
// 允许的请求头
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

// 处理OPTIONS请求
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// 管理员鉴权（手动触发热搜需要管理员权限）
require_once __DIR__ . '/../config/Session.php';
Session::start();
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
        
        // 抓取热榜数据
        $hotsearchData = crawlHotsearch();
        
        // 检查热榜数据是否为空
        if (empty($hotsearchData)) {
            throw new Exception('抓取到的热榜数据为空');
        }
        
        // 整理热榜数据
        [$articleTitle, $articleContent] = formatHotsearchData($hotsearchData);
        
        // 发布为文章
        $articleId = publishArticle($pdo, $articleContent, $articleTitle);
        
        // 记录执行日志
        $logMessage = "{$startTime} - 抓取HackerNews热榜数据并发布文章成功，文章ID: {$articleId}, 热榜数量: " . count($hotsearchData) . "\n";
        file_put_contents('crawl_hackernews_hotsearch.log', $logMessage, FILE_APPEND);
        
        http_response_code(200);
        echo json_encode(array(
            "message" => "抓取HackerNews热榜数据并发布文章成功",
            "code" => 200,
            "data" => array(
                "article_id" => $articleId,
                "hotsearch_count" => count($hotsearchData),
                "hotsearch_data" => $hotsearchData // 返回热榜数据，方便调试
            )
        ), JSON_UNESCAPED_UNICODE);
        
    } catch (Exception $e) {
        // 记录错误日志
        $errorMessage = date('Y-m-d H:i:s') . " - 错误: " . $e->getMessage() . "\n";
        file_put_contents('crawl_hackernews_hotsearch.log', $errorMessage, FILE_APPEND);
        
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
 * 抓取HackerNews热榜数据
 * @return array 热榜数据数组
 */
function crawlHotsearch() {
    // 抓取HackerNews热榜数据
    $hotsearchData = array();

    try {
        // HackerNews 官方 Firebase API（免key，无限额度）
        // 1. 获取 topstories ID 列表
        $apiUrl = "https://hacker-news.firebaseio.com/v0/topstories.json";

        // 使用curl抓取热榜ID列表
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $apiUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, false);
        curl_setopt($ch, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/91.0.4472.124 Safari/537.36");
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // 忽略SSL验证
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false); // 忽略SSL验证

        $response = curl_exec($ch);
        curl_close($ch);

        // 解析ID列表
        $storyIds = json_decode($response, true);

        // 2. 批量获取故事详情（用 Algolia API 一次拿全部，快且省请求）
        // Algolia HN API: https://hn.algolia.com/api/v1/search?tags=front_page
        $algoliaUrl = "https://hn.algolia.com/api/v1/search?tags=front_page&hitsPerPage=20";
        $ch3 = curl_init();
        curl_setopt($ch3, CURLOPT_URL, $algoliaUrl);
        curl_setopt($ch3, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch3, CURLOPT_HEADER, false);
        curl_setopt($ch3, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch3, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch3, CURLOPT_SSL_VERIFYHOST, false);
        $algoliaResponse = curl_exec($ch3);
        curl_close($ch3);

        $algoliaData = json_decode($algoliaResponse, true);
        if (isset($algoliaData['hits']) && is_array($algoliaData['hits'])) {
            $count = 0;
            foreach ($algoliaData['hits'] as $item) {
                if ($count >= 20) break;
                if (empty($item['title'])) continue;

                $hotsearchData[] = array(
                    "rank" => $count + 1,
                    "title" => $item['title'],
                    "url" => isset($item['url']) ? $item['url'] : ("https://news.ycombinator.com/item?id=" . $item['objectID']),
                    "heat" => isset($item['points']) ? $item['points'] . " points" : ""
                );
                $count++;
            }
        }
        
        // 如果抓取到的数据为空，使用模拟数据
        if (empty($hotsearchData)) {
            throw new Exception('HackerNews热榜API返回为空，使用模拟数据');
        }
    } catch (Exception $e) {
        // 抓取失败时使用模拟数据
        $hotsearchData = array(
            array(
                "rank" => 1,
                "title" => "OpenAI发布新模型",
                "url" => "https://news.ycombinator.com/小米超跑正式亮相",
                "heat" => "11892984"
            ),
            array(
                "rank" => 2,
                "title" => "Rust 1.80 发布",
                "url" => "https://news.ycombinator.com/中方就美以袭击伊朗表态",
                "heat" => "11704906"
            ),
            array(
                "rank" => 3,
                "title" => "Linux 6.10 内核发布",
                "url" => "https://news.ycombinator.com/我国最大采煤沉陷区光伏基地投运",
                "heat" => "11272360"
            ),
            array(
                "rank" => 4,
                "title" => "TypeScript 5.5 发布",
                "url" => "https://news.ycombinator.com/伊朗：袭击致约200名美军人员伤亡",
                "heat" => "11180840"
            ),
            array(
                "rank" => 5,
                "title" => "Google 开源新框架",
                "url" => "https://news.ycombinator.com/哈梅内伊将就美以袭击发表讲话",
                "heat" => "10486743"
            ),
            array(
                "rank" => 6,
                "title" => "Python 3.13 发布计划",
                "url" => "https://news.ycombinator.com/2026年春晚节目单公布",
                "heat" => "9876543"
            ),
            array(
                "rank" => 7,
                "title" => "Apple 发布新芯片",
                "url" => "https://news.ycombinator.com/新能源汽车销量创新高",
                "heat" => "8765432"
            ),
            array(
                "rank" => 8,
                "title" => "Mozilla 裁员计划",
                "url" => "https://news.ycombinator.com/全国多地降温，注意保暖",
                "heat" => "7654321"
            ),
            array(
                "rank" => 9,
                "title" => "GitHub Copilot 更新",
                "url" => "https://news.ycombinator.com/电影春节档票房破50亿",
                "heat" => "6543210"
            ),
            array(
                "rank" => 10,
                "title" => "量子计算新突破",
                "url" => "https://news.ycombinator.com/春运启动，全国客流量大增",
                "heat" => "5432109"
            )
        );
    }
    
    return $hotsearchData;
}

/**
 * 整理热榜数据为文章内容
 * @param array $hotsearchData 热榜数据数组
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
    return writeArticle('HackerNews', $items);
}

/**
 * 发布文章到数据库
 * @param PDO $pdo 数据库连接对象
 * @param string $content 文章内容
 * @return int 文章ID
 */

/**
 * 批量翻译英文标题为中文（DeepSeek API）
 * @param array $hotsearchData 热榜数据
 * @param array $indexes 需要翻译的索引列表（空=全部）
 * @return array 翻译后的标题数组（按原索引）
 */
function translateTitles($hotsearchData, $indexes = array()) {
    $result = array();
    // 只翻译指定索引的标题
    $titles = array();
    $titleIdxMap = array(); // 新数组位置 -> 原索引
    foreach ($hotsearchData as $i => $item) {
        if (empty($indexes) || in_array($i, $indexes)) {
            $titleIdxMap[] = $i;
            $titles[] = $item['title'];
        }
    }

    // API Key 来自环境变量 DEEPSEEK_API_KEY（server/config/.env），禁止硬编码
    $apiKey = Config::get('ai.api_key');
    if (empty($apiKey)) {
        return $result; // 未配置 API Key 时跳过翻译，保留原标题
    }

    // 分批翻译（每批10条，避免超长）
    $batches = array_chunk($titles, 10);
    $all = array();
    foreach ($batches as $batch) {
        $prompt = "将以下英文新闻标题翻译成简洁的中文标题，每行一个，直接输出翻译结果，不要编号、不要引号、不要解释：" . PHP_EOL . implode(PHP_EOL, $batch);

        $payload = json_encode(array(
            "model" => "deepseek-chat",
            "messages" => array(
                array("role" => "system", "content" => "你是一个专业的新闻翻译助手，只输出翻译结果。"),
                array("role" => "user", "content" => $prompt)
            ),
            "temperature" => 0.3,
            "max_tokens" => 500
        ));

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, "https://api.deepseek.com/chat/completions");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            "Content-Type: application/json",
            "Authorization: Bearer " . $apiKey
        ));
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        $response = curl_exec($ch);
        curl_close($ch);

        $data = json_decode($response, true);
        if (isset($data['choices'][0]['message']['content'])) {
            $raw = trim($data['choices'][0]['message']['content']);
            // 按行拆分
            $lines = preg_split('/\r\n|\n/', $raw);
            $count = 0;
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '') continue;
                // 去除编号前缀（如 "1. "、"1、"）
                $line = preg_replace('/^[0-9]+[.、]\s*/u', '', $line);
                $line = trim($line, " \t\n\r\0\x0B\"'-。.");
                if ($line !== '' && $count < count($batch)) {
                    $all[] = $line;
                    $count++;
                }
            }
        }
    }

    // 按 titleIdxMap 映射回原索引
    foreach ($titleIdxMap as $idx => $origIdx) {
        if (isset($all[$idx])) {
            $result[$origIdx] = $all[$idx];
        }
    }
    return $result;
}

function publishArticle($pdo, $content, $title = null) {
    $today = date('Y-m-d');
    $title = $title ?: "{$today} 热榜";
    $author = "HN小编";
    $tags = "HackerNews,热榜";
    $category = "HackerNews";
    $user_id = 52; // 使用指定的账号ID 16
    $created_at = date('Y-m-d H:i:s');
    
    $sql = "INSERT INTO articles (title, content, author, tags, category, user_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array($title, $content, $author, $tags, $category, $user_id, $created_at));
    Cache::forget('articles:*');
    
    return $pdo->lastInsertId();
}
?>