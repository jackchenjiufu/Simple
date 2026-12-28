<?php
/**
 * 认证中间件
 * 处理用户认证和权限验证
 */
require_once __DIR__ . '/Middleware.php';
require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../config/TokenAuth.php';

class AuthMiddleware extends Middleware {
    /**
     * 处理请求
     * @param array $request 请求数据
     * @return array 响应数据
     */
    public function handle($request) {
        // 检查用户是否已登录
        if (!isset($_SESSION['user_id'])) {
            // 检查是否有 Authorization 头
            $authHeader = isset($_SERVER['HTTP_AUTHORIZATION']) ? $_SERVER['HTTP_AUTHORIZATION'] : '';
            
            if (empty($authHeader)) {
                return $this->unauthorized('未提供认证信息');
            }
            
            // 验证令牌
            if (!$this->validateToken($authHeader)) {
                return $this->unauthorized('无效的认证令牌');
            }
        }
        
        // 用户已认证，调用下一个中间件
        return $this->callNext($request);
    }
    
    /**
     * 验证令牌
     * @param string $authHeader 认证头信息
     * @return bool 是否有效
     */
    private function validateToken($authHeader) {
        // 提取令牌
        $token = trim(str_replace('Bearer ', '', $authHeader));

        // 检查令牌是否存在且不为空
        if (empty($token)) {
            return false;
        }

        // 验证令牌格式（简单检查）
        if (!preg_match('/^[a-f0-9]{32,}$/', $token)) {
            return false;
        }

        // 1) Web 端：比对 session 中的 token
        if (isset($_SESSION['token']) && $_SESSION['token'] === $token) {
            return true;
        }

        // 2) App 端：按 users.auth_token 校验（Redis 缓存优先，未命中/Redis 不可用查库）
        try {
            $db = $this->db ? $this->db : (new Database())->getConnection();
            $user = TokenAuth::findUserByToken($db, $token);
            if ($user) {
                if (session_status() === PHP_SESSION_ACTIVE && !isset($_SESSION['user_id'])) {
                    $_SESSION['user_id'] = (int)$user['id'];
                    $_SESSION['username'] = isset($user['username']) ? $user['username'] : '';
                }
                return true;
            }
        } catch (Throwable $e) {
            // 数据库/Redis 异常按校验失败处理
        }

        return false;
    }
    
    /**
     * 返回未授权响应（直接输出 JSON 并终止）
     * @param string $message 错误信息
     */
    private function unauthorized($message) {
        http_response_code(401);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
        }
        echo json_encode(['code' => 401, 'message' => $message], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
?>