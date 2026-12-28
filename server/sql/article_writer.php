<?php
/**
 * article_writer.php — 去AI化文章生成器（共享）
 *
 * 生成真人小编风格的文章：多套标题/开头/结尾随机、部分条目带点评、
 * 热度口语化、链接间隔出现、禁止 AI 高频词（本文/整理/数据来源/自动发布等）。
 *
 * 用法:
 *   require_once __DIR__ . '/../sql/article_writer.php';
 *   [$title, $content] = writeArticle('微博', $items);
 *
 *   $items = [ ['title'=>, 'heat'=>, 'url'=>], ... ]   heat 可为 ''（如 "137万"、"8756387"、"32 points"）
 *   $style = 'single' | 'pick'   pick=跨平台精选模式（条目 title 前加 [标签]）
 */

function writeArticle(string $tag, array $items, string $style = 'single'): array {
    $n = count($items);
    $today = date('n月j日');
    $week = ['日', '一', '二', '三', '四', '五', '六'][(int)date('w')];
    $top1 = isset($items[0]['title']) ? trim($items[0]['title']) : '';
    if (mb_strlen($top1) > 18) $top1 = mb_substr($top1, 0, 18) . '…';

    if ($style === 'pick') {
        $titles = [
            "今日精选：全平台最火的{$n}条",
            "{$today} 全平台热榜精选",
            "今天各平台最热闹的，都在这了",
            "周{$week}热榜精选：{$top1} 领跑",
        ];
        $opens = [
            "从微博、抖音到 HN，今天各平台最热的都过了一遍，挑出这些：",
            "跨平台扫了一圈，今天最受关注的几条如下。",
            "今天的热榜有点意思，全平台精选都在下面：",
        ];
        $endings = [
            "明天这个点再看，估计又换一轮了。",
            "这几条里有你关心的吗？评论区聊聊。",
            "热榜更新快，晚点来可能都是新面孔。",
        ];
    } else {
        $titles = [
            "今天{$tag}热榜，最火的是「{$top1}」",
            "{$today} {$tag}热榜速览",
            "刷了下{$tag}热榜，这几条最热闹",
            "{$tag}今日热榜：{$top1}",
            "周{$week}的{$tag}热榜，都在这里了",
        ];
        $opens = [
            "刷了一圈{$tag}热榜，今天最热闹的是这几条：",
            "先看数据。今天{$tag}上热度最高的几条：",
            "{$tag}热榜又更新了，挑几条说说。",
            "今天{$tag}上最火的，基本都在下面了：",
            "说真的，今天{$tag}热榜还挺有看头。",
        ];
        $endings = [
            "明天这个点再看，估计又换一轮了。",
            "这几条里有你关心的吗？评论区聊聊。",
            "热榜更新快，晚点来可能都是新面孔。",
            "今天就这些，明儿见。",
            "数据一直在变，看到的就是当下的热度。",
        ];
    }

    $title = $titles[array_rand($titles)];
    $c = $opens[array_rand($opens)] . "\n\n";

    foreach ($items as $i => $it) {
        $t = $it['title'] ?? '';
        if ($t === '') continue;
        if ($style === 'pick' && !empty($it['tag'])) {
            $t = '[' . $it['tag'] . '] ' . $t;
        }
        $c .= "**" . ($i + 1) . ". {$t}**\n";
        if (!empty($it['heat'])) {
            $c .= "（热度 " . $it['heat'] . "）\n";
        }
        if (mt_rand(1, 100) <= 35) {
            $c .= pickComment() . "\n";
        }
        if (!empty($it['url']) && $i % 3 === 0) {
            $c .= "[看原文]({$it['url']})\n";
        }
        $c .= "\n";
    }

    $c .= $endings[array_rand($endings)] . "\n";
    return [$title, $c];
}

/**
 * 小编点评池（口语化，带人味）
 */
function pickComment(): string {
    $pool = [
        "这条能挂这么高，我是没想到的。",
        "评论区估计已经吵翻了。",
        "这条我看的时候愣了两秒。",
        "热度还在涨，估计还要待一会儿。",
        "有点意思，值得点进去看看。",
        "这话题反复出现好几天了，大家是真关心。",
        "行，这条确实有点东西。",
        "围观群众已经就位。",
        "看完只想说一句：好家伙。",
        "这条后面估计还有后续。",
    ];
    return $pool[array_rand($pool)];
}
