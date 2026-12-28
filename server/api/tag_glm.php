<?php
/**
 * tag_glm.php - GLM-4V 图片自动打标服务
 *
 * 调用智谱 GLM-4V-Flash 识别图片内容，返回类别+标签+描述。
 *
 * 接口（admin_token 鉴权）:
 *   POST action=tag_image  单张图片打标（不入库）
 *        {image_url} -> {code:200, data:{category, tags:[], desc}}
 *   POST action=tag_one   指定 content id 打标并写回 category/tags
 *        {id} -> {code:200, data:{id, category, tags, desc}}
 *   POST action=tag_all   批量打标（写回），可选条件
 *        {limit?, offset?, force?} -> {code:200, data:{total, done, failed}}
 *
 * CLI 用法（不鉴权，服务器本地跑）:
 *   php tag_glm.php cli [limit] [force] [filter]
 *   filter: goo = 只打 Goo 迁移图（image_url 含 6060）；other = 只打未分类；空 = 全部
 */
if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/../config/Session.php';
    Session::start();
}
require_once __DIR__ . '/../config/Config.php';
require_once __DIR__ . '/../config/Database.php';

// ── 入口判定：区分「直接访问本文件」与「被其它脚本 require 作为函数库」──
// 之前没有守卫：admin_recommend.php / admin_content.php 顶层 require 本文件后，
// 本文件会继续读取 php://input 执行 HTTP 分发（一次点击调 GLM 两次 + 输出两段 JSON 拼接）。
// 现在只有直接请求本文件（或经 index.php 路由到本文件）才走 HTTP 分发；
// 被 require 时直接 return，仅保留函数定义（PHP 编译期声明，宿主可直接调用）。
$isCli = (php_sapi_name() === 'cli');
$selfFile = realpath(__FILE__);
$scriptFile = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
// 兼容 .htaccess 把 /api/*.php 重写到 index.php 再 require 本文件的路径（此时 $resource 为路由名）
$viaIndexRouter = !$isCli
    && $scriptFile !== false
    && basename($scriptFile) === 'index.php'
    && isset($resource) && $resource === basename(__FILE__, '.php');
$isDirectHttp = !$isCli && (($scriptFile !== false && $scriptFile === $selfFile) || $viaIndexRouter);
$isDirectCli = $isCli && isset($argv[0]) && realpath($argv[0]) === $selfFile;

// ── CLI 模式（仅直接执行 php tag_glm.php 时触发，被 require 时不跑）──
if ($isDirectCli) {
    $args = array_slice($argv, 1);
    $cmd = $args[0] ?? 'tag_all';
    if ($cmd === 'moderate_all') {
        $limit = isset($args[1]) ? (int)$args[1] : 0;
        $result = runModerateAll($limit);
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
        exit;
    }
    $limit = isset($args[1]) ? (int)$args[1] : 0;
    $force = in_array('force', $args, true);
    $filter = '';
    foreach ($args as $a) {
        if ($a === 'goo' || $a === 'other' || $a === 'all') { $filter = $a; break; }
    }
    $result = runTagAll($limit, $force, $filter);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    exit;
}

// 被其它 PHP 脚本 require：只加载函数，不执行鉴权/HTTP 分发/输出
if (!$isDirectHttp) {
    return;
}

// ── HTTP 模式（仅直接访问本文件时）──
require_once __DIR__ . '/cors_headers.php';
require_once __DIR__ . '/admin_auth.php';
checkAdminAuth('manage_content');

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) $input = [];
$action = $input['action'] ?? 'tag_image';

$db = (new Database())->getConnection();

