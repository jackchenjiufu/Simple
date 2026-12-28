<?php
// 启动session，用于管理员认证
require_once __DIR__ . '/../config/Session.php';
Session::start();
require_once __DIR__ . "/cors_headers.php";
require_once __DIR__ . '/admin_auth.php';
require_once __DIR__ . '/../config/TokenAuth.php';
checkAdminAuth("manage_users");

// 引入数据库连接类
include_once __DIR__ . '/../config/Database.php';

// 创建数据库实例
$database = new Database();
// 获取数据库连接
$db = $database->getConnection();

// 获取请求方法（GET、POST、PUT、DELETE）
$method = $_SERVER['REQUEST_METHOD'];

// 根据请求方法执行不同操作
switch ($method) {
    // GET请求：获取用户列表
    case 'GET':
        $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
        $limit = isset($_GET['limit']) ? max(1, min(100, (int)$_GET['limit'])) : 10;
        $offset = ($page - 1) * $limit;

        // 总记录数
        $countStmt = $db->prepare("SELECT COUNT(*) as total FROM users");
        $countStmt->execute();
        $total = (int)$countStmt->fetch(PDO::FETCH_ASSOC)['total'];

        // 准备SQL查询语句，查询所有用户信息，按ID降序排列（含发文数用于等级计算）
        $query = "SELECT u.id, u.username, u.nickname, u.avatar, u.background_image, u.role, u.status, u.ban_expire, u.mute_expire, u.created_at, u.level,
                  (SELECT COUNT(*) FROM articles a WHERE a.user_id = u.id) AS article_count
                  FROM users u ORDER BY u.id DESC LIMIT :limit OFFSET :offset";
        $stmt = $db->prepare($query);
        $stmt->bindParam(":limit", $limit, PDO::PARAM_INT);
        $stmt->bindParam(":offset", $offset, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 等级：手动 level > 0 用指定值；否则按发文数阈值 5,10,30,60,80,100,120,140,160,180（最高 10 级）
        $levelThresholds = array(5, 10, 30, 60, 80, 100, 120, 140, 160, 180);
        foreach ($result as &$u) {
            $cnt = isset($u['article_count']) ? (int)$u['article_count'] : 0;
            $manual = isset($u['level']) ? (int)$u['level'] : 0;
            if ($manual > 0) {
                $u['level'] = min(10, $manual);
            } else {
                $u['level'] = 0;
                foreach ($levelThresholds as $lv => $need) {
                    if ($cnt >= $need) {
                        $u['level'] = $lv + 1;
                    }
                }
            }
        }
        unset($u);

        http_response_code(200);
        echo json_encode(array("message" => "获取成功", "code" => 200, "data" => $result, "total" => $total, "page" => $page, "limit" => $limit));
        break;

    // POST请求：添加用户
    case 'POST':
        $rawData = file_get_contents("php://input");
        $data = json_decode($rawData);

        if (!empty($data->username) && !empty($data->password)) {
            $hashedPassword = password_hash($data->password, PASSWORD_DEFAULT);
            $query = "INSERT INTO users (username, password, nickname, role, created_at) VALUES (:username, :password, :nickname, :role, NOW())";
            $stmt = $db->prepare($query);
            $stmt->bindParam(":username", $data->username);
            $stmt->bindParam(":password", $hashedPassword);
            $stmt->bindParam(":nickname", $data->nickname);
            $stmt->bindParam(":role", $data->role);
            if ($stmt->execute()) {
                // 同步 user_roles 表（角色体系一致性）
                $userId = $db->lastInsertId();
                if (!empty($data->role)) {
                    $roleQuery = "SELECT id FROM roles WHERE name = :name";
                    $roleStmt = $db->prepare($roleQuery);
                    $roleStmt->bindValue(':name', $data->role);
                    $roleStmt->execute();
                    $roleId = $roleStmt->fetchColumn();
                    if ($roleId) {
                        $urStmt = $db->prepare("INSERT INTO user_roles (user_id, role_id) VALUES (:user_id, :role_id)");
                        $urStmt->bindValue(':user_id', $userId);
                        $urStmt->bindValue(':role_id', $roleId);
                        $urStmt->execute();
                    }
                }
                http_response_code(201);
                echo json_encode(array("message" => "创建成功", "code" => 201));
            } else {
                http_response_code(503);
                echo json_encode(array("message" => "创建失败", "code" => 503));
            }
        } else {
            http_response_code(400);
            echo json_encode(array("message" => "用户名和密码不能为空", "code" => 400));
        }
        break;

    // PUT请求：更新用户
    case 'PUT':
        $rawData = file_get_contents("php://input");
        $data = json_decode($rawData);

        if (!empty($data->id)) {
            $updateFields = [];
            $params = [];

            if (isset($data->username)) { $updateFields[] = "username=:username"; $params[":username"] = $data->username; }
            if (isset($data->nickname)) { $updateFields[] = "nickname=:nickname"; $params[":nickname"] = $data->nickname; }
            // 手动等级：0=自动按发文数，1-10=手动指定
            if (isset($data->level)) {
                $lv = max(0, min(10, (int)$data->level));
                $updateFields[] = "level=:level";
                $params[":level"] = $lv;
            }
            if (isset($data->role)) {
                $updateFields[] = "role=:role";
                $params[":role"] = $data->role;
                // 同步 user_roles 表（角色体系一致性）
                $roleQuery = "SELECT id FROM roles WHERE name = :name";
                $roleStmt = $db->prepare($roleQuery);
                $roleStmt->bindValue(':name', $data->role);
                $roleStmt->execute();
                $roleId = $roleStmt->fetchColumn();
                if ($roleId) {
                    $delStmt = $db->prepare("DELETE FROM user_roles WHERE user_id = :user_id");
                    $delStmt->bindValue(':user_id', $data->id);
                    $delStmt->execute();
                    $urStmt = $db->prepare("INSERT INTO user_roles (user_id, role_id) VALUES (:user_id, :role_id)");
                    $urStmt->bindValue(':user_id', $data->id);
                    $urStmt->bindValue(':role_id', $roleId);
                    $urStmt->execute();
                }
            }
            if (isset($data->status)) { $updateFields[] = "status=:status"; $params[":status"] = (int)$data->status; }
            // 封禁/禁言到期时间（null/空=解除清空为NULL；datetime=到期自动解除）
            // 注意：JSON null 解码为 PHP null，isset(null)=false 会漏掉"解除"，故用 property_exists；
            //       PDO execute 数组里 PHP null 会被当成空串写入 datetime 列而清不掉，空值改用 SQL 字面量 = NULL
            if (property_exists($data, 'ban_expire')) {
                $be = $data->ban_expire;
                if ($be === null || $be === '' || $be === '0' || $be === '0000-00-00 00:00:00' || $be === '0000-00-00 00:00:00.000000') {
                    $updateFields[] = "ban_expire = NULL";
                } else {
                    $updateFields[] = "ban_expire=:ban_expire";
                    $params[":ban_expire"] = $be;
                }
            }
            if (property_exists($data, 'mute_expire')) {
                $me = $data->mute_expire;
                if ($me === null || $me === '' || $me === '0' || $me === '0000-00-00 00:00:00' || $me === '0000-00-00 00:00:00.000000') {
                    $updateFields[] = "mute_expire = NULL";
                } else {
                    $updateFields[] = "mute_expire=:mute_expire";
                    $params[":mute_expire"] = $me;
                }
            }
            if (isset($data->avatar)) { $updateFields[] = "avatar=:avatar"; $params[":avatar"] = $data->avatar; }
            if (isset($data->background_image)) { $updateFields[] = "background_image=:background_image"; $params[":background_image"] = $data->background_image; }
            if (!empty($data->password)) {
                $hashedPassword = password_hash($data->password, PASSWORD_DEFAULT);
                $updateFields[] = "password=:password";
                $params[":password"] = $hashedPassword;
            }

            if (empty($updateFields)) {
                http_response_code(400);
                echo json_encode(array("message" => "没有要更新的字段", "code" => 400));
                exit;
            }

            $query = "UPDATE users SET " . implode(", ", $updateFields) . " WHERE id=:id";
            $params[":id"] = $data->id;
            $stmt = $db->prepare($query);

            if ($stmt->execute($params)) {
                // 改了用户名时失效其 token 缓存（缓存里含 username，下次校验自动重新回填）
                if (isset($data->username)) {
                    TokenAuth::forgetUserToken($db, $data->id);
                }
                http_response_code(200);
                echo json_encode(array("message" => "更新成功", "code" => 200));
            } else {
                http_response_code(503);
                echo json_encode(array("message" => "更新失败", "code" => 503));
            }
        } else {
            http_response_code(400);
            echo json_encode(array("message" => "缺少ID", "code" => 400));
        }
        break;

    // DELETE请求：删除用户
    case 'DELETE':
        $id = isset($_GET['id']) ? $_GET['id'] : 0;
        if (empty($id)) {
            http_response_code(400);
            echo json_encode(array("message" => "ID不能为空", "code" => 400));
            exit;
        }
        // 删除用户前失效其 token 缓存（避免已删用户的 token 在缓存 TTL 内仍被认作登录）
        TokenAuth::forgetUserToken($db, $id);
        $query = "DELETE FROM users WHERE id = :id";
        $stmt = $db->prepare($query);
        $stmt->bindParam(":id", $id);
        if ($stmt->execute()) {
            http_response_code(200);
            echo json_encode(array("message" => "删除成功", "code" => 200));
        } else {
            http_response_code(503);
            echo json_encode(array("message" => "删除失败", "code" => 503));
        }
        break;

    default:
        http_response_code(405);
        echo json_encode(array("message" => "方法不允许", "code" => 405));
        break;
}
?>