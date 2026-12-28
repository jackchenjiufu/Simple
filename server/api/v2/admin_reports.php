<?php
/**
 * admin_reports.php - 举报管理 API
 * GET:    举报列表（分页 + 状态筛选 + 搜索）
 * PUT:    处理 / 驳回
 * DELETE: 删除举报记录
 *
 * v1 增补（全栈）：支持 content 举报对象（target_name 取 content.title）；
 * 举报原因枚举（spam/porn/abuse/infringement/other）输出中文 reason_label，
 * 并把 reason 统一替换为展示用中文文案（原枚举值保留在 reason_code）。
 */

if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . "/cors_headers.php";
require_once __DIR__ . '/admin_auth.php';

checkAdminAuth("manage_reports");

include_once __DIR__ . '/../config/Database.php';

$database = new Database();
$db = $database->getConnection();

$method = $_SERVER['REQUEST_METHOD'];

// 举报原因枚举 → 中文展示（PRD v1.0 §6.3）
function reportReasonLabel($reason) {
    $map = array(
        'spam'         => '垃圾广告',
        'porn'         => '色情低俗',
        'abuse'        => '人身攻击',
        'infringement' => '侵权',
        'other'        => '其他',
    );
    $key = strtolower(trim((string)$reason));
    return isset($map[$key]) ? $map[$key] : (string)$reason;
}

// 目标信息字段（按类型 JOIN）
function targetSelect() {
    return "CASE r.target_type
        WHEN 'user' THEN u2.username
        WHEN 'message' THEN CONCAT('消息#', r.target_id)
        WHEN 'article' THEN a.title
        WHEN 'content' THEN LEFT(co.title, 50)
        WHEN 'comment' THEN LEFT(c.content, 50)
        ELSE CONCAT(r.target_type, '#', r.target_id)
    END AS target_name";
}

switch ($method) {
    case 'GET':
        $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
        $limit = isset($_GET['limit']) ? max(1, min(100, (int)$_GET['limit'])) : 10;
        $offset = ($page - 1) * $limit;
        $status = isset($_GET['status']) ? (int)$_GET['status'] : -1; // -1=全部
        $type = isset($_GET['type']) ? trim($_GET['type']) : '';
        $search = isset($_GET['search']) ? trim($_GET['search']) : '';

        $where = array();
        $params = array();
        if ($status >= 0) {
            $where[] = "r.status = :status";
            $params[':status'] = $status;
        }
        if ($type !== '' && in_array($type, array('user', 'message', 'article', 'comment', 'content'), true)) {
            $where[] = "r.target_type = :type";
            $params[':type'] = $type;
        }
        if ($search !== '') {
            $kw = '%' . $search . '%';
            $where[] = "(r.reason LIKE :kw1 OR r.detail LIKE :kw2 OR u1.username LIKE :kw3 OR u2.username LIKE :kw4)";
            $params[':kw1'] = $kw;
            $params[':kw2'] = $kw;
            $params[':kw3'] = $kw;
            $params[':kw4'] = $kw;
            // 按中文原因名搜索时映射回枚举值
            $matchedCodes = array();
            foreach (array('spam' => '垃圾广告', 'porn' => '色情低俗', 'abuse' => '人身攻击', 'infringement' => '侵权', 'other' => '其他') as $code => $label) {
                if (mb_strpos($label, $search) !== false) $matchedCodes[] = $code;
            }
            if (!empty($matchedCodes)) {
                $holders = array();
                foreach ($matchedCodes as $i => $code) {
                    $k = ':rc' . $i;
                    $holders[] = $k;
                    $params[$k] = $code;
                }
                $where[count($where) - 1] = "(r.reason LIKE :kw1 OR r.detail LIKE :kw2 OR u1.username LIKE :kw3 OR u2.username LIKE :kw4 OR r.reason IN (" . implode(',', $holders) . "))";
            }
        }
        $whereSql = empty($where) ? '' : ' WHERE ' . implode(' AND ', $where);

        $target = targetSelect();
        $query = "SELECT r.*, u1.username AS reporter_name, u1.nickname AS reporter_nick, $target
                  FROM reports r
                  LEFT JOIN users u1 ON r.reporter_id = u1.id
                  LEFT JOIN users u2 ON r.target_type = 'user' AND r.target_id = u2.id
                  LEFT JOIN articles a ON r.target_type = 'article' AND r.target_id = a.id
                  LEFT JOIN content co ON r.target_type = 'content' AND r.target_id = co.id
                  LEFT JOIN comments c ON r.target_type = 'comment' AND r.target_id = c.id
                  $whereSql
                  ORDER BY r.status ASC, r.id DESC
                  LIMIT :limit OFFSET :offset";
        $stmt = $db->prepare($query);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($result as $i => $row) {
            $result[$i]['reason_code'] = isset($row['reason']) ? $row['reason'] : '';
            $result[$i]['reason_label'] = reportReasonLabel(isset($row['reason']) ? $row['reason'] : '');
            $result[$i]['reason'] = $result[$i]['reason_label'];
        }

        $countQuery = "SELECT COUNT(*) as total FROM reports r
                       LEFT JOIN users u1 ON r.reporter_id = u1.id
                       LEFT JOIN users u2 ON r.target_type = 'user' AND r.target_id = u2.id
                       $whereSql";
        $countStmt = $db->prepare($countQuery);
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v);
        }
        $countStmt->execute();
        $total = (int)$countStmt->fetch(PDO::FETCH_ASSOC)['total'];

        $statusCounts = array('0' => 0, '1' => 0, '2' => 0);
        $sc = $db->query("SELECT status, COUNT(*) as n FROM reports GROUP BY status");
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
        if ($id <= 0 || !isset($input['status'])) {
            http_response_code(400);
            echo json_encode(array("message" => "参数不完整", "code" => 400));
            exit;
        }
        $status = (int)$input['status'];
        if (!in_array($status, array(0, 1, 2), true)) {
            http_response_code(400);
            echo json_encode(array("message" => "无效状态", "code" => 400));
            exit;
        }
        $stmt = $db->prepare("UPDATE reports SET status = ? WHERE id = ?");
        $stmt->execute(array($status, $id));
        http_response_code(200);
        echo json_encode(array("message" => "更新成功", "code" => 200), JSON_UNESCAPED_UNICODE);
        break;

    case 'DELETE':
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if ($id <= 0) {
            http_response_code(400);
            echo json_encode(array("message" => "缺少ID", "code" => 400));
            exit;
        }
        $stmt = $db->prepare("DELETE FROM reports WHERE id = ?");
        $stmt->execute(array($id));
        http_response_code(200);
        echo json_encode(array("message" => "删除成功", "code" => 200), JSON_UNESCAPED_UNICODE);
        break;

    default:
        http_response_code(405);
        echo json_encode(array("message" => "方法不允许", "code" => 405));
        break;
}
