<?php
/**
 * ai_reply_messages.php — AI 自动回复私信（cron 每 2 分钟）
 *
 * 扫描发给 Simple AI运营 的未读消息，按会话聚合，DeepSeek 生成回复，
 * 以 AI 身份发送并更新会话。幂等：处理过的消息置 is_read=1。
 *
 * 用法: php ai_reply_messages.php
 */
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/ai_helper.php';

function logMsg($m) { echo '[' . date('Y-m-d H:i:s') . '] ' . $m . PHP_EOL; }

$db = (new Database())->getConnection();
$AI_ID = 57;

// 发给 AI 的未读消息（每轮最多 20 条，按会话去重）
$st = $db->prepare(
    'SELECT m.id, m.conversation_id, m.sender_id, m.content, u.nickname AS sender_name
     FROM messages m LEFT JOIN users u ON m.sender_id = u.id
     WHERE m.receiver_id = ? AND m.is_read = 0
     ORDER BY m.id ASC LIMIT 20'
);
$st->execute([$AI_ID]);
$msgs = $st->fetchAll(PDO::FETCH_ASSOC);
if (!$msgs) { logMsg('无未读私信'); exit; }

// 按会话聚合：每个会话取最新一条用户消息作为回复对象
$byConv = [];
foreach ($msgs as $m) {
    $byConv[$m['conversation_id']] = $m; // 升序，后到的覆盖 = 最新
}

$done = 0;
foreach ($byConv as $convId => $m) {
    // 拉会话上下文（最近 6 条）
    $ctx = $db->prepare(
        'SELECT sender_id, content FROM messages WHERE conversation_id = ? ORDER BY id DESC LIMIT 6'
    );
    $ctx->execute([$convId]);
    $hist = array_reverse($ctx->fetchAll(PDO::FETCH_ASSOC));
    $histText = '';
    foreach ($hist as $h) {
        $who = $h['sender_id'] == $AI_ID ? 'AI运营' : '用户';
        $histText .= "{$who}: {$h['content']}\n";
    }

    $prompt = "会话记录：\n{$histText}\n用户最新消息：{$m['content']}\n请以小编口吻回复（30-100字）：";
    $reply = aiChat(aiPersona(), $prompt, 300);
    if ($reply === '') { logMsg("会话 #{$convId} AI 调用失败，下轮重试"); continue; }

    // AI 回复
    $ins = $db->prepare('INSERT INTO messages (conversation_id, sender_id, receiver_id, content, is_read, reported) VALUES (?, ?, ?, ?, 0, 0)');
    $ins->execute([$convId, $AI_ID, $m['sender_id'], $reply]);

    // 更新会话摘要
    $upd = $db->prepare('UPDATE conversations SET last_message = ?, last_sender_id = ?, last_time = NOW(), unread_b = unread_b + 1 WHERE id = ?');
    $upd->execute([$reply, $AI_ID, $convId]);

    logMsg("已回复 {$m['sender_name']}（会话 #{$convId}）：{$reply}");
    $done++;
}

// 全部置已读（含未聚合到的旧消息）
$upd = $db->prepare('UPDATE messages SET is_read = 1 WHERE receiver_id = ? AND is_read = 0');
$upd->execute([$AI_ID]);
logMsg("本轮回复 {$done} 个会话，收件箱已读 {$upd->rowCount()} 条");
exit;
