<?php
/**
 * AI 操作记录查询 API（独立 AI 审计页）
 * GET: 分页获取 AI 客服/超管指令的操作记录
 *
 * 数据源：feedback_replies 中来源为 AI 的记录
 *   - ai_reply        : AI 客服自动回复（含密码重置/举报回执等）
 *   - super_admin_cmd : AI 代执行超管管理指令（改密/禁言/封禁等）
 * 关联 feedback 取用户与反馈原文，便于追踪 AI 每次动作。
 *
 * 支持：分页、按来源筛选、按类型筛选、关键字搜索、时间范围。
 */
if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/../config/Session.php';
    Session::start();
}
require_once __DIR__ . '/cors_headers.php';
require_once __DIR__ . '/admin_auth.php';
checkAdminAuth("manage_logs");

include_once __DIR__ . '/../config/Database.php';

$db = (new Database())->getConnection();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(array("message" => "方法不允许", "code" => 405));
    exit;
}

$page  = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$limit = isset($_GET['limit']) ? max(1, min(100, (int)$_GET['limit'])) : 20;
$offset = ($page - 1) * $limit;

$source = isset($_GET['source']) ? trim($_GET['source']) : '';    // ai_reply / super_admin_cmd / manual / ''
$type   = isset($_GET['type']) ? trim($_GET['type']) : '';         // 反馈类型
$search = isset($_GET['search']) ? trim($_GET['search']) : '';     // 关键字
$dateFrom = isset($_GET['date_from']) ? trim($_GET['date_from']) : '';
$dateTo   = isset($_GET['date_to']) ? trim($_GET['date_to']) : '';

$where = ["r.role = 'admin'"];
$params = array();

if ($source !== '' && in_array($source, ['ai_reply', 'super_admin_cmd', 'manual'], true)) {
    $where[] = "r.source = :source";
    $params[':source'] = $source;
}
if ($type !== '') {
    $where[] = "f.type = :type";
    $params[':type'] = $type;
}
if ($search !== '') {
    $where[] = "(r.content LIKE :kw OR f.content LIKE :kf OR u.username LIKE :ku OR u.nickname LIKE :kn)";
    $kw = '%' . $search . '%';
    $params[':kw'] = $kw;
    $params[':kf'] = $kw;
    $params[':ku'] = $kw;
    $params[':kn'] = $kw;
}
if ($dateFrom !== '') {
    $where[] = "r.created_at >= :df";
    $params[':df'] = $dateFrom . ' 00:00:00';
}
if ($dateTo !== '') {
    $where[] = "r.created_at <= :dt";
    $params[':dt'] = $dateTo . ' 23:59:59';
}

$whereSql = implode(' AND ', $where);

$query = "SELECT r.id, r.feedback_id, r.source, r.content, r.created_at,
          f.type AS fb_type, f.content AS fb_content,
          u.id AS user_id, u.username, u.nickname
          FROM feedback_replies r
          INNER JOIN feedback f ON r.feedback_id = f.id
          LEFT JOIN users u ON f.user_id = u.id
          WHERE $whereSql
          ORDER BY r.id DESC
          LIMIT :lim OFFSET :off";
$stmt = $db->prepare($query);
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v);
}
$stmt->bindParam(':lim', $limit, PDO::PARAM_INT);
$stmt->bindParam(':off', $offset, PDO::PARAM_INT);
$stmt->execute();
$data = $stmt->fetchAll(PDO::FETCH_ASSOC);

$countQuery = "SELECT COUNT(*) as total
              FROM feedback_replies r
              INNER JOIN feedback f ON r.feedback_id = f.id
              LEFT JOIN users u ON f.user_id = u.id
              WHERE $whereSql";
$countStmt = $db->prepare($countQuery);
foreach ($params as $k => $v) {
    $countStmt->bindValue($k, $v);
}
$countStmt->execute();
$total = (int)$countStmt->fetch(PDO::FETCH_ASSOC)['total'];

// 各来源数量（供筛选标签角标）
$srcCounts = array();
try {
    $sc = $db->query("SELECT source, COUNT(*) n FROM feedback_replies WHERE role='admin' GROUP BY source");
    foreach ($sc->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $srcCounts[$row['source']] = (int)$row['n'];
    }
} catch (Exception $e) {
}

http_response_code(200);
echo json_encode(array(
    "message" => "获取成功", "code" => 200,
    "data" => $data, "total" => $total, "page" => $page, "limit" => $limit,
    "source_counts" => $srcCounts
), JSON_UNESCAPED_UNICODE);