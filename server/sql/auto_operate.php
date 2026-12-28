<?php
/**
 * auto_operate.php — 自主运营脚本（全自动，无人干预）
 *
 * 三个职责，按序执行：
 * 1. 去重清理：小编账号同一天同标题的重复文章只留最新（爬虫每小时发一次，一天会积 24 条重复）
 * 2. 每日精选：抓取各平台热榜 → 按热度排序取 TOP 10 → 「内容运营」发布今日运营精选
 * 3. 健康补发：检查每个标签今天有无新文章，没有则抓取补发到对应小编账号
 *
 * 用法: php auto_operate.php
 */
require __DIR__ . '/../config/Database.php';

$db = new Database();
$pdo = $db->getConnection();

$OP_ID = 56;                 // 运营账号 id
$TAGS = [
    '微博' => ['weibo_editor',    'https://v2.xxapi.cn/api/weibohot',  'xxapi'],
    '抖音' => ['douyin_editor',   'https://v2.xxapi.cn/api/douyinhot', 'xxapi'],
    '头条' => ['toutiao_editor',  'https://60s.viki.moe/v2/toutiao',   'viki'],
    '知乎' => ['zhihu_editor',    'https://60s.viki.moe/v2/zhihu',     'viki'],
    '小红书' => ['rednote_editor', 'https://60s.viki.moe/v2/rednote',  'viki'],
    '国际新闻' => ['intl_editor', 'http://YOUR_NEWS_SERVER_IP/intl_news.json','intl'],
    'HackerNews' => ['hn_editor', 'https://hn.algolia.com/api/v1/search?tags=front_page&hitsPerPage=20', 'hn'],
];
$EDITOR_IDS = [46, 47, 48, 49, 50, 51, 52, 53, 54, 55, $OP_ID];

/* ========== 1. 去重清理 ========== */
$dup = $pdo->prepare(
    'DELETE a1 FROM articles a1
     JOIN articles a2
       ON a1.user_id = a2.user_id
      AND a1.title = a2.title
      AND DATE(a1.created_at) = DATE(a2.created_at)
      AND a1.id < a2.id
     WHERE a1.user_id IN (' . implode(',', $EDITOR_IDS) . ')'
);
$dup->execute();
echo "1. 去重: 删除重复文章 {$dup->rowCount()} 篇\n";

/* ========== 2. 每日精选 ========== */
$all = [];
foreach ($TAGS as $tag => [$uname, $url, $type]) {
    foreach (fetchItems($url, $type) as $it) {
        $all[] = ['tag' => $tag, 'title' => $it['title'], 'heat' => parseHeat($it['heat']), 'url' => $it['url']];
    }
}
usort($all, fn($a, $b) => $b['heat'] <=> $a['heat']);
$top = array_slice($all, 0, 10);

// 去AI化生成器
require_once __DIR__ . '/article_writer.php';
[$title, $c] = writeArticle('运营精选', $top, 'pick');

// 当天已有精选则先删（每日一篇）
$del = $pdo->prepare('DELETE FROM articles WHERE user_id = ? AND category = ?');
$del->execute([$OP_ID, '运营精选']);
$ins = $pdo->prepare(
    'INSERT INTO articles (title, content, author, tags, category, user_id, created_at, status)
     VALUES (?, ?, ?, ?, ?, ?, NOW(), "published")'
);
$ins->execute([$title, $c, '内容运营', '运营精选', '运营精选', $OP_ID]);
echo "2. 精选: 发布 #{$pdo->lastInsertId()}「{$title}」（来源 {$top[0]['tag']} 等）\n";

/* ========== 3. 健康补发 ========== */
$n = 0;
foreach ($TAGS as $tag => [$uname, $url, $type]) {
    $st = $pdo->prepare('SELECT id, nickname FROM users WHERE username = ?');
    $st->execute([$uname]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    if (!$u) continue;

    $chk = $pdo->prepare('SELECT id FROM articles WHERE user_id = ? AND DATE(created_at) = CURDATE() LIMIT 1');
    $chk->execute([$u['id']]);
    if ($chk->fetchColumn()) continue; // 今天已有内容

    $items = fetchItems($url, $type);
    if (empty($items)) { echo "3. 补发: {$tag} 抓取失败跳过\n"; continue; }
    require_once __DIR__ . '/article_writer.php';
    [$t2, $c2] = writeArticle($tag, $items);
    $ins2 = $pdo->prepare(
        'INSERT INTO articles (title, content, author, tags, category, user_id, created_at, status)
         VALUES (?, ?, ?, ?, ?, ?, NOW(), "published")'
    );
    $ins2->execute([$t2, $c2, $u['nickname'], $tag . ',热点', $tag, $u['id']]);
    echo "3. 补发: {$tag} → {$u['nickname']} #{$pdo->lastInsertId()}\n";
    $n++;
}
echo ($n ? "3. 补发完成: 补发 {$n} 个标签" : "3. 补发: 所有标签今日均有内容，无需补发") . "\n";
echo "== 自主运营完成 ==\n";

/* ---------- 工具函数 ---------- */
function fetchItems(string $url, string $type): array {
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0'],
    ]);
    $data = json_decode(curl_exec($ch), true);
    curl_close($ch);
    if (!is_array($data)) return [];

    switch ($type) {
        case 'xxapi':
            $list = $data['data']['list'] ?? $data['data'] ?? [];
            break;
        case 'viki':
            $list = $data['data']['list'] ?? $data['data'] ?? [];
            break;
        case 'intl':
            $out = [];
            foreach (['bbc_cn', 'google_news', 'bbc'] as $k) {
                foreach (($data[$k] ?? []) as $it) {
                    $out[] = ['title' => $it['title'] ?? '', 'heat' => '', 'url' => $it['url'] ?? ''];
                }
            }
            return array_values(array_filter($out, fn($x) => $x['title'] !== ''));
        case 'hn':
            $out = [];
            foreach (($data['hits'] ?? []) as $it) {
                if (empty($it['title'])) continue;
                $out[] = ['title' => $it['title'], 'heat' => ($it['points'] ?? '') . ' points', 'url' => $it['url'] ?? ''];
            }
            return $out;
    }
    if (!is_array($list)) return [];
    $out = [];
    foreach ($list as $it) {
        $t = $it['title'] ?? $it['hotword'] ?? '';
        if (!$t) continue;
        $out[] = [
            'title' => $t,
            'heat'  => $it['hot'] ?? $it['hot_value'] ?? $it['hotvalue'] ?? '',
            'url'   => $it['url'] ?? '',
        ];
    }
    return $out;
}

function parseHeat($h): int {
    if (is_numeric($h)) return (int)$h;
    $h = str_replace(['万', 'w', 'W', 'points', ' '], ['0000', '0000', '0000', '', ''], (string)$h);
    return (int)filter_var($h, FILTER_SANITIZE_NUMBER_INT);
}
