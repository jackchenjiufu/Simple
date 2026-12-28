<?php
/**
 * admin_database.php - 数据库管理（管理员）
 *
 * GET  action=overview  → 数据库版本 + 表列表（引擎/行数/大小）
 * GET  action=structure → 表结构（SHOW FULL COLUMNS + SHOW INDEX + CREATE）
 * GET  action=data      → 表数据分页浏览（SELECT * LIMIT/OFFSET + 行数）
 * POST action=query     → 执行 SQL（只读语句直接执行；写语句需 confirm=1，并记录操作日志）
 *
 * 安全：table 名白名单正则；SQL 单语句限制（禁止多语句）；写操作需显式确认；长度限制
 */
require_once __DIR__ . '/../config/Session.php';
Session::start();
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");
header("Access-Control-Allow-Origin: *");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/admin_auth.php';
checkAdminAuth();

require_once __DIR__ . '/../config/Database.php';

$method = $_SERVER['REQUEST_METHOD'];
$input = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
$action = isset($_GET['action']) ? trim($_GET['action']) : (isset($input['action']) ? trim($input['action']) : 'overview');

/** 校验表名：仅字母数字下划线且存在于当前库（SHOW 语句不支持 PDO 占位符，白名单后拼接安全） */
function validTable($db, $table) {
    if (!preg_match('/^[a-z0-9_]+$/i', $table)) return false;
    $st = $db->query("SHOW TABLES LIKE '" . $table . "'");
    return $st->rowCount() > 0;
}

/** 记录操作日志 */
function logDbAction($db, $action, $detail) {
    try {
        $uid = isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : 0;
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $st = $db->prepare("INSERT INTO logs (user_id, type, action, message, ip_address, created_at) VALUES (?, 'database', ?, ?, ?, NOW())");
        $st->execute(array($uid, $action, mb_substr($detail, 0, 200), $ip));
    } catch (Exception $e) { /* 日志失败不影响主流程 */ }
}

