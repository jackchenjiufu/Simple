<?php
/**
 * crawl_intl_news.php - 抓取国际新闻数据API接口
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
        
        // 抓取国际新闻数据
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
        $logMessage = "{$startTime} - 抓取国际新闻数据并发布文章成功，文章ID: {$articleId}, 热搜数量: " . count($hotsearchData) . "\n";
        file_put_contents('crawl_hotsearch.log', $logMessage, FILE_APPEND);
        
        http_response_code(200);
        echo json_encode(array(
            "message" => "抓取国际新闻数据并发布文章成功",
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
 * 抓取国际新闻数据
 * @return array 热搜数据数组
 */
function crawlHotsearch() {
    // 从日本服务器(YOUR_NEWS_SERVER_IP)拉取国际新闻数据
    $hotsearchData = array();

    try {
        $apiUrl = "http://YOUR_NEWS_SERVER_IP/intl_news.json";

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $apiUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HEADER, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 20);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);

        $response = curl_exec($ch);
        curl_close($ch);

        $data = json_decode($response, true);

        // 合并 BBC 中文 + Google News + BBC 英文（中文版放最前，无需翻译）
        if (is_array($data)) {
            $all = array();
            // BBC 中文（标题已是中文，标记不需要翻译）
            if (isset($data['bbc_cn']) && is_array($data['bbc_cn'])) {
                foreach ($data['bbc_cn'] as $item) {
                    $item['zh'] = true; // 标记为已中文
                    $all[] = $item;
                }
            }
            if (isset($data['google_news']) && is_array($data['google_news'])) {
                $all = array_merge($all, $data['google_news']);
            }
            if (isset($data['bbc']) && is_array($data['bbc'])) {
                $all = array_merge($all, $data['bbc']);
            }
            foreach ($all as $i => $item) {
                $hotsearchData[] = array(
                    "rank" => $i + 1,
                    "title" => isset($item['title']) ? $item['title'] : "",
                    "url" => isset($item['url']) ? $item['url'] : "",
                    "heat" => isset($item['heat']) ? $item['heat'] : "",
                    "zh" => isset($item['zh']) ? true : false
                );
            }
        }
    } catch (Exception $e) {
        // 抓取失败，返回空
    }

    return $hotsearchData;
}

function formatHotsearchData($hotsearchData) {
    // 保留翻译逻辑：非中文条目先翻译
    $needTranslate = array();
    foreach ($hotsearchData as $i => $item) {
        if (!isset($item['zh']) || !$item['zh']) {
            $needTranslate[] = $i;
        }
    }
    $translated = translateTitles($hotsearchData, $needTranslate);

    $items = array();
    foreach ($hotsearchData as $i => $item) {
        $items[] = array(
            'title' => (isset($translated[$i]) && !empty($translated[$i])) ? $translated[$i] : $item['title'],
            'heat'  => isset($item['heat']) ? $item['heat'] : '',
            'url'   => isset($item['url']) ? $item['url'] : '',
        );
    }
    require_once __DIR__ . '/../sql/article_writer.php';
    return writeArticle('国际新闻', $items);
}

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
    $author = "国际新闻小编";
    $tags = "国际新闻,全球热点";
    $category = "国际新闻";
    $user_id = 51; // 使用指定的账号ID 16
    $created_at = date('Y-m-d H:i:s');

    // 强制连接使用 utf8mb4
    try { $pdo->exec("SET NAMES utf8mb4"); } catch (Exception $e) {}

    // 清洗内容中的非法 UTF-8 字节
    if (function_exists('mb_convert_encoding')) {
        $content = mb_convert_encoding($content, 'UTF-8', 'UTF-8');
    }
    $content = preg_replace('/[^\x{0000}-\x{10FFFF}]/u', '', $content);
    $content = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $content);

    $sql = "INSERT INTO articles (title, content, author, tags, category, user_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array($title, $content, $author, $tags, $category, $user_id, $created_at));
    Cache::forget('articles:*');

    return $pdo->lastInsertId();
}
?>