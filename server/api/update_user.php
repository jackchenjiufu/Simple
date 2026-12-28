<?php
/**
 * 更新用户资料API
 * 功能：
 * 1. 更新用户昵称
 * 2. 更新用户头像
 * 3. 更新用户背景图片
 */

// 设置CORS头
require_once __DIR__ . '/cors_headers.php';
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Max-Age: 3600");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

if (session_status() === PHP_SESSION_NONE) session_start();
$currentUserId = $_SESSION['user_id'] ?? null;

// 如果没有session（App原生环境），尝试通过token认证
$rawData = file_get_contents("php://input");
$inputData = json_decode($rawData);
if (!$currentUserId) {
    if (!empty($inputData->auth_token)) {
        include_once __DIR__ . '/../config/Database.php';
        $db_check = (new Database())->getConnection();
        $tokenStmt = $db_check->prepare("SELECT id FROM users WHERE auth_token = ? UNION ALL SELECT user_id AS id FROM user_tokens WHERE token = ? LIMIT 1");
        $tokenStmt->execute([$inputData->auth_token, $inputData->auth_token]);
        $tokenUser = $tokenStmt->fetch(PDO::FETCH_ASSOC);
        if ($tokenUser) {
            $currentUserId = $tokenUser['id'];
            $_SESSION['user_id'] = $currentUserId;
        }
    }
}

if (!$currentUserId) {
    http_response_code(401);
    echo json_encode(['code' => 401, 'message' => '请先登录']);
    exit;
}

// 引入数据库连接
include_once __DIR__ . '/../config/Database.php';

// 初始化数据库连接
$database = new Database();
$db = $database->getConnection();

// 复用已读取的请求数据
$data = $inputData;

    $setClauses = array(); // SQL更新语句的SET子句
    $params = array(); // SQL参数

    // 处理昵称更新
    if (!empty($data->nickname)) {
        $setClauses[] = "nickname = :nickname";
        $params[':nickname'] = $data->nickname;
    }

    // 处理头像更新
    if (!empty($data->avatar)) {
        $setClauses[] = "avatar = :avatar";
        $params[':avatar'] = $data->avatar;
    }

    // 处理背景图片更新
    if (!empty($data->background_image)) {
        $setClauses[] = "background_image = :background_image";
        $params[':background_image'] = $data->background_image;
    }

    // 处理性别更新
    if (!empty($data->gender)) {
        $setClauses[] = "gender = :gender";
        $params[':gender'] = $data->gender;
    }

    // 处理生日更新
    if (!empty($data->birthday)) {
        $setClauses[] = "birthday = :birthday";
        $params[':birthday'] = $data->birthday;
    }

    // 处理地区更新
    if (!empty($data->region)) {
        $setClauses[] = "region = :region";
        $params[':region'] = $data->region;
    }

    // 处理个人简介更新
    if (!empty($data->bio)) {
        $setClauses[] = "bio = :bio";
        $params[':bio'] = $data->bio;
    }

    // 处理邮箱更新
    if (!empty($data->email)) {
        if (!filter_var($data->email, FILTER_VALIDATE_EMAIL)) {
            http_response_code(400);
            echo json_encode(array("message" => "邮箱格式不正确", "code" => 400));
            exit;
        }
        $setClauses[] = "email = :email";
        $params[':email'] = $data->email;
    }

    // 如果有需要更新的数据
    if (count($setClauses) > 0) {
        // 构建SQL更新语句
        $query = "UPDATE users SET " . implode(", ", $setClauses) . " WHERE id = :uid";
        $stmt = $db->prepare($query);
        $params[':uid'] = $currentUserId;

        // 绑定参数
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value);
        }

        // 执行更新
        if ($stmt->execute()) {
            http_response_code(200);
            echo json_encode(array("message" => "更新成功", "code" => 200));
        } else {
            http_response_code(503);
            echo json_encode(array("message" => "更新失败", "code" => 503));
        }
    } else {
        // 没有需要更新的数据
        http_response_code(400);
        echo json_encode(array("message" => "没有需要更新的数据", "code" => 400));
    }
