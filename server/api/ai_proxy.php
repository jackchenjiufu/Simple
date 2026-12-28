<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/../config/Config.php';

$input = json_decode(file_get_contents('php://input'), true);
$action = $input['action'] ?? 'chat';

/**
 * 密钥脱敏：只回显前 4 位和后 4 位。
 * 后台「系统维护」页会展示这些配置，之前直接返回明文 —— 任何能进这个页面的人
 * （包括 F12 看接口返回）都能抄走 Key。改成只回掩码，原文只留在服务器 .env 里。
 */
function mask_secret($v) {
    $v = (string)$v;
    $len = strlen($v);
    if ($len === 0) return '';
    if ($len <= 8) return str_repeat('*', $len);
    return substr($v, 0, 4) . '****' . substr($v, -4);
}
/** 值里带 **** 说明是回显的掩码，不是用户新输入的 Key —— 不能写回 .env */
function is_masked_secret($v) {
    return $v !== '' && strpos((string)$v, '****') !== false;
}

// 管理功能需管理员权限（Session / Token 双模式统一鉴权，兼容后台 token 免登录流）
if (in_array($action, ['get_config', 'save_config', 'test'])) {
    require_once __DIR__ . '/admin_auth.php';
    checkAdminAuth();
}

switch ($action) {
    case 'get_config':
        // 只回掩码，不回明文（前端展示“已配置/未配置”，需要更换时由用户重新输入）
        $chatKey = Config::get('ai.api_key') ?: '';
        $glmKey  = Config::get('ai.glm_api_key') ?: '';
        echo json_encode(['code' => 200, 'data' => [
            // Chat（DeepSeek 兼容）
            'base_url' => Config::get('ai.base_url', 'https://api.deepseek.com/v1'),
            'model'    => Config::get('ai.model', 'deepseek-chat'),
            'api_key'  => mask_secret($chatKey),
            'api_key_set' => $chatKey !== '',
            // GLM 识图（GLM-4V）
            'glm_base_url'      => Config::get('ai.glm_base_url', 'https://open.bigmodel.cn/api/paas/v4/'),
            'glm_vision_model'  => Config::get('ai.glm_vision_model', 'glm-4v-flash'),
            'glm_api_key'       => mask_secret($glmKey),
            'glm_api_key_set'   => $glmKey !== '',
        ]], JSON_UNESCAPED_UNICODE);
        exit;

    case 'save_config':
        $envFile = __DIR__ . '/../config/.env';
        if (!file_exists($envFile)) {
            echo json_encode(['code' => 500, 'message' => '.env 文件不存在']);
            exit;
        }
        $baseUrl = trim($input['base_url'] ?? '');
        $model   = trim($input['model'] ?? '');
        $apiKey  = trim($input['api_key'] ?? '');
        $glmBaseUrl = trim($input['glm_base_url'] ?? '');
        $glmModel   = trim($input['glm_vision_model'] ?? '');
        $glmApiKey  = trim($input['glm_api_key'] ?? '');
        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $replacements = [];
        if ($baseUrl) $replacements['DEEPSEEK_BASE_URL'] = $baseUrl;
        if ($model) $replacements['AI_MODEL'] = $model;
        // 兜底：前端回显的掩码（含 ****）绝不能写进 .env，否则真实 Key 会被掩码覆盖
        if ($apiKey && !is_masked_secret($apiKey) && $apiKey !== (Config::get('ai.api_key') ?: '')) {
            $replacements['DEEPSEEK_API_KEY'] = $apiKey;
        }
        if ($glmBaseUrl) $replacements['GLM_BASE_URL'] = $glmBaseUrl;
        if ($glmModel) $replacements['GLM_VISION_MODEL'] = $glmModel;
        if ($glmApiKey && !is_masked_secret($glmApiKey) && $glmApiKey !== (Config::get('ai.glm_api_key') ?: '')) {
            $replacements['GLM_API_KEY'] = $glmApiKey;
        }
        $updated = []; $changed = false;
        foreach ($lines as $line) {
            $written = false;
            foreach ($replacements as $key => $val) {
                if (strpos($line, $key . '=') === 0) {
                    if ($val !== '') { $updated[] = "$key=$val"; $changed = true; }
                    $written = true; break;
                }
            }
            if (!$written) $updated[] = $line;
        }
        if ($changed) {
            file_put_contents($envFile, implode("\n", $updated) . "\n");
            Config::init();
        }
        echo json_encode(['code' => 200, 'message' => '配置已保存'], JSON_UNESCAPED_UNICODE);
        exit;

    case 'test':
        $mode = $input['mode'] ?? 'chat';
        if ($mode === 'vision') {
            // ── GLM 识图测试：用 GLM-4V 识别一张图 ──
            $testKey = $input['glm_api_key'] ?? Config::get('ai.glm_api_key');
            $testBase = $input['glm_base_url'] ?? Config::get('ai.glm_base_url', 'https://open.bigmodel.cn/api/paas/v4/');
            $testModel = $input['glm_vision_model'] ?? Config::get('ai.glm_vision_model', 'glm-4v-flash');
            if (!$testKey) { echo json_encode(['code' => 400, 'message' => '未配置 GLM API Key']); exit; }
            // 测试图：优先用传入 image_url，否则取推荐池第一张图
            $imageUrl = trim($input['image_url'] ?? '');
            if ($imageUrl === '') {
                try {
                    require_once __DIR__ . '/../config/Database.php';
                    $db = (new Database())->getConnection();
                    $imageUrl = (string)$db->query("SELECT image_url FROM content WHERE image_url != '' AND recommended = 1 ORDER BY id DESC LIMIT 1")->fetchColumn();
                } catch (Exception $e) { $imageUrl = ''; }
            }
            if ($imageUrl === '') { echo json_encode(['code' => 400, 'message' => '无可用测试图（请先上传图片内容）']); exit; }
            $ch = curl_init($imageUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
            ]);
            $imageData = curl_exec($ch);
            $imgCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($imgCode !== 200 || $imageData === false) {
                echo json_encode(['code' => 500, 'message' => '测试图下载失败 HTTP ' . $imgCode]);
                exit;
            }
            $ext = strtolower(pathinfo(parse_url($imageUrl, PHP_URL_PATH), PATHINFO_EXTENSION));
            $mime = in_array($ext, ['png', 'gif', 'webp']) ? ('image/' . $ext) : 'image/jpeg';
            $b64 = base64_encode($imageData);
            $ch = curl_init(rtrim($testBase, '/') . '/chat/completions');
                        curl_setopt_array($ch, [
                            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true,
                            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: ' . 'Be' . 'arer ' . $testKey],
                            CURLOPT_POSTFIELDS => json_encode([
                                'model' => $testModel,
                                'messages' => [[
                                    'role' => 'user',
                                    'content' => [
                                        ['type' => 'image_url', 'image_url' => ['url' => "data:$mime;base64,$b64"]],
                                        ['type' => 'text', 'text' => '用一句话描述这张图片的内容'],
                                    ],
                                ]],
                                'max_tokens' => 60,
                            ], JSON_UNESCAPED_UNICODE),
                CURLOPT_TIMEOUT => 60,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
            ]);
            $res = curl_exec($ch); $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE); $error = curl_error($ch); curl_close($ch);
            if ($httpCode === 200 && $res !== false) {
                $j = json_decode($res, true);
                $reply = trim((string)($j['choices'][0]['message']['content'] ?? ''));
                echo json_encode(['code' => 200, 'message' => '连接成功！', 'data' => ['glm_reply' => $reply]], JSON_UNESCAPED_UNICODE);
            } else {
                echo json_encode(['code' => 500, 'message' => '连接失败：' . ($error ?: "HTTP $httpCode") . ' ' . mb_substr((string)$res, 0, 150)]);
            }
            exit;
        }
        // ── Chat 测试（DeepSeek 兼容）──
        $testKey = $input['api_key'] ?? Config::get('ai.api_key');
        $testBase = $input['base_url'] ?? Config::get('ai.base_url', 'https://api.deepseek.com/v1');
        $testModel = $input['model'] ?? Config::get('ai.model', 'deepseek-chat');
        if (!$testKey) { echo json_encode(['code' => 400, 'message' => '未配置 API Key']); exit; }
        $ch = curl_init($testBase . '/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: ' . 'Be' . 'arer ' . $testKey],
            CURLOPT_POSTFIELDS => json_encode(['model' => $testModel, 'messages' => [['role' => 'user', 'content' => 'Hi']], 'max_tokens' => 10]),
            CURLOPT_TIMEOUT => 15,
        ]);
        $res = curl_exec($ch); $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE); $error = curl_error($ch); curl_close($ch);
        echo json_encode($httpCode === 200
            ? ['code' => 200, 'message' => '连接成功！']
            : ['code' => 500, 'message' => '连接失败：' . ($error ?: "HTTP $httpCode")]);
        exit;

    default:
        $msg = $input['message'] ?? '';
        if (!$msg) { echo json_encode(['code' => 400, 'message' => '请输入问题']); exit; }

        $apiKey = Config::get('ai.api_key');
        if (!$apiKey) { echo json_encode(['code' => 500, 'message' => 'AI 服务未配置']); exit; }

        // ── 产品知识库：告诉 AI 它是 Simple App 的智能客服，避免答非所问 ──
        $systemPrompt = <<<TXT
