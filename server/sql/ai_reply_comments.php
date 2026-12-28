<?php
/**
 * ai_reply_comments.php — AI 自动回复评论（cron 每 2 分钟）
 *
 * 扫描 Simple AI运营 发布文章下的新评论（含回复楼），DeepSeek 生成回复，
 * 以 AI 账号身份插入 comments。幂等：AI 已回复过的评论跳过。
 *
 * 用法: php ai_reply_comments.php
 */
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/ai_helper.php';

function logMsg($m) { echo '[' . date('Y-m-d H:i:s') . '] ' . $m . PHP_EOL; }

$db = (new Database())->getConnection();
$AI_ID = 57;

// AI 发的文章
$st = $db->prepare('SELECT id, title FROM articles WHERE user_id = ? AND status = "published"');
$st->execute([$AI_ID]);
$articles = $st->fetchAll(PDO::FETCH_ASSOC);
if (!$articles) { logMsg('AI 暂无文章'); exit; }
$ids = array_column($articles, 'id');
$ph = implode(',', array_fill(0, count($ids), '?'));

// 待回复评论：AI 文章下的 status=0 评论，作者不是 AI，且 AI 尚未回复过（同 parent 或同文章无 AI 回复）
$sql = "SELECT c.id, c.article_id, c.user_id, c.content, c.parent_id,
               u.nickname AS author_name
        FROM comments c LEFT JOIN users u ON c.user_id = u.id
        WHERE c.article_id IN ($ph) AND c.status = 0 AND c.user_id != ?
        ORDER BY c.id ASC LIMIT 10";
$st = $db->prepare($sql);
$st->execute(array_merge($ids, [$AI_ID]));
$pending = $st->fetchAll(PDO::FETCH_ASSOC);

$done = 0;
foreach ($pending as $cm) {
    // 幂等检查：AI 是否已回复过这条（parent_id=该评论id 或 顶层评论下 AI 已插过）
    $chk = $db->prepare('SELECT id FROM comments WHERE user_id = ? AND parent_id = ? AND status = 0 LIMIT 1');
    $chk->execute([$AI_ID, $cm['id']]);
    if ($chk->fetchColumn()) continue;

    $prompt = "文章：《" . (articleTitle($db, $cm['article_id']) ?: '') . "》\n"
        . "用户 {$cm['author_name']} 的评论：{$cm['content']}\n"
        . "请以小编口吻回复这条评论（20-60字）：";
    $reply = aiChat(aiPersona(), $prompt, 200);
    if ($reply === '') { logMsg("评论 #{$cm['id']} AI 调用失败，下轮重试"); continue; }

    $ins = $db->prepare('INSERT INTO comments (article_id, user_id, content, parent_id, status) VALUES (?, ?, ?, ?, 0)');
    $ins->execute([$cm['article_id'], $AI_ID, $reply, $cm['id']]);
    logMsg("已回复评论 #{$cm['id']}（{$cm['author_name']}）：{$reply}");
    $done++;
}
logMsg($done ? "本轮回复 {$done} 条" : '本轮无待回复评论');
exit;

function articleTitle($db, $aid) {
    $s = $db->prepare('SELECT title FROM articles WHERE id = ?');
    $s->execute([$aid]);
    return $s->fetchColumn();
}