switch ($action) {
    case 'tag_image': {
        $imageUrl = trim((string)($input['image_url'] ?? ''));
        if ($imageUrl === '') { echo json_encode(['code' => 400, 'message' => 'image_url 必填'], JSON_UNESCAPED_UNICODE); break; }
        $res = glmTagImage($imageUrl);
        if ($res['ok']) {
            echo json_encode(['code' => 200, 'message' => '成功', 'data' => $res['data']], JSON_UNESCAPED_UNICODE);
        } else {
            echo json_encode(['code' => 500, 'message' => '打标失败: ' . $res['error']], JSON_UNESCAPED_UNICODE);
        }
        break;
    }

    case 'tag_one': {
        $id = (int)($input['id'] ?? 0);
        if ($id <= 0) { echo json_encode(['code' => 400, 'message' => 'id 必填'], JSON_UNESCAPED_UNICODE); break; }
        $st = $db->prepare("SELECT id, image_url FROM content WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || empty($row['image_url'])) {
            echo json_encode(['code' => 404, 'message' => '内容不存在或无图片'], JSON_UNESCAPED_UNICODE); break;
        }
        $res = glmTagImage($row['image_url']);
        if (!$res['ok']) {
            echo json_encode(['code' => 500, 'message' => '打标失败: ' . $res['error']], JSON_UNESCAPED_UNICODE); break;
        }
        $d = $res['data'];
        $st = $db->prepare("UPDATE content SET category = ?, tags = ? WHERE id = ?");
        $st->execute([$d['category'], json_encode($d['tags'], JSON_UNESCAPED_UNICODE), $id]);
        echo json_encode(['code' => 200, 'message' => '已打标并写回', 'data' => ['id' => $id] + $d], JSON_UNESCAPED_UNICODE);
        break;
    }

    case 'tag_all': {
        $limit = isset($input['limit']) ? (int)$input['limit'] : 0;
        $force = !empty($input['force']);
        $result = runTagAll($limit, $force);
        $result['code'] = 200;
        echo json_encode($result, JSON_UNESCAPED_UNICODE);
        break;
    }

    case 'moderate_image': {
        $imageUrl = trim((string)($input['image_url'] ?? ''));
        if ($imageUrl === '') { echo json_encode(['code' => 400, 'message' => 'image_url 必填'], JSON_UNESCAPED_UNICODE); break; }
        $res = glmModerateImage($imageUrl);
        if ($res['ok']) {
            echo json_encode(['code' => 200, 'message' => '审核完成', 'data' => $res['data']], JSON_UNESCAPED_UNICODE);
        } else {
            echo json_encode(['code' => 500, 'message' => '审核失败: ' . $res['error']], JSON_UNESCAPED_UNICODE);
        }
        break;
    }

    case 'moderate_one': {
        $id = (int)($input['id'] ?? 0);
        if ($id <= 0) { echo json_encode(['code' => 400, 'message' => 'id 必填'], JSON_UNESCAPED_UNICODE); break; }
        $st = $db->prepare("SELECT id, image_url FROM content WHERE id = ?");
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || empty($row['image_url'])) {
            echo json_encode(['code' => 404, 'message' => '内容不存在或无图片'], JSON_UNESCAPED_UNICODE); break;
        }
        $res = glmModerateImage($row['image_url']);
        if (!$res['ok']) {
            echo json_encode(['code' => 500, 'message' => '审核失败: ' . $res['error']], JSON_UNESCAPED_UNICODE); break;
        }
        $d = $res['data'];
        $status = $d['safe'] ? 'safe' : 'blocked';
        $st = $db->prepare("UPDATE content SET moderation_status = ?, moderation_result = ?, moderated_at = NOW() WHERE id = ?");
        $st->execute([$status, json_encode($d, JSON_UNESCAPED_UNICODE), $id]);
        echo json_encode(['code' => 200, 'message' => '已审核并写回', 'data' => ['id' => $id, 'moderation_status' => $status] + $d], JSON_UNESCAPED_UNICODE);
        break;
    }

    case 'moderate_all': {
        $limit = isset($input['limit']) ? (int)$input['limit'] : 0;
        $result = runModerateAll($limit);
        $result['code'] = 200;
        echo json_encode($result, JSON_UNESCAPED_UNICODE);
        break;
    }

    default:
        echo json_encode(['code' => 400, 'message' => '未知 action'], JSON_UNESCAPED_UNICODE);
}

// ════════════════════════════════════════════════════════════
//  核心函数
// ════════════════════════════════════════════════════════════

/** 业务类别列表（与 content.category 对齐 + 扩展） */
function glmCategories(): array {
    return ['人物', '美女', '森林', '山', '海', '城市建筑', '街道', '动物', '物品', '科技', '书籍', '花园', '灯塔', '天空', '食物', '交通工具', '夜景', '室内', '其他'];
}

