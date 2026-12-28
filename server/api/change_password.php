<?php
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Max-Age: 3600");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../config/Session.php';
Session::start();

// 从session获取当前用户ID（唯一可信来源）
$user_id = isset($_SESSION['user_id']) ? $_SESSION['user_id'] : null;

if (empty($user_id)) {
    http_response_code(401);
    echo json_encode(array("message" => "请先登录", "code" => 401));
    exit;
}

include_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../config/RateLimiter.php';
require_once __DIR__ . '/../config/TokenAuth.php';

$database = new Database();
$db = $database->getConnection();

// 频率限制：改密（5次/5分钟，防止原密码被暴力尝试）
$rateLimiter = new RateLimiter($db, 5, 5);
if ($rateLimiter->isRateLimited('change_password')) {
    http_response_code(429);
    echo json_encode(array("message" => "修改密码尝试过于频繁，请5分钟后再试", "code" => 429), JSON_UNESCAPED_UNICODE);
    exit;
}

$rawData = file_get_contents("php://input");
$data = json_decode($rawData);

if (empty($data->old_password) || empty($data->new_password)) {
    $rateLimiter->recordAttempt('change_password');
    http_response_code(400);
    echo json_encode(array("message" => "参数不完整", "code" => 400));
    exit;
}

$query = "SELECT id, password FROM users WHERE id = :user_id LIMIT 0,1";
$stmt = $db->prepare($query);
$stmt->bindParam(":user_id", $user_id);
$stmt->execute();
$row = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$row) {
    http_response_code(404);
    echo json_encode(array("message" => "用户不存在", "code" => 404));
} else {
    if (password_verify($data->old_password, $row['password'])) {
        $hashed_password = password_hash($data->new_password, PASSWORD_DEFAULT);

        $query = "UPDATE users SET password = :password WHERE id = :user_id";
        $stmt = $db->prepare($query);
        $stmt->bindParam(":password", $hashed_password);
        $stmt->bindParam(":user_id", $user_id);

        if ($stmt->execute()) {
            // 改密后失效该用户 token 缓存（避免旧登录态继续命中缓存）
            TokenAuth::forgetUserToken($db, $user_id);
            http_response_code(200);
            echo json_encode(array("message" => "密码修改成功", "code" => 200));
        } else {
            http_response_code(500);
            echo json_encode(array("message" => "密码修改失败", "code" => 500));
        }
    } else {
        $rateLimiter->recordAttempt('change_password');
        http_response_code(401);
        echo json_encode(array("message" => "原密码错误", "code" => 401));
    }
}
