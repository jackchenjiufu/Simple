<?php
/**
 * 自动回复未处理反馈（cron 每 2 分钟执行一次）
 *
 * 流程：检测 status=0 的反馈（新反馈或用户追问）→ 意图分析（密码重置请求?）
 * → 身份验证通过则直接重置密码，否则 AI 普通回复 → 写入 feedback_replies 并置 status=2。
 *
 * 密码重置工具：用户请求"改/重置/找回密码"并提供注册邮箱/用户名，
 * 与 users 表匹配（身份验证通过）后，生成新密码并写入数据库，回复中告知新密码，同时邮件通知。
 * 验证不通过仅回复话术，不执行任何操作。
 *
 * 幂等：回复成功写入后 status 变 2，下轮不再处理；AI 调用失败保持 status=0，下轮重试。
 * 用法：php auto_reply_feedback.php
 */

require_once __DIR__ . '/../config/Config.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../mail.php';

/** 日志输出 */
function logMsg($msg)
{
    echo '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
}

try {
    $db = (new Database())->getConnection();
} catch (Exception $e) {
    logMsg('数据库连接失败: ' . $e->getMessage());
    exit(1);
}

// 1. 找出待处理反馈（每轮最多处理 10 条）
$stmt = $db->query("SELECT id, user_id, type, content, status, created_at
                    FROM feedback WHERE status = 0
                    ORDER BY created_at ASC LIMIT 10");
$pending = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (!$pending) {
    logMsg('无待处理反馈');
    exit(0);
}

$processed = 0;
foreach ($pending as $fb) {
    logMsg("处理反馈 #{$fb['id']}（{$fb['type']}）");

    // 2. 取完整对话历史
    $rs = $db->prepare("SELECT role, content, created_at FROM feedback_replies
                        WHERE feedback_id = ? ORDER BY created_at ASC");
    $rs->execute([$fb['id']]);
    $history = $rs->fetchAll(PDO::FETCH_ASSOC);

    // 3. 超级管理员管理指令优先处理：改密/禁言/解禁/封禁/解封（仅 super_admin 生效）
    $adminCmd = analyzeAdminCmd($db, $fb, $history);
    if ($adminCmd !== null) {
        writeReply($db, $fb['id'], $adminCmd['reply'], 'super_admin_cmd');
        logMsg('超管管理指令已执行：' . mb_substr($adminCmd['reply'], 0, 50) . '...');
        $processed++;
        continue;
    }

    // 3.2 意图分析：是否当前用户本人密码重置请求
    $intent = analyzeIntent($fb, $history);

    // 3.5 举报意图简单判定：识别举报内容 → 写入 reports 表（后台举报管理可见）
    $report = analyzeReport($db, $fb, $history);
    if ($report !== null) {
        writeReply($db, $fb['id'], $report['reply']);
        logMsg('  已记录举报（' . $report['target_type'] . '）并回复');
        $processed++;
        continue;
    }

    if ($intent['action'] === 'reset_password') {
        logMsg('  识别到密码重置请求');
        $result = handleResetPassword($db, $fb, $history, $intent);
        if ($result['done']) {
            writeReply($db, $fb['id'], $result['reply']);
            logMsg('  身份验证通过，已重置密码并回复：' . mb_substr($result['reply'], 0, 50) . '...');
            $processed++;
        } else {
            // 验证未通过 → 普通 AI 回复话术（不执行操作）
            $messages = buildMessages($fb, $history);
            $reply = callAI($messages);
            if ($reply) {
                writeReply($db, $fb['id'], $reply);
                logMsg('  身份验证未通过，已按普通回复：' . mb_substr($reply, 0, 50) . '...');
                $processed++;
            } else {
                logMsg('  验证未通过且 AI 回复失败，保持待处理');
            }
        }
    } else {
        // 4. 普通回复：组装上下文 → 调 DeepSeek
        $messages = buildMessages($fb, $history);
        $reply = callAI($messages);
        if ($reply) {
            writeReply($db, $fb['id'], $reply);
            logMsg('  已自动回复：' . mb_substr($reply, 0, 50) . '...');
            $processed++;
        } else {
            logMsg('  AI 调用失败，保持待处理，下轮重试');
        }
    }
}

logMsg("本轮完成，共处理 {$processed} 条");

/* ================= 工具函数 ================= */

/** 组装客服对话上下文 */
function buildMessages($fb, $history)
{
    $messages = [[
        'role' => 'system',
        'content' => '你是「Simple」App 的官方客服助手。请基于以下产品事实回答用户反馈，礼貌、简洁、有用（不超过 200 字，语气自然，不暴露 AI 身份，落款可用「Simple 客服」）。'
            . "\n\n【产品功能事实】（务必准确，不要编造）"
            . "\n- Simple App 是图片/视频分享社区：瀑布流首页（图片/视频卡片，带播放角标的为视频）、AI 个性化推荐、图文文章、评论、点赞、收藏、私信、热搜、公告轮播、版本更新、Web 与 App 双端后台管理。"
            . "\n- 视频播放：支持！首页带播放角标的卡片点击进入播放页，视频支持评论互动。"
            . "\n- 内容发布：支持上传图片/视频、发布文章；发布后由 GLM AI 自动打标签、自动安全审核（色情/暴力/血腥/政治/广告/其他等违规自动下架），人工可复审；审核通过并进入推荐池才出现在推荐流。"
            . "\n- 推荐机制：AI 算法（内容匹配+相似用户+物品协同+热度）按兴趣推荐，学习点击/停留/浏览行为，登录后越用越准；管理员可后台调权重；管理员置顶的内容排所有用户推荐流最前。"
            . "\n- 互动：点赞、收藏、评论（可回复、管理员可置顶）、举报、浏览记录；用户间可私聊。"
            . "\n- 账号：注册/登录、忘记密码（绑定邮箱收重置邮件）、修改密码、资料编辑、用户等级成长体系、注销账号。"
            . "\n- 文章：图文资讯带评论区；热搜自动抓取微博/抖音/知乎/头条/小红书等热点；公告与首页轮播由管理员发布配置；启动页可后台配置。"
            . "\n- 版本更新：设置-检查更新可自动下载安装（含热更新）。"
            . "\n- 反馈处理：用户反馈由本客服自动回复（每 2 分钟处理一批），重要问题转后台人工处理。"
            . "\n\n规则："
            . "\n1. 只能回复话术，绝不能声称已执行任何账号/数据操作（如改邮箱、删数据、改手机号等）；此类请求请引导用户自助完成，或告知已记录、将转交人工处理。"
            . "\n2. 密码修改由系统自动处理，你只需引导用户同时提供注册邮箱和账号用户名（两者缺一不可），不要手动给出密码方案。"
            . "\n3. 结合反馈类型与历史对话回答，不要重复之前已经说过的内容。"
            . "\n4. 若用户追问，先针对追问点作答，再适当补充。"
            . "\n5. 不知道的明确说「暂不支持/已记录转交人工」，不要编造功能。"
    ]];
    $messages[] = ['role' => 'user', 'content' => "【用户反馈】类型：{$fb['type']}\n内容：{$fb['content']}"];
    foreach ($history as $h) {
        $role = $h['role'] === 'admin' ? 'assistant' : 'user';
        $messages[] = ['role' => $role, 'content' => $h['content']];
    }
    return $messages;
}

/** 举报意图简单判定：关键词预筛 + AI 结构化提取 → 写入 reports 表 */
function analyzeReport($db, $fb, $history)
{
    $text = $fb['content'];
    foreach ($history as $h) {
        $text .= "
" . $h['content'];
    }
    // 关键词预筛（降低 AI 调用成本）
    if (!preg_match('/举报|投诉|骚扰|辱骂|骂人|诈骗|骗子|威胁|不当|违规|拉黑|刷屏|色情|侮辱/i', $text)) {
        return null;
    }
    // AI 结构化提取
    $aiReply = callAI([
        ['role' => 'system', 'content' => '你是举报意图分析器。判断用户是否在举报他人或内容（如私聊骚扰、辱骂、诈骗、违规内容等）。仅输出 JSON（不要 markdown 代码块）：{"is_report":true或false,"target_type":"user"或"message"或"article"或"comment","target_id":数字或null,"reason":"简短举报原因"}。若无明确举报对象或无法判定，is_report 为 false。'],
        ['role' => 'user', 'content' => mb_substr($text, 0, 600)],
    ], 80);
    $json = parseJson($aiReply);
    if (!$json || empty($json['is_report']) || !in_array($json['target_type'] ?? '', ['user', 'message', 'article', 'comment'], true)) {
        return null;
    }
    $targetType = $json['target_type'];
    $targetId = (int)($json['target_id'] ?? 0);
    // 无明确 ID 时尝试从文本提取数字 ID
    if ($targetId <= 0 && preg_match('/(?:ID|id|编号|对方|用户)[:：]?\s*(\d+)/', $text, $m)) {
        $targetId = (int)$m[1];
    }
    $reason = trim($json['reason'] ?? '') ?: 'AI 判定举报';
    $stmt = $db->prepare("INSERT INTO reports (reporter_id, target_type, target_id, reason, detail, status, created_at) VALUES (?, ?, ?, ?, ?, 0, NOW())");
    $stmt->execute([$fb['user_id'], $targetType, $targetId, $reason, mb_substr($text, 0, 300)]);
    return ['reply' => '您好，我们已收到您的举报，会尽快核实处理，感谢您的反馈！', 'target_type' => $targetType];
}

/** 意图分析：判断是否密码重置请求，提取身份信息 */
function analyzeIntent($fb, $history)
{
    $text = $fb['content'];
    foreach ($history as $h) {
        $text .= "\n" . $h['content'];
    }
    $email = extractEmail($text);
    // 密码意图：含密码相关词，或"操作词+邮箱"（如"协助我更改 xxx@qq.com"）
    $hasPwdIntent = (bool)preg_match('/密码|密碼|pwd|password/i', $text)
        || ((bool)preg_match('/重置|找回|忘记|修改|更改|协助|帮忙|帮我|改一下/i', $text) && $email !== null);

    if (!$hasPwdIntent) {
        return ['action' => 'reply', 'email' => null, 'username' => null];
    }

    // 有密码意图 → AI 结构化确认（防误判），失败则兜底为普通回复
    $confirm = callAI([
        ['role' => 'system', 'content' => '你是意图分析器。判断用户是否在请求"修改/重置/找回密码"，并提取其提供的身份信息：注册邮箱和账号用户名。仅输出 JSON（不要 markdown 代码块）：{"action":"reset_password"或"reply","email":注册邮箱或null,"username":账号用户名或null}。判定 reset_password 需同时满足：1) 明确表达修改/重置/找回密码意图；2) 同时提供了注册邮箱和账号用户名。'],
        ['role' => 'user', 'content' => mb_substr($text, 0, 600)],
    ], 80);

    $json = parseJson($confirm);
    if ($json && in_array($json['action'] ?? '', ['reset_password', 'reply'])) {
        return [
            'action'   => $json['action'],
            'email'    => trim($json['email'] ?? '') ?: $email,
            'username' => trim($json['username'] ?? '') ?: null,
        ];
    }
    // AI 结构化失败：信息不全时不触发重置（交由客服引导补充邮箱+用户名）
    return ['action' => 'reply', 'email' => $email, 'username' => null];
}

/** 处理密码重置：身份验证（邮箱+用户名缺一不可）通过才执行 */
function handleResetPassword($db, $fb, $history, $intent)
{
    $text = $fb['content'];
    foreach ($history as $h) {
        $text .= "\n" . $h['content'];
    }
    $email = $intent['email'] ?: extractEmail($text);
    $username = $intent['username'] ?? null;
    if ($email) {
        $email = str_replace('%40', '@', trim($email));
    }
    $username = $username ? trim($username) : null;

    // 身份验证：邮箱与用户名必须同时精确匹配 users 表（缺一不可）
    if (!$email || !$username) {
        return ['done' => false, 'reply' => null, 'reason' => 'missing_info'];
    }
    $stmt = $db->prepare("SELECT id, username, email FROM users WHERE LOWER(email) = LOWER(?) AND username = ?");
    $stmt->execute([$email, $username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        return ['done' => false, 'reply' => null, 'reason' => 'no_match'];
    }

    // 验证通过 → 生成新密码并写入
    $newPass = generatePassword(8);
    $hash = password_hash($newPass, PASSWORD_DEFAULT);
    $upd = $db->prepare("UPDATE users SET password = ?, updated_at = NOW() WHERE id = ?");
    $upd->execute([$hash, $user['id']]);

    // 邮件通知（尽力而为，失败不影响回复）
    $mailOk = false;
    try {
        $mailOk = send_mail(
            $user['email'],
            $user['username'],
            'Simple 账号密码已重置',
            "您好 {$user['username']}，您的 Simple 账号密码已重置为：<b>{$newPass}</b><br>请使用新密码登录，登录后建议在「个人中心-修改密码」中更换为您常用的密码。",
            "您的 Simple 账号密码已重置为：{$newPass}"
        );
    } catch (Exception $e) {
        $log('邮件发送失败: ' . $e->getMessage());
    }

    $reply = "您好，身份验证已通过，您的账号（{$user['username']}）密码已重置为：{$newPass}。"
        . '请使用新密码登录 App，登录后建议在「个人中心-修改密码」中更换为您常用的密码。'
        . ($mailOk ? "新密码已同时发送至您的邮箱 {$user['email']}。" : '')
        . '如非本人操作，请尽快联系管理员。';

    return ['done' => true, 'reply' => $reply];
    }

    /**
     * 超级管理员管理指令识别与执行（在反馈中向客服下达：改/重置密码、禁言/解禁、封禁/解封）
     *
     * 关键安全：必须是 super_admin 角色（通过 user_roles 或 users.role 判定）才放行。
     * 普通用户/editor/admin 不触发，走原有密码重置/普通回复流程。
     *
     * @return array|null 处理完成返回 ['reply'=>...]；非超管或非管理指令返回 null（走后续流程）
     */
function analyzeAdminCmd($db, $fb, $history)
{
    // 1. 校验提交者角色：仅 super_admin 可下达管理指令
    $roleStmt = $db->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
    $roleStmt->execute([$fb['user_id']]);
    $role = $roleStmt->fetchColumn();
    if ($role !== 'super_admin') {
        return null;
    }

    // 2. 汇总全文（反馈 + 多轮追问）
    $text = $fb['content'];
    foreach ($history as $h) {
        $text .= "\n" . $h['content'];
    }

    // 3. 关键词预筛（降低 AI 调用成本，非管理意图不触发）
    if (!preg_match('/重置|改密|改密码|改下密码|换密码|禁言|解禁|封禁|解封|封号|拉黑|ban|mute|解除禁言/i', $text)) {
        return null;
    }

    // 4. AI 结构化识别指令
    $aiReply = callAI([
        ['role' => 'system', 'content' => '你是后台管理指令解析器。输入是超级管理员在用户反馈中提出的账号操作诉求。判断是否属于以下管理指令之一，仅输出 JSON（不要 markdown 代码块）：'
            . '{"is_admin_cmd":true或false,"op":"reset_pwd|mute|unmute|ban|unban|none","target_username":"目标用户用户名或空","days":禁言/封禁天数或null}'
            . '。规则：明确要求给某账号重置/改密码→op=reset_pwd；要求禁言某账号→op=mute；要求解除禁言→op=unmute；要求封禁/封号→op=ban；要求解封→op=unban。'
            . 'target_username 填目标账号的用户名（注意可能是中文昵称对应 username，取文本中的账号名）。days 为禁言/封禁时长（如"禁3天"=3），未说明则 null（表示永久）。'
            . '若只是普通咨询/产品问题/客气话，is_admin_cmd=false。'],
        ['role' => 'user', 'content' => mb_substr($text, 0, 600)],
    ], 100);

    $json = parseJson($aiReply);
    if (!$json || empty($json['is_admin_cmd']) || !in_array($json['op'] ?? 'none', ['reset_pwd', 'mute', 'unmute', 'ban', 'unban'], true)) {
        return null;
    }

    $op = $json['op'];
    $target = trim($json['target_username'] ?? '') ?: extractUsername($text);
    if (empty($target)) {
        return ['reply' => '您好，已收到您的管理指令，但未识别到目标账号。请明确告知要操作的账号用户名或昵称。'];
    }

    // 5. 定位目标用户（支持按 username / 昵称两种匹配）
    $find = $db->prepare("SELECT id, username, nickname, email, role, status FROM users WHERE username = ? OR nickname = ? LIMIT 1");
    $find->execute([$target, $target]);
    $user = $find->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        return ['reply' => "您好，未找到账号「{$target}」，请核对用户名或昵称。"];
    }
    // 防止对自身或其他管理员执行危险操作
    if ($user['id'] == $fb['user_id']) {
        return ['reply' => '您好，不能对当前账号自身执行该操作，请通过后台或更换目标账号。'];
    }
    if (in_array($op, ['mute', 'ban'], true) && in_array($user['role'], ['super_admin', 'admin'], true)) {
        return ['reply' => "您好，账号「{$user['username']}」是管理员，不能通过客服禁言/封禁，请在后台处理。"];
    }
    if ($op === 'reset_pwd' && in_array($user['role'], ['super_admin', 'admin'], true)) {
        return ['reply' => "您好，账号「{$user['username']}」是管理员密码，请通过后台修改，客服不执行管理员改密。"];
    }

    $days = isset($json['days']) && $json['days'] ? max(1, (int)$json['days']) : null;

    switch ($op) {
        case 'reset_pwd':
            $newPass = generatePassword(10);
            $hash = password_hash($newPass, PASSWORD_DEFAULT);
            $db->prepare("UPDATE users SET password = ?, updated_at = NOW() WHERE id = ?")->execute([$hash, $user['id']]);
            // 邮件通知（尽力而为）
            if (!empty($user['email'])) {
                try {
                    send_mail(
                        $user['email'], $user['username'],
                        'Simple 账号密码已重置',
                        "您好 {$user['username']}，管理员已为您重置 Simple 账号密码为：<b>{$newPass}</b>。",
                        "您的 Simple 账号密码已重置为：{$newPass}"
                    );
                } catch (Exception $e) {
                }
            }
            return ['reply' => "已重置账号「{$user['username']}」的密码，新密码：{$newPass}。请转告其使用新密码登录并及时修改。"];

        case 'mute':
            $expire = $days ? date('Y-m-d H:i:s', time() + $days * 86400) : null;
            if ($expire) {
                $db->prepare("UPDATE users SET status = 2, mute_expire = ?, updated_at = NOW() WHERE id = ?")->execute([$expire, $user['id']]);
            } else {
                $db->prepare("UPDATE users SET status = 2, mute_expire = NULL, updated_at = NOW() WHERE id = ?")->execute([$user['id']]);
            }
            return ['reply' => "已禁言账号「{$user['username']}」" . ($days ? "，{$days} 天后自动解除（{$expire}）" : '（永久）') . '。'];

        case 'unmute':
            $db->prepare("UPDATE users SET status = 0, mute_expire = NULL, updated_at = NOW() WHERE id = ?")->execute([$user['id']]);
            return ['reply' => "已解除账号「{$user['username']}」的禁言。"];

        case 'ban':
            $expire = $days ? date('Y-m-d H:i:s', time() + $days * 86400) : null;
            if ($expire) {
                $db->prepare("UPDATE users SET status = 1, ban_expire = ?, updated_at = NOW() WHERE id = ?")->execute([$expire, $user['id']]);
            } else {
                $db->prepare("UPDATE users SET status = 1, ban_expire = NULL, updated_at = NOW() WHERE id = ?")->execute([$user['id']]);
            }
            return ['reply' => "已封禁账号「{$user['username']}」" . ($days ? "，{$days} 天后自动解封（{$expire}）" : '（永久）') . '。'];

        case 'unban':
            $db->prepare("UPDATE users SET status = 0, ban_expire = NULL, updated_at = NOW() WHERE id = ?")->execute([$user['id']]);
            return ['reply' => "已解封账号「{$user['username']}」。"];
    }
    return null;
}

/** 提取文本中的账号名（AI 未给出时兜底：取中文引号内或常见前缀后的词） */
function extractUsername($text)
{
    if (preg_match('/(?:账号|用户名|用户)[:：]?\s*([A-Za-z0-9_\-]+)/u', $text, $m)) {
        return $m[1];
    }
    if (preg_match('/「([^」]+)」/', $text, $m)) {
        return trim($m[1]);
    }
    return null;
}

/** 写入回复并更新状态
 * @param string $source 回复来源：ai_reply-AI客服自动回复(默认), super_admin_cmd-AI代执行超管管理指令, manual-后台人工回复
 */
function writeReply($db, $feedbackId, $content, $source = 'ai_reply')
{
    $ins = $db->prepare("INSERT INTO feedback_replies (feedback_id, user_id, role, content, source) VALUES (?, 0, 'admin', ?, ?)");
    $ins->execute([$feedbackId, $content, $source]);
    $upd = $db->prepare("UPDATE feedback SET status = 2, reply = ?, updated_at = NOW() WHERE id = ?");
    $upd->execute([$content, $feedbackId]);
}

/** 提取文本中的邮箱 */
function extractEmail($text)
{
    if (preg_match('/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', $text, $m)) {
        return $m[0];
    }
    if (preg_match('/[a-zA-Z0-9._%+-]+%40[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', $text, $m)) {
        return str_replace('%40', '@', $m[0]);
    }
    return null;
}

/** 生成随机密码（去掉易混字符） */
function generatePassword($len = 8)
{
    $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $out = '';
    $max = strlen($chars) - 1;
    for ($i = 0; $i < $len; $i++) {
        $out .= $chars[random_int(0, $max)];
    }
    return $out;
}

/** 解析 AI 返回的 JSON（容忍 markdown 代码块与前后缀） */
function parseJson($s)
{
    if (!$s) return null;
    $s = trim($s);
    $s = preg_replace('/^```(?:json)?\s*/i', '', $s);
    $s = preg_replace('/\s*```$/', '', $s);
    $start = strpos($s, '{');
    $end = strrpos($s, '}');
    if ($start !== false && $end !== false && $end > $start) {
        $s = substr($s, $start, $end - $start + 1);
    }
    $d = json_decode($s, true);
    return is_array($d) ? $d : null;
}

/** 调用 DeepSeek chat completions */
function callAI($messages, $maxTokens = 300)
{
    $apiKey = Config::get('ai.api_key');
    $baseUrl = Config::get('ai.base_url', 'https://api.deepseek.com/v1');
    $model = Config::get('ai.model', 'deepseek-chat');
    if (!$apiKey) {
        fwrite(STDERR, "AI API Key 未配置\n");
        return null;
    }

    $ch = curl_init($baseUrl . '/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey],
        CURLOPT_POSTFIELDS     => json_encode([
            'model'       => $model,
            'messages'    => $messages,
            'max_tokens'  => $maxTokens,
            'temperature' => 0.7,
        ]),
        CURLOPT_TIMEOUT => 60,
    ]);
    $res = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200) {
        fwrite(STDERR, "AI 请求失败 HTTP {$httpCode}: " . mb_substr((string)$res, 0, 200) . "\n");
        return null;
    }
    $data = json_decode($res, true);
    return trim($data['choices'][0]['message']['content'] ?? '');
}