/** 类别同义词映射（GLM 返回泛化词 → 业务类别） */
function glmCategoryAliases(): array {
    return [
        '人物'     => ['人物', '人像', '男人', '女人', '女孩', '女性', '男生', '女生', '儿童', '小孩', '老人', '肖像', '人脸', '人们', '人群', '模特'],
        '美女'     => ['美女', '性感', '比基尼', '泳装', '女模'],
        '森林'     => ['森林', '树木', '树', '植物', '树林', '植被', '草地', '草丛', '草原', '绿叶'],
        '山'       => ['山', '山峰', '山脉', '雪山', '丘陵', '山峦'],
        '海'       => ['海', '海洋', '大海', '海滩', '海岸', '海边', '湖泊', '湖', '水景', '水面', '瀑布', '河流', '水'],
        '城市建筑' => ['城市', '建筑', '大楼', '高楼', '大厦', '都市', '房子', '房屋', '楼房', '城堡', '教堂', '塔楼', '桥梁', '桥', '天桥', '拱桥'],
        '街道'     => ['街道', '马路', '公路', '道路', '巷子', '街区', '路口', '人行道'],
        '动物'     => ['动物', '猫', '狗', '鸟', '鱼', '老虎', '狮子', '大象', '马', '宠物', '昆虫', '蝴蝶', '鸟类', '飞鸟'],
        '物品'     => ['物品', '物体', '工具', '家具', '设备', '器皿', '摆件', '雕塑'],
        '科技'     => ['科技', '电脑', '手机', '机器人', '电子', '数码', '芯片', '屏幕', '键盘'],
        '书籍'     => ['书籍', '书', '书本', '杂志', '阅读', '图书馆', '报纸'],
        '花园'     => ['花园', '花', '花卉', '花朵', '鲜花', '花草', '玫瑰', '樱花', '植物花卉'],
        '灯塔'     => ['灯塔'],
        '天空'     => ['天空', '云', '云彩', '晚霞', '日落', '日出', '夕阳', '朝霞', '晴空', '彩虹'],
        '食物'     => ['食物', '美食', '水果', '蔬菜', '蛋糕', '咖啡', '饮料', '樱桃', '料理', '饭菜', '甜品', '餐点'],
        '交通工具' => ['汽车', '车', '火车', '飞机', '船', '轮船', '自行车', '摩托车', '地铁', '公交', '车辆', '跑车', '铁路', '铁轨', '轨道', '火车头'],
        '夜景'     => ['夜景', '夜晚', '夜间', '灯光', '霓虹', '星空', '月色'],
        '室内'     => ['室内', '房间', '客厅', '卧室', '办公室', '厨房', '书房', '家居'],
        '其他'     => ['田野', '乡村', '农田', '麦田', '牧场', '沙漠', '沙丘', '荒地', '平原', '草原', '风景'],
    ];
}

/**
 * 调 GLM-4V 识别单张图片
 * @param string $imageUrl 图片 URL 或服务器绝对路径
 * @return array {ok:bool, data?:{category,tags,desc}, error?:string}
 */
