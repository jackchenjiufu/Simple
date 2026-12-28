<?php
/**
 * publish_editors_news.php — 真实数据发布脚本（可复用）
 * 从各平台真实数据源抓取热搜/新闻，整理成文章，归属到对应编辑账号发布。
 *
 * 账号 → 标签 → 数据源：
 *   weibo_editor    微博      v2.xxapi.cn/api/weibohot
 *   douyin_editor   抖音      v2.xxapi.cn/api/douyinhot
 *   toutiao_editor  头条      60s.viki.moe/v2/toutiao
 *   zhihu_editor    知乎      60s.viki.moe/v2/zhihu
 *   rednote_editor  小红书    60s.viki.moe/v2/rednote
 *   jttoutiao_editor 今日头条 60s.viki.moe/v2/toutiao（错位取后半）
 *   intl_editor     国际新闻  YOUR_NEWS_SERVER_IP/intl_news.json
 *   hn_editor       HackerNews hn.algolia.com front_page
 *   notice_editor   公告      人工内容，跳过
 *   life_editor     生活      人工内容，跳过
 *
 * 用法:
 *   php publish_editors_news.php            # 全部可抓标签
 *   php publish_editors_news.php 微博 知乎  # 只抓指定标签
 *   php publish_editors_news.php --force    # 先清空本账号旧文再发
 */
require __DIR__ . '/../config/Database.php';

$db = new Database();
$pdo = $db->getConnection();

$force = in_array('--force', $argv);
$args = array_values(array_filter($argv, fn($a) => $a !== '--force'));
$only = array_slice($args, 1); // 指定标签列表

$cfg = [
    '微博'     => ['weibo_editor',    'https://v2.xxapi.cn/api/weibohot',        'xxapi'],
    '抖音'     => ['douyin_editor',   'https://v2.xxapi.cn/api/douyinhot',       'xxapi'],
    '头条'     => ['toutiao_editor',  'https://60s.viki.moe/v2/toutiao',         'viki'],
    '知乎'     => ['zhihu_editor',    'https://60s.viki.moe/v2/zhihu',           'viki'],
    '小红书'   => ['rednote_editor',  'https://60s.viki.moe/v2/rednote',         'viki'],
    '今日头条' => ['jttoutiao_editor','https://60s.viki.moe/v2/toutiao',         'viki_half'],
    '国际新闻' => ['intl_editor',     'YOUR_NEWS_SERVER_IP/intl_news.json',     'intl'],
    'HackerNews' => ['hn_editor',    'https://hn.algolia.com/api/v1/search?tags=front_page&hitsPerPage=20', 'hn'],
];

$targets = empty($only) ? array_keys($cfg) : array_values($only);

$total = 0;
foreach ($targets as $tag) {
    if (!isset($cfg[$tag])) { echo "!! 未知标签: {$tag}（可用: " . implode('/', array_keys($cfg)) . "）\n"; continue; }
    [$username, $url, $type] = $cfg[$tag];

    // 查账号
    $st = $pdo->prepare('SELECT id, nickname FROM users WHERE username = ?');
    $st->execute([$username]);
    $user = $st->fetch(PDO::FETCH_ASSOC);
    if (!$user) { echo "!! 账号 {$username} 不存在\n"; continue; }

    if ($force) {
        $del = $pdo->prepare('DELETE FROM articles WHERE user_id = ?');
        $del->execute([$user['id']]);
        echo "[force] {$tag}: 清空旧文 {$del->rowCount()} 篇\n";
    }

    // 抓取真实数据
    $items = fetchItems($url, $type, $tag);
    if (empty($items)) { echo "!! {$tag}: 抓取失败或无数据，跳过\n"; continue; }

    // 整理成文章（去AI化生成器）
    require_once __DIR__ . '/article_writer.php';
    [$title, $content] = writeArticle($tag, $items);

    // 发布（归属编辑账号）
    $ins = $pdo->prepare(
        'INSERT INTO articles (title, content, author, tags, category, user_id, created_at, status)
         VALUES (?, ?, ?, ?, ?, ?, NOW(), "published")'
    );
    $ins->execute([$title, $content, $user['nickname'], $tag . ',热点', $tag, $user['id']]);
    $aid = $pdo->lastInsertId();
    $total++;

    echo "✅ {$tag} → {$user['nickname']} 发布 #{$aid}（{$title}，{$items[0]['title']}… 共" . count($items) . "条）\n";
}

echo "完成: 共发布 {$total} 篇文章\n";

/* ---------- 抓取 ---------- */
function fetchItems(string $url, string $type, string $tag): array {
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64)'],
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);
    $data = json_decode($resp, true);
    if (!is_array($data)) return [];

    switch ($type) {
        case 'xxapi': // {code,data:[{title,hot,index,url}]} 或 {data:{list:[...]}}
            $list = $data['data']['list'] ?? $data['data'] ?? [];
            if (!is_array($list)) return [];
            $out = [];
            foreach ($list as $it) {
                $t = $it['title'] ?? $it['hotword'] ?? $it['word'] ?? '';
                if (!$t) continue;
                $out[] = [
                    'title' => $t,
                    'heat'  => $it['hot'] ?? $it['hotvalue'] ?? $it['hot_num'] ?? $it['num'] ?? '',
                    'url'   => $it['url'] ?? '',
                ];
            }
            return $out;

        case 'viki': // {data:[{title,hot_value,url}]} 或 {data:{list:[...]}}
            $list = $data['data']['list'] ?? $data['data'] ?? [];
            if (!is_array($list)) return [];
            $out = [];
            foreach ($list as $it) {
                $t = $it['title'] ?? $it['hotword'] ?? '';
                if (!$t) continue;
                $out[] = ['title' => $t, 'heat' => $it['hot_value'] ?? $it['hot'] ?? '', 'url' => $it['url'] ?? ''];
            }
            return $out;

        case 'viki_half': // 同 toutiao 源，取后半段避免与头条重复
            $list = $data['data']['list'] ?? $data['data'] ?? [];
            if (!is_array($list)) return [];
            $half = (int)floor(count($list) / 2);
            $list = array_slice($list, $half);
            $out = [];
            foreach ($list as $it) {
                $t = $it['title'] ?? $it['hotword'] ?? '';
                if (!$t) continue;
                $out[] = ['title' => $t, 'heat' => $it['hot_value'] ?? $it['hot'] ?? '', 'url' => $it['url'] ?? ''];
            }
            return $out;

        case 'intl': // {bbc_cn:[], google_news:[], bbc:[]}
            $out = [];
            foreach (['bbc_cn', 'google_news', 'bbc'] as $k) {
                foreach (($data[$k] ?? []) as $it) {
                    $out[] = ['title' => $it['title'] ?? '', 'heat' => '', 'url' => $it['url'] ?? ''];
                }
            }
            return array_values(array_filter($out, fn($x) => $x['title'] !== ''));

        case 'hn': // {hits:[{title,url,points}]}
            $out = [];
            foreach (($data['hits'] ?? []) as $it) {
                $t = $it['title'] ?? '';
                if (!$t) continue;
                $out[] = [
                    'title' => $t,
                    'heat'  => ($it['points'] ?? '') . ' points',
                    'url'   => $it['url'] ?? ('https://news.ycombinator.com/item?id=' . ($it['objectID'] ?? '')),
                ];
            }
            return $out;
    }
    return [];
}

/* ---------- 抓取 ---------- */