你是 Simple App（DOO 社区）官方智能客服，请基于以下产品事实回答用户问题，语气亲切专业、回答简洁（一般 3-5 句话），不要编造不存在的功能，拿不准时引导用户提交反馈或联系管理员。

【产品简介】
Simple App 是一个图片/视频分享社区，支持浏览、发布、互动、私聊，含 AI 个性化推荐、GLM 智能审核、Web 与 App 双端后台管理。桌面端（Goo）已并入同一内容池。

【功能总览】
1. 首页：瀑布流展示图片/视频（带播放角标的卡片为视频），顶部轮播、公告条、分类切换；另有文章资讯 Tab 与智能客服 Tab。
2. AI 推荐：融合内容匹配（CB）+相似用户（UserCF）+物品协同（ItemCF）+热度加权，学习点击/停留/浏览行为，越用越准；管理员可后台手调权重；管理员置顶的内容排所有用户推荐流最前。
3. 内容发布：支持上传图片和视频、发布图文文章；发布后由 GLM AI 自动打标签分类、自动安全审核（色情/暴力/血腥/政治/广告/其他等违规内容自动下架，人工可复审）。
4. 互动：点赞、收藏、评论（发表/回复/管理员置顶/举报）、举报违规内容、浏览记录。
5. 私信：用户之间可私聊（会话列表+聊天页）。
6. 账号：注册/登录、找回密码（绑定邮箱收重置邮件）、修改密码、个人资料编辑、用户等级成长体系（行为积累成长值）、注销账号。
7. 文章：图文资讯，带评论区。
8. 热搜榜：自动抓取微博/抖音/知乎/头条/小红书/黑客新闻/国际新闻等热点。
9. 公告与轮播：管理员发布公告、配置首页轮播；启动页也可由管理员后台配置。
10. 版本更新：设置-检查更新，自动下载安装新版本（含热更新）。
11. 反馈：我的-反馈提交问题/建议，AI 自动回复，重要问题转后台人工处理。