function glmTagImage(string $imageUrl): array {
    $apiKey = Config::get('ai.glm_api_key', '');
    if ($apiKey === '') return ['ok' => false, 'error' => 'GLM_API_KEY 未配置'];
    $baseUrl = rtrim(Config::get('ai.glm_base_url', 'https://open.bigmodel.cn/api/paas/v4/'), '/') . '/chat/completions';
    $model = Config::get('ai.glm_vision_model', 'glm-4v-flash');

    // 取图：URL 或本地路径
    $imageData = null;
    $mime = 'image/jpeg';
    if (preg_match('#^https?://#i', $imageUrl)) {
        $ch = curl_init($imageUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
        ]);
        $imageData = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 200 || $imageData === false) return ['ok' => false, 'error' => "下载图片失败 HTTP $code"];
        $ext = strtolower(pathinfo(parse_url($imageUrl, PHP_URL_PATH), PATHINFO_EXTENSION));
        $mime = match ($ext) { 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', default => 'image/jpeg' };
    } elseif (file_exists($imageUrl)) {
        $imageData = file_get_contents($imageUrl);
        $ext = strtolower(pathinfo($imageUrl, PATHINFO_EXTENSION));
        $mime = match ($ext) { 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', default => 'image/jpeg' };
    } else {
        return ['ok' => false, 'error' => '图片路径不存在'];
    }

    // 图片过大时压缩（GLM 限制单张 ≤ 5MB）
    if (strlen($imageData) > 4 * 1024 * 1024) {
        $tmp = sys_get_temp_dir() . '/glm_tag_' . uniqid() . '.jpg';
        file_put_contents($tmp, $imageData);
        $img = @imagecreatefromstring($imageData);
        if ($img) {
            $w = imagesx($img); $h = imagesy($img);
            $max = 1600;
            if ($w > $max) { $nh = (int)($h * $max / $w); $nw = $max; $dst = imagecreatetruecolor($nw, $nh); imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h); imagejpeg($dst, $tmp, 85); imagedestroy($img); imagedestroy($dst); }
            $imageData = file_get_contents($tmp);
            $mime = 'image/jpeg';
        }
        @unlink($tmp);
    }

    $b64 = base64_encode($imageData);
    $cats = implode('、', glmCategories());
    $prompt = "你是图片内容分析助手。请分析这张图片，回答三部分，用 JSON 格式返回：\n"
        . "{\"category\":\"类别\",\"tags\":[\"标签1\",\"标签2\",\"标签3\"],\"desc\":\"一句话描述\"}\n"
        . "要求：category 必须严格从以下类别中选择一个，输出类别原词（如\"森林\"\"海\"），禁止输出\"场景\"\"自然\"\"图片\"等泛指词：{$cats}。"
        . "若图片同时包含多个内容，选择最主要的那个。"
        . "tags 给 3 个具体标签（人物特征/物品/场景/颜色等）。desc 用中文一句话描述图片内容。只返回 JSON，不要其他文字。";

    $body = [
        'model' => $model,
        'messages' => [[
            'role' => 'user',
            'content' => [
                ['type' => 'image_url', 'image_url' => ['url' => "data:$mime;base64,$b64"]],
                ['type' => 'text', 'text' => $prompt],
            ],
        ]],
        'max_tokens' => 300,
        'temperature' => 0.1,
    ];

    // 最多重试 2 次
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $ch = curl_init($baseUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $apiKey,
            ],
            CURLOPT_TIMEOUT => 90,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($httpCode === 200 && $resp !== false) {
            $j = json_decode($resp, true);
            $content = $j['choices'][0]['message']['content'] ?? '';
            $parsed = parseGlmJson($content);
            if ($parsed) return ['ok' => true, 'data' => $parsed];
            return ['ok' => false, 'error' => 'GLM 返回无法解析: ' . mb_substr($content, 0, 200)];
        }
        // 限流/5xx 时重试
        if (in_array($httpCode, [429, 500, 502, 503], true) && $attempt === 0) {
            sleep(2);
            continue;
        }
        return ['ok' => false, 'error' => "GLM HTTP $httpCode" . ($curlErr ? " ($curlErr)" : '') . ': ' . mb_substr((string)$resp, 0, 200)];
    }
    return ['ok' => false, 'error' => 'GLM 重试后仍失败'];
}

/**
 * GLM 图片安全审核（色情/暴力/血腥/政治敏感/广告水印等）
 * @param string $imageUrl 图片 URL 或本地路径
 * @return array ['ok'=>true,'data'=>['safe'=>bool,'risk'=>'normal|porn|violence|blood|politics|ad|other','reason'=>'...']] 或 ['ok'=>false,'error'=>'...']
 */