try {
    $db = (new Database())->getConnection();

    if ($action === 'structure') {
        $table = trim($input['table'] ?? ($_GET['table'] ?? ''));
        if (!validTable($db, $table)) { http_response_code(400); echo json_encode(array('code'=>400,'message'=>'无效的表名'), JSON_UNESCAPED_UNICODE); exit; }
        $cols = $db->query("SHOW FULL COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
        $indexes = $db->query("SHOW INDEX FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
        $create = $db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_ASSOC);
        echo json_encode(array(
            'code' => 200, 'message' => '成功',
            'data' => array('columns' => $cols, 'indexes' => $indexes, 'create_sql' => $create ? array_values($create)[1] : '')
        ), JSON_UNESCAPED_UNICODE);

    } elseif ($action === 'data') {
        $table = trim($input['table'] ?? ($_GET['table'] ?? ''));
        $page = max(1, (int)($input['page'] ?? ($_GET['page'] ?? 1)));
        $limit = min(100, max(1, (int)($input['limit'] ?? ($_GET['limit'] ?? 50))));
        if (!validTable($db, $table)) { http_response_code(400); echo json_encode(array('code'=>400,'message'=>'无效的表名'), JSON_UNESCAPED_UNICODE); exit; }
        $offset = ($page - 1) * $limit;
        $cols = $db->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
        $colNames = array_map(function ($c) { return $c['Field']; }, $cols);
        $count = (int)$db->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
        $rows = $db->query("SELECT * FROM `$table` LIMIT $limit OFFSET $offset")->fetchAll(PDO::FETCH_ASSOC);
        // 单行超长字段截断显示
        foreach ($rows as &$row) {
            foreach ($row as $k => &$v) {
                if (is_string($v) && mb_strlen($v) > 120) $v = mb_substr($v, 0, 120) . '…';
            }
            unset($v);
        }
        unset($row);
        echo json_encode(array(
            'code' => 200, 'message' => '成功',
            'data' => array('columns' => $colNames, 'rows' => $rows, 'total' => $count, 'page' => $page, 'limit' => $limit)
        ), JSON_UNESCAPED_UNICODE);

    } elseif ($action === 'query' && $method === 'POST') {
        $sql = trim($input['sql'] ?? '');
        if ($sql === '') { http_response_code(400); echo json_encode(array('code'=>400,'message'=>'SQL 不能为空'), JSON_UNESCAPED_UNICODE); exit; }
        if (mb_strlen($sql) > 4000) { http_response_code(400); echo json_encode(array('code'=>400,'message'=>'SQL 过长（限 4000 字符）'), JSON_UNESCAPED_UNICODE); exit; }
        if (preg_match('/;\s*(SELECT|INSERT|UPDATE|DELETE|ALTER|DROP|CREATE|TRUNCATE|RENAME|GRANT)/i', $sql)) {
            http_response_code(400); echo json_encode(array('code'=>400,'message'=>'禁止多语句执行，一次仅允许一条 SQL'), JSON_UNESCAPED_UNICODE); exit;
        }
        $isRead = (bool)preg_match('/^(SELECT|SHOW|DESC|DESCRIBE|EXPLAIN|PRAGMA)\b/i', $sql);
        if (!$isRead && ($input['confirm'] ?? '') !== '1') {
            http_response_code(400); echo json_encode(array('code'=>400,'message'=>'写操作需二次确认（confirm=1）'), JSON_UNESCAPED_UNICODE); exit;
        }
        try {
            $stmt = $db->query($sql);
            if ($isRead) {
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $cols = $stmt->columnCount() > 0 ? array_keys($rows[0] ?? array()) : array();
                echo json_encode(array('code'=>200,'message'=>'查询成功','data'=>array('columns'=>$cols,'rows'=>$rows,'affected'=>null)), JSON_UNESCAPED_UNICODE);
            } else {
                $affected = $stmt ? $stmt->rowCount() : 0;
                logDbAction($db, 'SQL执行', $sql);
                echo json_encode(array('code'=>200,'message'=>'执行成功，影响 ' . $affected . ' 行','data'=>array('affected'=>$affected)), JSON_UNESCAPED_UNICODE);
            }
        } catch (Exception $e) {
            http_response_code(400);
            echo json_encode(array('code'=>400,'message'=>'SQL 执行失败: ' . $e->getMessage()), JSON_UNESCAPED_UNICODE);
        }

    } else { // overview
        $version = $db->query("SELECT VERSION()")->fetchColumn();
        $tables = array();
        $totalData = 0; $totalIndex = 0;
        foreach ($db->query("SHOW TABLE STATUS") as $t) {
            // 精确行数（SHOW TABLE STATUS 的 Rows 是 InnoDB 估算值，大表不准确）
            $name = $t['Name'];
            try {
                $cntSt = $db->prepare("SELECT COUNT(*) FROM `" . $name . "`");
                $cntSt->execute();
                $rowCnt = (int)$cntSt->fetchColumn();
            } catch (Exception $e) {
                $rowCnt = (int)$t['Rows'];
            }
            $tables[] = array(
                'name' => $name, 'engine' => $t['Engine'],
                'rows' => $rowCnt,
                'data_size' => (int)$t['Data_length'],
                'index_size' => (int)$t['Index_length'],
                'collation' => $t['Collation'] ?? '',
                'comment' => $t['Comment'] ?? ''
            );
            $totalData += (int)$t['Data_length']; $totalIndex += (int)$t['Index_length'];
        }
        echo json_encode(array(
            'code' => 200, 'message' => '成功',
            'data' => array(
                'version' => $version,
                'database' => $db->query("SELECT DATABASE()")->fetchColumn(),
                'tables' => $tables,
                'table_count' => count($tables),
                'total_data' => $totalData,
                'total_index' => $totalIndex
            )
        ), JSON_UNESCAPED_UNICODE);
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(array('code' => 500, 'message' => '操作失败: ' . $e->getMessage()), JSON_UNESCAPED_UNICODE);
}
