<?php
/**
 * batch_publish.php — 批量发布脚本（可复用）
 * 每个编辑账号按所属标签发布 N 篇文章到 articles 表（主页按 tags 首项自动归类）
 *
 * 用法:
 *   php batch_publish.php            # 每账号 5 篇（默认）
 *   php batch_publish.php 3          # 每账号 3 篇
 *   php batch_publish.php 5 1        # 每账号 5 篇，强制重发（清掉该账号旧文）
 */
require __DIR__ . '/../config/Database.php';

$db = new Database();
$pdo = $db->getConnection();

$per = isset($argv[1]) ? (int)$argv[1] : 5;
$force = isset($argv[2]) && $argv[2] === '1';
if ($per < 1 || $per > 20) { $per = 5; }

/**
 * 账号 => [昵称, 标签, 标题池]
 */
$accounts = [
    'weibo_editor'    => ['微博小编', '微博', [
        '微博热搜速览：今日热点 TOP5', '明星动态｜本周娱乐圈看点', '微博话题榜：网友都在聊什么',
        '社会热议：这则新闻刷屏了', '微博精选：值得转发的 5 条内容',
    ]],
    'douyin_editor'   => ['抖音小编', '抖音', [
        '抖音热门挑战：又出新玩法了', '短视频风口：这些账号一夜涨粉', '抖音神曲盘点：停不下来的旋律',
        '探店短视频为什么这么火', '抖音直播带货新趋势观察',
    ]],
    'toutiao_editor'  => ['头条小编', '头条', [
        '头条快讯：今日要闻一览', '深度解读：近期热点事件背后', '头条独家：你不知道的冷知识',
        '科技前沿：头条君带你逛', '今日推荐：优质内容精选',
    ]],
    'zhihu_editor'    => ['知乎小编', '知乎', [
        '知乎高赞：如何养成一个好习惯', '有哪些相见恨晚的知识？', '普通人如何提升认知水平',
        '知乎热议：工作与生活的平衡', '高质量回答精选：本周 TOP3',
    ]],
    'rednote_editor'  => ['小红书小编', '小红书', [
        '小红书种草：近期值得入的好物', '居家好物清单｜幸福感拉满', '护肤干货：换季护理指南',
        '小红书爆款：这波你剁手了吗', '生活方式分享：周末的正确打开方式',
    ]],
    'intl_editor'     => ['国际新闻小编', '国际新闻', [
        '国际观察：全球局势一周回顾', '财经视野：国际市场的风吹草动', '环球科技：海外新发明盘点',
        '国际时评：这些大事值得关注', '世界动态：从数据看全球变化',
    ]],
    'hn_editor'       => ['HN小编', 'HackerNews', [
        'HN 热帖：本周程序员都在聊什么', '开源项目推荐：星标暴涨的 5 个仓库', 'HN 讨论：AI 工具实测体验',
        '技术干货：来自 HackerNews 的深度好文', 'HN 榜单：Show HN 创意项目精选',
    ]],
    'jttoutiao_editor'=> ['今日头条小编', '今日头条', [
        '今日头条热榜：一分钟了解大事', '资讯速递：你关心的都在这里', '头条问答：高赞回答精选',
        '民生关注：这些政策与你有关', '今日头条精选：信息差就是优势',
    ]],
    'notice_editor'   => ['公告小编', '公告', [
        'Simple App 版本更新公告', '功能上新：本次更新内容一览', '运营公告：社区规则说明',
        '系统维护通知：请合理安排使用', '活动公告：福利来袭别错过',
    ]],
    'life_editor'     => ['生活小编', '生活', [
        '生活小妙招：让日子更轻松', '家常菜谱：十分钟搞定一餐', '收纳整理：小家越住越大',
        '健康生活：换季养生指南', '周末去哪儿：本地好去处推荐',
    ]],
];

// ---- 强制重发时先清掉这些账号的旧文章 ----
if ($force) {
    $users = array_keys($accounts);
    $ph = implode(',', array_fill(0, count($users), '?'));
    $del = $pdo->prepare("DELETE FROM articles WHERE user_id IN (SELECT id FROM users WHERE username IN ($ph))");
    $del->execute($users);
    echo "[force] 已清空 " . $del->rowCount() . " 篇旧文章\n";
}

$total = 0; $skipped = 0;
foreach ($accounts as $username => [$nickname, $tag, $titles]) {
    // 找账号
    $st = $pdo->prepare('SELECT id FROM users WHERE username = ?');
    $st->execute([$username]);
    $uid = $st->fetchColumn();
    if (!$uid) { echo "!! {$username} 不存在，跳过\n"; $skipped++; continue; }

    $n = count($titles);
    for ($i = 1; $i <= $per; $i++) {
        $title = $titles[($i - 1) % $n] . ($i > $n ? "（{$i}）" : '');
        $content = buildContent($tag, $title, $i);
        $ins = $pdo->prepare(
            'INSERT INTO articles (title, content, author, tags, category, user_id, created_at, status)
             VALUES (:t, :c, :a, :tag, :cat, :uid, NOW(), "published")'
        );
        $ins->execute([
            ':t' => $title, ':c' => $content,
            ':a' => $nickname, ':tag' => $tag, ':cat' => $tag,
            ':uid' => $uid,
        ]);
        $total++;
    }
    echo "{$username} ({$nickname}) 发布 {$per} 篇 [{$tag}]\n";
}

echo "完成: 共发布 {$total} 篇, 跳过 {$skipped} 个账号\n";

/**
 * 生成文章正文（每篇带标签语境）
 */
function buildContent(string $tag, string $title, int $i): string {
    $paras = [
        "这里是「{$tag}」频道第 {$i} 篇内容，{$title}。",
        "我们会持续为{$tag}爱好者带来新鲜、有料的内容，欢迎关注本账号，第一时间获取更新。",
        "如果你觉得内容不错，点个赞支持一下；有什么想看的话题，欢迎在评论区告诉我们。",
    ];
    return implode("\n\n", $paras);
}