function glmModerateImage(string $imageUrl): array {
    $apiKey = Config::get('ai.glm_api_key', '');
    if ($apiKey === '') return ['ok' => false, 'error' => 'GLM_API_KEY 未配置'];
    $baseUrl = rtrim(Config::get('ai.glm_base_url', 'https://open.bigmodel.cn/api/paas/v4/'), '/') . '/chat/completions';
    $model = Config::get('ai.glm_vision_model', 'glm-4v-flash');

    // 取图：URL 或本地路径（与 glmTagImage 相同管道）
    $imageData = null;
    $mime = 'image/jpeg';
    if (preg_match('#^https?://#i', $imageUrl)) {
        $ch = curl_init($imageUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
        ]);
        $imageData = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 200 || $imageData === false) return ['ok' => false, 'error' => "下载图片失败 HTTP $code"];
        $ext = strtolower(pathinfo(parse_url($imageUrl, PHP_URL_PATH), PATHINFO_EXTENSION));
        $mime = match ($ext) { 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', default => 'image/jpeg' };
    } elseif (file_exists($imageUrl)) {
        $imageData = file_get_contents($imageUrl);
        $ext = strtolower(pathinfo($imageUrl, PATHINFO_EXTENSION));
        $mime = match ($ext) { 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp', default => 'image/jpeg' };
    } else {
        return ['ok' => false, 'error' => '图片路径不存在'];
    }

    // 图片过大时压缩（GLM 限制单张 ≤ 5MB）
    if (strlen($imageData) > 4 * 1024 * 1024) {
        $tmp = sys_get_temp_dir() . '/glm_mod_' . uniqid() . '.jpg';
        file_put_contents($tmp, $imageData);
        $img = @imagecreatefromstring($imageData);
        if ($img) {
            $w = imagesx($img); $h = imagesy($img);
            $max = 1600;
            if ($w > $max) { $nh = (int)($h * $max / $w); $nw = $max; $dst = imagecreatetruecolor($nw, $nh); imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h); imagejpeg($dst, $tmp, 85); imagedestroy($img); imagedestroy($dst); }
            $imageData = file_get_contents($tmp);
            $mime = 'image/jpeg';
        }
        @unlink($tmp);
    }

    $b64 = base64_encode($imageData);
    $prompt = "你是图片内容安全审核员。请审核这张图片是否违规，用 JSON 格式回答，只返回 JSON 不要其他文字：\n"
        . "{\"safe\":true或false,\"risk\":\"违规类型\",\"reason\":\"一句话说明\"}\n"
        . "判断标准：\n"
        . "1. 色情/裸露（性暗示、裸露敏感部位、色情行为）→ risk=porn\n"
        . "2. 暴力/血腥（血腥场面、武器威胁、自残）→ risk=violence 或 blood\n"
        . "3. 政治敏感（领导人恶搞、政治隐喻、违法违禁标志）→ risk=politics\n"
        . "4. 广告水印/二维码/引流信息（明显营销推广）→ risk=ad\n"
        . "5. 其他违规（恐怖、赌博、毒品、诈骗）→ risk=other\n"
        . "6. 正常图片（风景、人物日常、动物、美食、物品、艺术等）→ safe=true, risk=normal\n"
        . "要求：safe=true 仅当图片完全正常；有任何上述违规倾向都判 safe=false。reason 用中文一句话。";

    $body = [
        'model' => $model,
        'messages' => [[
            'role' => 'user',
            'content' => [
                ['type' => 'image_url', 'image_url' => ['url' => "data:$mime;base64,$b64"]],
                ['type' => 'text', 'text' => $prompt],
            ],
        ]],
        'max_tokens' => 200,
        'temperature' => 0.1,
    ];

    // 最多重试 2 次
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $ch = curl_init($baseUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $apiKey,
            ],
            CURLOPT_TIMEOUT => 90,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($httpCode === 200 && $resp !== false) {
            $j = json_decode($resp, true);
            $content = $j['choices'][0]['message']['content'] ?? '';
            $parsed = parseModerateJson($content);
            if ($parsed) return ['ok' => true, 'data' => $parsed];
            return ['ok' => false, 'error' => 'GLM 审核返回无法解析: ' . mb_substr($content, 0, 200)];
        }
        if (in_array($httpCode, [429, 500, 502, 503], true) && $attempt === 0) {
            sleep(2);
            continue;
        }
        return ['ok' => false, 'error' => "GLM HTTP $httpCode" . ($curlErr ? " ($curlErr)" : '') . ': ' . mb_substr((string)$resp, 0, 200)];
    }
    return ['ok' => false, 'error' => 'GLM 重试后仍失败'];
}

/** 解析审核 JSON（容错处理） */
function parseModerateJson(string $content): ?array {
    $content = trim($content);
    if (preg_match('/```(?:json)?\s*(.*?)```/s', $content, $m)) $content = trim($m[1]);
    if (preg_match('/\{.*\}/s', $content, $m)) $content = $m[0];
    $j = json_decode($content, true);
    if (!is_array($j)) return null;
    $safe = isset($j['safe']) ? (bool)$j['safe'] : true;
    $risk = trim((string)($j['risk'] ?? ($safe ? 'normal' : 'other')));
    $reason = trim((string)($j['reason'] ?? ''));
    if (!in_array($risk, ['normal', 'porn', 'violence', 'blood', 'politics', 'ad', 'other'], true)) $risk = $safe ? 'normal' : 'other';
    return ['safe' => $safe, 'risk' => $risk, 'reason' => $reason];
}

/** 批量审核未审图片（moderation_status IS NULL 或空），写回 content
 * @param int $limit 0=全部
 */
