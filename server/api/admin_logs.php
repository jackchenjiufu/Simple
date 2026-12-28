<?php
// 启动session，用于管理员认证
require_once __DIR__ . '/../config/Session.php';
Session::start();
require_once __DIR__ . "/cors_headers.php";
require_once __DIR__ . '/admin_auth.php';
checkAdminAuth("manage_logs");

// 引入数据库连接类
include_once __DIR__ . '/../config/Database.php';

// 创建数据库实例
$database = new Database();
// 获取数据库连接
$db = $database->getConnection();

// 检查并创建logs表
$checkTableQuery = "SHOW TABLES LIKE 'logs'";
$tableExists = $db->query($checkTableQuery)->rowCount() > 0;

if (!$tableExists) {
    // 创建logs表
    $createTableQuery = "CREATE TABLE logs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL COMMENT '用户ID',
        type VARCHAR(50) NOT NULL COMMENT '日志类型',
        action VARCHAR(100) NOT NULL COMMENT '操作',
        message TEXT NOT NULL COMMENT '日志消息',
        ip_address VARCHAR(45) NOT NULL COMMENT 'IP地址',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
        INDEX idx_user_id (user_id),
        INDEX idx_type (type),
        INDEX idx_created_at (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='系统日志表';";
    $db->exec($createTableQuery);
}

// 获取请求方法（GET）
$method = $_SERVER['REQUEST_METHOD'];

// 根据请求方法执行不同操作
switch ($method) {
    // GET请求：获取日志列表
    case 'GET':
        // 获取查询参数
        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 10;
        $offset = ($page - 1) * $limit;
        $type = isset($_GET['type']) ? $_GET['type'] : null;
        $user_id = isset($_GET['user_id']) ? $_GET['user_id'] : null;
        $search = isset($_GET['search']) ? trim($_GET['search']) : '';

        // 构建查询条件
        $whereClause = '';
        $params = array();

        $conditions = array();
        if ($type) {
            $conditions[] = "l.type = :type";
            $params[":type"] = $type;
        }
        if ($user_id) {
            $conditions[] = "l.user_id = :user_id";
            $params[":user_id"] = $user_id;
        }
        if ($search !== '') {
            $conditions[] = "(l.message LIKE :kw1 OR l.action LIKE :kw2 OR u.username LIKE :kw3 OR l.ip_address LIKE :kw4)";
            $kw = '%' . $search . '%';
            $params[":kw1"] = $kw;
            $params[":kw2"] = $kw;
            $params[":kw3"] = $kw;
            $params[":kw4"] = $kw;
        }
        
        if (!empty($conditions)) {
            $whereClause = " WHERE " . implode(" AND ", $conditions);
        }
        
        // 准备SQL查询语句，查询所有日志
        $query = "SELECT 
                    l.id, 
                    l.user_id, 
                    l.type, 
                    l.action, 
                    l.message, 
                    l.ip_address, 
                    l.created_at,
                    u.username, 
                    u.nickname
                FROM logs l 
                LEFT JOIN users u ON l.user_id = u.id 
                $whereClause
                ORDER BY l.created_at DESC
                LIMIT :limit OFFSET :offset";
        // 预处理SQL语句
        $stmt = $db->prepare($query);
        
        // 显式绑定参数类型，确保limit和offset被当作整数处理
        if ($type) {
            $stmt->bindParam(":type", $type);
        }
        if ($user_id) {
            $stmt->bindParam(":user_id", $user_id, PDO::PARAM_INT);
        }
        if ($search !== '') {
            $stmt->bindParam(":kw1", $kw);
            $stmt->bindParam(":kw2", $kw);
            $stmt->bindParam(":kw3", $kw);
            $stmt->bindParam(":kw4", $kw);
        }
        $stmt->bindParam(":limit", $limit, PDO::PARAM_INT);
        $stmt->bindParam(":offset", $offset, PDO::PARAM_INT);
        
        // 执行查询
        $stmt->execute();
        // 获取所有结果
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // 获取总数（需 JOIN users 以支持搜索条件中的 u.username）
        $countQuery = "SELECT COUNT(*) as total FROM logs l LEFT JOIN users u ON l.user_id = u.id $whereClause";
        $countStmt = $db->prepare($countQuery);

        // 为总数查询绑定参数（含搜索关键词）
        if ($type) {
            $countStmt->bindParam(":type", $type);
        }
        if ($user_id) {
            $countStmt->bindParam(":user_id", $user_id, PDO::PARAM_INT);
        }
        if ($search !== '') {
            $countStmt->bindParam(":kw1", $kw);
            $countStmt->bindParam(":kw2", $kw);
            $countStmt->bindParam(":kw3", $kw);
            $countStmt->bindParam(":kw4", $kw);
        }
        $countStmt->execute();
        $total = $countStmt->fetch(PDO::FETCH_ASSOC)['total'];
        
        // 返回200成功状态码
        http_response_code(200);
        // 返回JSON响应
        echo json_encode(array("message" => "获取成功", "code" => 200, "data" => $result, "total" => $total, "page" => $page, "limit" => $limit));
        break;

    // 其他请求方法：返回405方法不允许
    default:
        http_response_code(405);
        // 返回JSON响应
        echo json_encode(array("message" => "方法不允许", "code" => 405));
        break;
}
?>