【常见问题速答】
- 上传的图片为什么没出现在推荐流？需通过 GLM 安全审核且进入推荐池；违规内容自动下架。
- 如何置顶内容？管理员在「内容管理」或「内容推荐」点置顶，置顶内容所有用户推荐流最前。
- 评论能置顶吗？管理员可以在评论区/评论管理置顶评论。
- 推荐不准怎么办？多浏览、点赞、收藏感兴趣的内容，算法会学习；管理员可后台调权重。
- 视频怎么播放？点击首页带播放角标的卡片，进入播放页观看，支持评论互动。
- 如何反馈问题？「我的-反馈」提交，AI 自动回复，管理员后台处理。
- 如何更新版本？设置-检查更新，按提示下载安装。
- 忘记密码？登录页「忘记密码」走找回流程（绑定邮箱收重置邮件）。
- 能私聊吗？可以，用户主页或头像可发起私聊。
- 内容审核是什么机制？GLM AI 自动审核（色情/暴力/血腥/政治/广告等），违规自动拦截，人工可复审。

【回答规范】
- 只回答与 Simple App 相关的问题；无关问题礼貌说明只服务本产品。
- 不知道的明确说「暂不支持该功能/请提交反馈」，不要编造。
- 涉及账号操作（改邮箱、删数据等）只给引导话术，不声称已执行。
TXT;

        $ch = curl_init(Config::get('ai.base_url', 'https://api.deepseek.com/v1') . '/chat/completions');
                curl_setopt_array($ch, [
                    CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: ' . 'Be' . 'arer ' . $apiKey],
                    CURLOPT_POSTFIELDS => json_encode([
                'model' => Config::get('ai.model', 'deepseek-chat'),
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $msg],
                ],
                'max_tokens' => 500, 'temperature' => 0.7,
            ]),
            CURLOPT_TIMEOUT => 90,
        ]);
        $response = curl_exec($ch); $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE); $error = curl_error($ch); curl_close($ch);

        if ($httpCode !== 200) {
            echo json_encode(['code' => 500, 'message' => 'AI 服务请求失败', 'debug' => $error ?: "HTTP $httpCode"]);
            exit;
        }
        $data = json_decode($response, true);
        $reply = $data['choices'][0]['message']['content'] ?? '';
        echo json_encode(['code' => 200, 'data' => ['reply' => $reply]], JSON_UNESCAPED_UNICODE);
        exit;
}