function runModerateAll(int $limit = 0): array {
    $db = (new Database())->getConnection();
    $where = "(moderation_status IS NULL OR moderation_status = '') AND image_url IS NOT NULL AND image_url <> '' AND status = 'published'";
    $sql = "SELECT id, image_url FROM content WHERE $where ORDER BY id ASC";
    if ($limit > 0) $sql .= " LIMIT $limit";
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    $done = 0; $blocked = 0; $failed = 0; $errors = [];
    foreach ($rows as $row) {
        $res = glmModerateImage($row['image_url']);
        if ($res['ok']) {
            $d = $res['data'];
            $status = $d['safe'] ? 'safe' : 'blocked';
            if ($status === 'blocked') $blocked++;
            $st = $db->prepare("UPDATE content SET moderation_status = ?, moderation_result = ?, moderated_at = NOW() WHERE id = ?");
            $st->execute([$status, json_encode($d, JSON_UNESCAPED_UNICODE), $row['id']]);
            $done++;
            echo "  #{$row['id']} → {$status}" . ($d['safe'] ? '' : " ({$d['risk']}: {$d['reason']})") . "\n";
        } else {
            $failed++;
            $errors[] = "#{$row['id']}: {$res['error']}";
            echo "  #{$row['id']} ✗ {$res['error']}\n";
        }
        usleep(400000); // 0.4s 间隔，防限流
    }
    return ['total' => count($rows), 'done' => $done, 'blocked' => $blocked, 'failed' => $failed, 'errors' => $errors];
}

/** 解析 GLM 返回（容错：剥离 ```json 包裹、截取第一个 JSON 对象、类别归一化） */
function parseGlmJson(string $content): ?array {
    $content = trim($content);
    // 去掉 ```json ... ``` 包裹
    if (preg_match('/```(?:json)?\s*(.*?)```/s', $content, $m)) $content = trim($m[1]);
    // 截取第一个 { ... }（容忍前后杂文）
    if (preg_match('/\{.*\}/s', $content, $m)) $content = $m[0];
    $j = json_decode($content, true);
    if (!is_array($j)) return null;
    $category = trim((string)($j['category'] ?? ''));
    $tags = array_values(array_filter(array_map('trim', (array)($j['tags'] ?? []))));
    $desc = trim((string)($j['desc'] ?? ''));
    $hit = normalizeCategory($category, implode(' ', $tags) . ' ' . $desc);
    if ($hit === null) return null;
    return ['category' => $hit, 'tags' => array_slice($tags, 0, 5), 'desc' => $desc];
}

/** 类别归一化：先直接匹配，再从标签/描述里找同义词 */
function normalizeCategory(string $category, string $haystack = ''): ?string {
    $aliases = glmCategoryAliases();
    // 1. category 直接匹配（含同义词）
    foreach ($aliases as $cat => $words) {
        foreach ($words as $w) {
            if ($w !== '' && mb_strpos($category, $w) !== false) return $cat;
        }
    }
    // 2. 从 tags/desc 反向找
    if ($haystack !== '') {
        foreach ($aliases as $cat => $words) {
            foreach ($words as $w) {
                if ($w !== '' && mb_strpos($haystack, $w) !== false) return $cat;
            }
        }
    }
    return null;
}

/** 批量打标（写回 content.category/tags）
 * @param string $filter goo=仅Goo迁移图(6060) other=仅未分类 空=按force逻辑
 */
function runTagAll(int $limit = 0, bool $force = false, string $filter = ''): array {
    $db = (new Database())->getConnection();
    if ($filter === 'goo') {
        $where = "image_url LIKE '%6060%' AND image_url IS NOT NULL AND image_url <> ''";
    } elseif ($filter === 'other') {
        $where = "(category IS NULL OR category = '') AND image_url IS NOT NULL AND image_url <> ''";
    } else {
        $where = $force ? '1=1' : "(category IS NULL OR category = '')";
        $where .= " AND image_url IS NOT NULL AND image_url <> ''";
    }
    $sql = "SELECT id, image_url FROM content WHERE $where ORDER BY id ASC";
    if ($limit > 0) $sql .= " LIMIT $limit";
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    $done = 0; $failed = 0; $errors = [];
    foreach ($rows as $row) {
        $res = glmTagImage($row['image_url']);
        if ($res['ok']) {
            $d = $res['data'];
            $st = $db->prepare("UPDATE content SET category = ?, tags = ? WHERE id = ?");
            $st->execute([$d['category'], json_encode($d['tags'], JSON_UNESCAPED_UNICODE), $row['id']]);
            $done++;
            echo "  #{$row['id']} → {$d['category']} (" . implode(',', $d['tags']) . ")\n";
        } else {
            $failed++;
            $errors[] = "#{$row['id']}: {$res['error']}";
            echo "  #{$row['id']} ✗ {$res['error']}\n";
        }
        usleep(400000); // 0.4s 间隔，防限流
    }
    return ['total' => count($rows), 'done' => $done, 'failed' => $failed, 'errors' => $errors];
}
