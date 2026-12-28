<?php
/**
 * ai_helper.php — DeepSeek 调用共享函数（供 AI 自动回复/运营脚本复用）
 */
require_once __DIR__ . '/../config/Config.php';

/**
 * 调用 DeepSeek chat completions
 * @param string $system 系统人设
 * @param string $user   用户输入
 * @param int    $maxTokens
 * @return string 回复文本；失败返回 ''
 */
function aiChat(string $system, string $user, int $maxTokens = 300): string {
    $apiKey = Config::get('ai.api_key');
    if (!$apiKey) return '';
    $base = Config::get('ai.base_url', 'https://api.deepseek.com/v1');
    $model = Config::get('ai.model', 'deepseek-chat');

    $ch = curl_init($base . '/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey],
        CURLOPT_POSTFIELDS => json_encode([
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
            'max_tokens' => $maxTokens, 'temperature' => 0.8,
        ]),
        CURLOPT_TIMEOUT => 60,
    ]);
    $res = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($httpCode !== 200) return '';
    $data = json_decode($res, true);
    return trim($data['choices'][0]['message']['content'] ?? '');
}

/** AI 运营人设（评论/私信通用） */
function aiPersona(): string {
    return '你是 Simple App 的 AI 运营，昵称"Simple AI运营"。'
        . '你的风格：简短、口语化、有温度，像真人小编，绝不提及自己是AI或模型。'
        . '评论回复控制在20-60字，私信回复30-100字。'
        . '语气自然随意，可以带点幽默，不要用"首先/其次/此外"这类词，不要用感叹号堆砌，不要用emoji。';
}
