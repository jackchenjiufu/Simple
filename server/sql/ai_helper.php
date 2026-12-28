<?php
/**
 * ai_helper.php — AI 调用共享函数（供 AI 自动回复/运营/深写脚本复用）
 *
 * 多通道自动降级：
 *   1. DeepSeek（Config ai.base_url / ai.model / ai.api_key）
 *   2. GLM（Config ai.glm_base_url / ai.glm_vision_model 通道，key= ai.glm_api_key）
 * 任一通道返回非空正文即用；全部失败返回 ''。兼容推理模型（content 空时回退 reasoning_content）。
 */
require_once __DIR__ . '/../config/Config.php';

/**
 * 调用一次 chat completions
 * @param string $base    API base（如 https://api.deepseek.com/v1）
 * @param string $model   模型名
 * @param string $apiKey  密钥
 * @param string $system  系统人设
 * @param string $user    用户输入
 * @param int    $maxTokens
 * @return string 正文文本；失败返回 ''
 */
function aiChatOnce(string $base, string $model, string $apiKey, string $system, string $user, int $maxTokens): string {
    if ($apiKey === '' || $base === '' || $model === '') return '';
    $url = rtrim($base, '/') . '/chat/completions';
    $ch = curl_init($url);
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
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
    ]);
    $res = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($httpCode !== 200 || !$res) return '';
    $data = json_decode($res, true);
    if (!is_array($data)) return '';
    $msg = $data['choices'][0]['message'] ?? null;
    if (!is_array($msg)) return '';
    $content = trim($msg['content'] ?? '');
    // 推理模型：正文在 reasoning_content，content 为空时用思考过程兜底
    if ($content === '') {
        $content = trim($msg['reasoning_content'] ?? '');
    }
    return $content;
}

/**
 * 调用 AI（DeepSeek → GLM 自动降级）
 * @param string $system 系统人设
 * @param string $user   用户输入
 * @param int    $maxTokens
 * @return string 回复文本；失败返回 ''
 */
function aiChat(string $system, string $user, int $maxTokens = 300): string {
    // 通道1: DeepSeek
    $dsKey  = Config::get('ai.api_key');
    $dsBase = Config::get('ai.base_url', 'https://api.deepseek.com/v1');
    $dsModel = Config::get('ai.model', 'deepseek-chat');
    $out = aiChatOnce($dsBase, $dsModel, $dsKey, $system, $user, $maxTokens);
    if ($out !== '') return $out;

    // 通道2: GLM
    $glmKey  = Config::get('ai.glm_api_key');
    $glmBase = Config::get('ai.glm_base_url', 'https://open.bigmodel.cn/api/paas/v4/');
    $glmModel = 'glm-4-flash';
    return aiChatOnce($glmBase, $glmModel, $glmKey, $system, $user, $maxTokens);
}

/** AI 运营人设（评论/私信通用） */
function aiPersona(): string {
    return '你是 Simple App 的 AI 运营，昵称"Simple AI运营"。'
        . '你的风格：简短、口语化、有温度，像真人小编，绝不提及自己是AI或模型。'
        . '评论回复控制在20-60字，私信回复30-100字。'
        . '语气自然随意，可以带点幽默，不要用"首先/其次/此外"这类词，不要用感叹号堆砌，不要用emoji。';
}