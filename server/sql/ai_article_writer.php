<?php
/**
 * ai_article_writer.php — 热榜 AI 深写文章生成器（共享）
 *
 * 抓取到的热榜数据 → AI（DeepSeek→GLM 自动降级）以小编视角分析 → 写成真人风格深度文章。
 * 覆盖全天热榜（中午/下午两个时段各一次）。
 *
 * 战略：优先 AI 深写；AI 调用失败时回退到去AI化模板 writeArticle()，
 * 保证每时段都有内容，绝不因 AI 故障断更。
 *
 * 用法:
 *   require_once __DIR__ . '/../sql/ai_article_writer.php';
 *   [$title, $content] = aiWriteHotArticle('微博', $items);
 *
 *   $items = [ ['title'=>, 'heat'=>, 'url'=>], ... ]
 */
require_once __DIR__ . '/ai_helper.php';
require_once __DIR__ . '/article_writer.php';

/**
 * 深写热榜文章（AI 优先，模板兜底）
 * @param string $tag 平台中文名，如 微博/抖音/头条...
 * @param array  $items 热榜条目
 * @return array [title, content]
 */
function aiWriteHotArticle(string $tag, array $items): array {
    // 时段判断：中午(11-14)=午间速览，其余=晚间速览
    $h = (int)date('H');
    $slot = ($h >= 11 && $h <= 14) ? '午间' : '晚间';
    $today = date('n月j日');

    // 取 top 8 条喂给 AI（太多会稀释质量且超 token）
    $top = array_slice($items, 0, 8);
    $lines = [];
    foreach ($top as $i => $it) {
        $t = trim($it['title'] ?? '');
        if ($t === '') continue;
        $heat = !empty($it['heat']) ? "（{$it['heat']}热度）" : '';
        $lines[] = ($i + 1) . "." . $t . $heat;
    }
    if (count($lines) < 2) {
        return writeArticle($tag, $items);
    }
    $topText = implode(" ", $lines);

    $system = "你是{$tag}小编，写热榜文章，口语化，带自己的点评，不提AI不喊口号，不用#号标题。";
    $user = "今天{$tag}热榜：{$topText}\n\n"
        . "写一篇150-260字的文章。第一行是吸引人的标题，空一行后是正文。"
        . "正文挑2-3条展开说，别逐条罗列标题。";

    $content = aiChat($system, $user, 600);

    // AI 失败 → 回退模板
    if ($content === '') {
        return writeArticle($tag, $items);
    }

    // 拆分第一行作为标题
    $content = trim($content);
    $arr = preg_split('/\r?\n/', $content);
    $title = trim($arr[0]);
    $body = trim(implode("\n", array_slice($arr, 1)));
    if ($title === '' || mb_strlen($title) > 40) {
        $title = "{$today} {$tag}{$slot}热榜速览";
    }
    if ($body === '') {
        return writeArticle($tag, $items);
    }
    return [$title, $body];
}