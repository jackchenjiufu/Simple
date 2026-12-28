<?php
/**
 * 管理员反馈管理 API
 * GET: 获取反馈列表
 * PUT: 更新状态或添加回复
 * DELETE: 删除反馈
 *
 * 支持两种认证方式：
 * 1. Session 认证 — 标准 PHP 会话（admin_login.php 登录后）
 * 2. Token 认证 — admin_token=动态 Token 参数（admin-vue SPA 使用）
 */

if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/../config/Session.php';
    Session::start();
}

// 当通过 index.php 路由时，CORS 头已由 CorsMiddleware 设置
// 判断是否直接访问（非通过 index.php 路由）
$isDirectAccess = !isset($_GET['__route']);
if ($isDirectAccess) {
    require_once __DIR__ . "/cors_headers.php";
} else {
    header("Content-Type: application/json; charset=UTF-8");
}

// === 认证检查（Session + Token 双模式 + RBAC 权限校验）===
require_once __DIR__ . '/admin_auth.php';
checkAdminAuth("manage_feedback");

include_once __DIR__ . '/../config/Database.php';

$database = new Database();
$db = $database->getConnection();

$method = $_SERVER['REQUEST_METHOD'];

try {
    switch ($method) {
        case 'GET':
            // 获取反馈列表
            $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
            $limit = isset($_GET['limit']) ? max(1, min(100, (int)$_GET['limit'])) : 10;
            $offset = ($page - 1) * $limit;
            $status = isset($_GET['status']) ? $_GET['status'] : '';

            $whereClause = '';
            $params = array();

            if ($status !== '' && ctype_digit($status)) {
                $whereClause = " WHERE f.status = :status";
                $params[":status"] = intval($status);
            }

            $query = "SELECT
                        f.id,
                        f.user_id,
                        f.type,
                        f.content,
                        f.contact,
                        f.status,
                        f.reply,
                        f.created_at,
                        f.updated_at,
                        u.username,
                        u.nickname,
                        u.avatar
                    FROM feedback f
                    LEFT JOIN users u ON f.user_id = u.id
                    $whereClause
                    ORDER BY f.created_at DESC
                    LIMIT :limit OFFSET :offset";
            $stmt = $db->prepare($query);

            if (!empty($params)) {
                $stmt->bindParam(":status", $params[":status"], PDO::PARAM_INT);
            }
            $stmt->bindParam(":limit", $limit, PDO::PARAM_INT);
            $stmt->bindParam(":offset", $offset, PDO::PARAM_INT);

            $stmt->execute();
            $result = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // 附带多轮对话（含用户追问），管理端实时看到追问内容
            $ids = array_column($result, 'id');
            $repliesMap = [];
            if (!empty($ids)) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $replyStmt = $db->prepare("SELECT * FROM feedback_replies WHERE feedback_id IN ($placeholders) ORDER BY created_at ASC");
                $replyStmt->execute($ids);
                $allReplies = $replyStmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($allReplies as $r) {
                    $repliesMap[$r['feedback_id']][] = $r;
                }
            }
            foreach ($result as &$item) {
                $item['replies'] = $repliesMap[$item['id']] ?? [];
                $item['reply_count'] = count($item['replies']);
            }
            unset($item);

            $countQuery = "SELECT COUNT(*) as total FROM feedback f $whereClause";
            $countStmt = $db->prepare($countQuery);
            if (!empty($params)) {
                $countStmt->bindParam(":status", $params[":status"], PDO::PARAM_INT);
            }
            $countStmt->execute();
            $total = (int)$countStmt->fetch(PDO::FETCH_ASSOC)['total'];

            // 各状态数量（供前端筛选标签角标显示）
            $statusCounts = array();
            try {
                $statusCountQuery = "SELECT status, COUNT(*) as cnt FROM feedback GROUP BY status";
                $statusCountStmt = $db->prepare($statusCountQuery);
                $statusCountStmt->execute();
                foreach ($statusCountStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $statusCounts[(int)$row['status']] = (int)$row['cnt'];
                }
            } catch (PDOException $e) {
                $statusCounts = array();
            }

            http_response_code(200);
            echo json_encode(array(
                "message" => "获取成功",
                "code" => 200,
                "data" => $result,
                "total" => $total,
                "page" => $page,
                "limit" => $limit,
                "status_counts" => $statusCounts
            ), JSON_UNESCAPED_UNICODE);
            break;

        case 'PUT':
            // 更新状态或添加回复（写入 feedback_replies 表）
            $input = json_decode(file_get_contents("php://input"), true);
            $id = isset($input['id']) ? intval($input['id']) : 0;
            $status = isset($input['status']) ? intval($input['status']) : -1;
            $reply = isset($input['reply']) ? trim($input['reply']) : '';

            if (empty($id)) {
                http_response_code(400);
                echo json_encode(array("message" => "缺少反馈ID", "code" => 400));
                exit;
            }

            // 如果有回复内容，写入 feedback_replies 表
            if (!empty($reply)) {
                $stmt = $db->prepare("INSERT INTO feedback_replies (feedback_id, user_id, role, content, source) VALUES (:fid, 0, 'admin', :content, 'manual')");
                $stmt->bindParam(":fid", $id, PDO::PARAM_INT);
                $stmt->bindParam(":content", $reply);
                $stmt->execute();
                // 自动设置状态为已回复
                $status = 2;
            }

            // 更新状态
            if ($status >= 0 && $status <= 3) {
                $stmt = $db->prepare("UPDATE feedback SET status = :s WHERE id = :id");
                $stmt->bindParam(":s", $status, PDO::PARAM_INT);
                $stmt->bindParam(":id", $id, PDO::PARAM_INT);
                $stmt->execute();
            }

            http_response_code(200);
            echo json_encode(array("message" => "更新成功", "code" => 200));
            break;

        case 'DELETE':
            // 删除反馈 — 兼容 $_GET 和请求体两种方式
            $input = json_decode(file_get_contents("php://input"), true);
            $id = isset($_GET['id']) ? intval($_GET['id']) : (isset($input['id']) ? intval($input['id']) : 0);

            if (empty($id)) {
                http_response_code(400);
                echo json_encode(array("message" => "ID不能为空", "code" => 400));
                exit;
            }

            $query = "DELETE FROM feedback WHERE id = :id";
            $stmt = $db->prepare($query);
            $stmt->bindParam(":id", $id, PDO::PARAM_INT);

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
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(array("message" => "服务器错误，请稍后重试", "code" => 500));
}
?>
