<?php
/**
 * admin_comments.php - 文章评论管理 API
 * GET:    评论列表（分页 + 筛选）
 * PUT:    置顶 / 隐藏 / 恢复
 * DELETE: 删除评论（连带子评论）
 */

require_once __DIR__ . '/../config/Session.php';
Session::start();
require_once __DIR__ . "/cors_headers.php";
require_once __DIR__ . '/admin_auth.php';

checkAdminAuth("manage_comments");

include_once __DIR__ . '/../config/Database.php';

$database = new Database();
$db = $database->getConnection();

$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'GET':
        $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
        $limit = isset($_GET['limit']) ? max(1, min(100, (int)$_GET['limit'])) : 10;
        $offset = ($page - 1) * $limit;
        $status = isset($_GET['status']) ? (int)$_GET['status'] : -1; // -1=全部
        $search = isset($_GET['search']) ? trim($_GET['search']) : '';
        $articleId = isset($_GET['article_id']) ? (int)$_GET['article_id'] : 0;

        $where = array();
        $params = array();
        if ($status >= 0) {
            $where[] = "c.status = :status";
            $params[':status'] = $status;
        }
        if ($articleId > 0) {
            $where[] = "c.article_id = :article_id";
            $params[':article_id'] = $articleId;
        }
        if ($search !== '') {
            $where[] = "(c.content LIKE :kw1 OR u.username LIKE :kw2 OR a.title LIKE :kw3)";
            $kw = '%' . $search . '%';
            $params[':kw1'] = $kw;
            $params[':kw2'] = $kw;
            $params[':kw3'] = $kw;
        }
        $whereSql = empty($where) ? '' : ' WHERE ' . implode(' AND ', $where);

        $query = "SELECT c.*, a.title AS article_title, u.username, u.nickname, u.avatar
                  FROM comments c
                  LEFT JOIN articles a ON c.article_id = a.id
                  LEFT JOIN users u ON c.user_id = u.id
                  $whereSql
                  ORDER BY c.is_top DESC, c.id DESC
                  LIMIT :limit OFFSET :offset";
        $stmt = $db->prepare($query);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 统计各状态数量
        $countQuery = "SELECT COUNT(*) as total FROM comments c
                       LEFT JOIN articles a ON c.article_id = a.id
                       LEFT JOIN users u ON c.user_id = u.id $whereSql";
        $countStmt = $db->prepare($countQuery);
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v);
        }
        $countStmt->execute();
        $total = (int)$countStmt->fetch(PDO::FETCH_ASSOC)['total'];

        $statusCounts = array('0' => 0, '1' => 0);
        $sc = $db->query("SELECT status, COUNT(*) as n FROM comments GROUP BY status");
        foreach ($sc as $row) {
            $statusCounts[(string)$row['status']] = (int)$row['n'];
        }

        http_response_code(200);
        echo json_encode(array(
            "message" => "获取成功", "code" => 200,
            "data" => $result, "total" => $total,
            "status_counts" => $statusCounts,
            "page" => $page, "limit" => $limit
        ), JSON_UNESCAPED_UNICODE);
        break;

    case 'PUT':
        $input = json_decode(file_get_contents("php://input"), true);
        $id = isset($input['id']) ? (int)$input['id'] : 0;
        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(array("message" => "缺少评论ID", "code" => 400));
            exit;
        }
        $fields = array();
        $params = array(':id' => $id);
        // 置顶切换
        if (isset($input['is_top'])) {
            $fields[] = "is_top = :is_top";
            $params[':is_top'] = $input['is_top'] ? 1 : 0;
        }
        // 隐藏/恢复
        if (isset($input['status'])) {
            $fields[] = "status = :status";
            $params[':status'] = (int)$input['status'];
        }
        if (empty($fields)) {
            http_response_code(400);
            echo json_encode(array("message" => "无更新字段", "code" => 400));
            exit;
        }
        $query = "UPDATE comments SET " . implode(', ', $fields) . " WHERE id = :id";
        $stmt = $db->prepare($query);
        $stmt->execute($params);
        http_response_code(200);
        echo json_encode(array("message" => "更新成功", "code" => 200), JSON_UNESCAPED_UNICODE);
        break;

    case 'DELETE':
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(array("message" => "缺少评论ID", "code" => 400));
            exit;
        }
        // 删除评论及其子评论
        $delReplies = $db->prepare("DELETE FROM comments WHERE parent_id = :id");
        $delReplies->execute(array(':id' => $id));
        $delMain = $db->prepare("DELETE FROM comments WHERE id = :id");
        $delMain->execute(array(':id' => $id));
        http_response_code(200);
        echo json_encode(array("message" => "删除成功", "code" => 200), JSON_UNESCAPED_UNICODE);
        break;

    default:
        http_response_code(405);
        echo json_encode(array("message" => "方法不允许", "code" => 405));
        break;
}
