<?php
/**
 * 管理员加班管理 API
 * GET:  列出所有加班记录（支持筛选 user_id/month）
 * POST: 新增加班记录
 * PUT:  编辑加班记录
 * DELETE: 删除加班记录
 */
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/../config/Session.php';
Session::start();
require_once __DIR__ . '/admin_auth.php';
checkAdminAuth("manage_overtime");

require_once __DIR__ . '/../config/Database.php';
$db = (new Database())->getConnection();

// 确保表存在
$db->exec("CREATE TABLE IF NOT EXISTS overtime (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    date DATE NOT NULL,
    hours DECIMAL(5,2) NOT NULL DEFAULT 0,
    rate DECIMAL(8,2) NOT NULL DEFAULT 0,
    multiplier DECIMAL(3,1) NOT NULL DEFAULT 1.5,
    salary DECIMAL(10,2) NOT NULL DEFAULT 0,
    note VARCHAR(255) DEFAULT '',
    type VARCHAR(20) NOT NULL DEFAULT 'overtime' COMMENT 'overtime=加班费, comp=调休',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    INDEX idx_user_date (user_id, date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'GET':
        $type = $_GET['type'] ?? 'list';
        $userId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
        $month = $_GET['month'] ?? date('Y-m');

        if ($type === 'chart') {
            // 月度趋势（近12个月）
            $stmt = $db->query("SELECT DATE_FORMAT(date, '%Y-%m') as ym, SUM(CASE WHEN type='overtime' THEN hours ELSE 0 END) as ot_hours, SUM(CASE WHEN type='comp' THEN hours ELSE 0 END) as comp_hours FROM overtime GROUP BY ym ORDER BY ym DESC LIMIT 12");
            $monthly = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // 用户排名（当年）
            $year = date('Y');
            $stmt2 = $db->query("SELECT o.user_id, u.username, u.nickname, SUM(CASE WHEN o.type='overtime' THEN o.hours ELSE 0 END) as total_hours, SUM(CASE WHEN o.type='overtime' THEN o.salary ELSE 0 END) as total_salary, SUM(CASE WHEN o.type='comp' THEN o.hours ELSE 0 END) as comp_hours FROM overtime o LEFT JOIN users u ON o.user_id = u.id WHERE YEAR(o.date) = $year GROUP BY o.user_id ORDER BY total_hours DESC LIMIT 10");
            $ranking = $stmt2->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode(['code' => 200, 'data' => ['monthly' => array_reverse($monthly), 'ranking' => $ranking]], JSON_UNESCAPED_UNICODE);
            break;
        }

        $where = '';
        $params = [];
        if ($userId) { $where .= " AND o.user_id = ?"; $params[] = $userId; }
        $where .= " AND DATE_FORMAT(o.date, '%Y-%m') = ?";
        $params[] = $month;

        $stmt = $db->prepare("SELECT o.*, u.username, u.nickname FROM overtime o LEFT JOIN users u ON o.user_id = u.id WHERE 1=1 $where ORDER BY o.user_id, o.date DESC");
        $stmt->execute($params);
        $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(['code' => 200, 'data' => $records], JSON_UNESCAPED_UNICODE);
        break;

    case 'POST':
        $input = json_decode(file_get_contents('php://input'), true);
        $userId = (int)($input['user_id'] ?? 0);
        $date = $input['date'] ?? '';
        $hours = (float)($input['hours'] ?? 0);
        $rate = (float)($input['rate'] ?? 0);
        $multiplier = (float)($input['multiplier'] ?? 1.5);
        $note = $input['note'] ?? '';
        $type = $input['type'] ?? 'overtime';

        if (!$userId || !$date || $hours <= 0 || $rate <= 0) {
            http_response_code(400);
            echo json_encode(['code' => 400, 'message' => '参数不完整']);
            exit;
        }
        $salary = round($hours * $rate * $multiplier, 2);
        $stmt = $db->prepare("INSERT INTO overtime (user_id, date, hours, rate, multiplier, salary, note, type) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$userId, $date, $hours, $rate, $multiplier, $salary, $note, $type]);
        echo json_encode(['code' => 200, 'message' => '添加成功', 'id' => $db->lastInsertId()]);
        break;

    case 'PUT':
        $input = json_decode(file_get_contents('php://input'), true);
        $id = (int)($input['id'] ?? 0);
        $userId = (int)($input['user_id'] ?? 0);
        $date = $input['date'] ?? '';
        $hours = (float)($input['hours'] ?? 0);
        $rate = (float)($input['rate'] ?? 0);
        $multiplier = (float)($input['multiplier'] ?? 1.5);
        $note = $input['note'] ?? '';
        $type = $input['type'] ?? 'overtime';
        if (!$id || !$userId || !$date || $hours <= 0) {
            http_response_code(400);
            echo json_encode(['code' => 400, 'message' => '参数不完整']);
            exit;
        }
        $salary = round($hours * $rate * $multiplier, 2);
        $stmt = $db->prepare("UPDATE overtime SET date=?, hours=?, rate=?, multiplier=?, salary=?, note=?, type=? WHERE id=?");
        $stmt->execute([$date, $hours, $rate, $multiplier, $salary, $note, $type, $id]);
        echo json_encode(['code' => 200, 'message' => '更新成功']);
        break;

    case 'DELETE':
        $input = json_decode(file_get_contents('php://input'), true);
        $id = (int)($input['id'] ?? 0);
        if (!$id) { http_response_code(400); echo json_encode(['code'=>400,'message'=>'缺少ID']); exit; }
        $db->prepare("DELETE FROM overtime WHERE id=?")->execute([$id]);
        echo json_encode(['code' => 200, 'message' => '已删除']);
        break;
}
