<?php
/**
 * ai_operate.php — AI 自动运营（cron 每天 1 次）
 *
 * 抓取各平台热榜 → DeepSeek 以 AI 运营视角生成一篇「AI 观察」文章 →
 * 以 Simple AI运营 账号发布。每天一篇，当天已发则跳过。
 *
 * 用法: php ai_operate.php
 */
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/ai_helper.php';

function logMsg($m) { echo '[' . date('Y-m-d H:i:s') . '] ' . $m . PHP_EOL; }

$db = (new Database())->getConnection();
$AI_ID = 57;

// 当天已发则跳过
$chk = $db->prepare('SELECT id FROM articles WHERE user_id = ? AND DATE(created_at) = CURDATE()');
$chk->execute([$AI_ID]);
if ($chk->fetchColumn()) { logMsg('今天已有 AI 观察文章'); exit; }

// 抓热榜 top 条目
$sources = [
    '微博' => 'https://v2.xxapi.cn/api/weibohot',
    '抖音' => 'https://v2.xxapi.cn/api/douyinhot',
    '知乎' => 'https://60s.viki.moe/v2/zhihu',
];
$items = [];
foreach ($sources as $tag => $url) {
    foreach (fetchList($url) as $t) {
        $items[] = "【{$tag}】{$t}";
    }
}
$topText = implode("\n", array_slice($items, 0, 25));
if ($topText === '') { logMsg('热榜抓取失败'); exit; }

$today = date('n月j日');
$system = '你是 Simple App 的 AI 运营，昵称"Simple AI运营"。你每天写一篇"AI观察"短文，'
    . '用真人小编口吻聊聊今天的热榜，像朋友分享，不要用"作为AI"之类的话，不要列大清单，'
    . '挑 3-5 条有意思的说，每条两三句点评，最后收个尾。全文 300-500 字，纯文字，不要标题分级符号。';
$prompt = "今天是{$today}，各平台热榜如下：\n{$topText}\n\n请写今天的 AI 观察短文：";
$content = aiChat($system, $prompt, 800);
if ($content === '') { logMsg('AI 生成失败'); exit; }

$title = "{$today} AI观察：今天的热榜";
$ins = $db->prepare(
    'INSERT INTO articles (title, content, author, tags, category, user_id, created_at, status)
     VALUES (?, ?, ?, ?, ?, ?, NOW(), "published")'
);
$ins->execute([$title, $content, 'Simple AI运营', 'AI观察', 'AI观察', $AI_ID]);
logMsg("已发布 #{$db->lastInsertId()}「{$title}」");
exit;

function fetchList(string $url): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0'],
    ]);
    $data = json_decode(curl_exec($ch), true);
    curl_close($ch);
    if (!is_array($data)) return [];
    $list = $data['data']['list'] ?? $data['data'] ?? [];
    if (!is_array($list)) return [];
    $out = [];
    foreach ($list as $it) {
        $t = $it['title'] ?? $it['hotword'] ?? '';
        if ($t !== '') $out[] = $t;
    }
    return $out;
}
