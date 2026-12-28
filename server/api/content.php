<?php
/**
 * content.php - 内容管理API接口
 * 
 * 功能：
 * - 提供内容的创建、读取、更新、删除操作
 * - 支持内容列表查询和分页
 * - 自动检查并创建content表结构
 * - 提供完整的错误处理和响应
 * 
 * 请求方法：
 * - GET: 获取内容列表或单个内容
 * - POST: 创建新内容
 * - PUT: 更新内容
 * - DELETE: 删除内容
 * - OPTIONS: 处理预检请求
 */

// 设置CORS头，允许跨域请求
// 设置响应内容类型为JSON
require_once __DIR__ . '/cors_headers.php';
header("Content-Type: application/json; charset=UTF-8");
// 允许的请求方法
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
// 允许的请求头
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

// 处理OPTIONS请求
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// 引入数据库连接类
include_once __DIR__ . '/../config/Database.php';
// 来源展示映射 + content 条目格式化（PRD v0.6 §6.4）
require_once __DIR__ . '/source_name_helper.php';

/**
 * 解析当前登录用户（Bearer 优先，其次 Session）
 * @return int 用户ID，未登录返回 0
 */
if (!function_exists('contentAuthUser')) {
    function contentAuthUser($db) {
        $auth = '';
        if (isset($_SERVER['HTTP_AUTHORIZATION'])) $auth = $_SERVER['HTTP_AUTHORIZATION'];
        elseif (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (isset($headers['Authorization'])) $auth = $headers['Authorization'];
        }
        if (preg_match('/Bearer\s+(\S+)/i', (string)$auth, $m)) {
            $stmt = $db->prepare("SELECT id FROM users WHERE auth_token = ? UNION ALL SELECT user_id AS id FROM user_tokens WHERE token = ? LIMIT 1");
            $stmt->execute(array($m[1], $m[1]));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) return (int)$row['id'];
        }
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            @session_start();
        }
        return !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
    }
}

try {
    /**
     * 数据库连接和表结构检查
     */
    // 创建数据库连接
    $database = new Database();
    $db = $database->getConnection();
    
    // 检查content表是否存在，如果不存在则创建
    $checkTableSql = "SHOW TABLES LIKE 'content'";
    $checkTableStmt = $db->prepare($checkTableSql);
    $checkTableStmt->execute();
    $tableExists = $checkTableStmt->rowCount() > 0;
    
    if (!$tableExists) {
        /**
         * 创建content表结构
         * 字段说明：
         * - id: 自增主键
         * - user_id: 用户ID，外键
         * - title: 内容标题
         * - content: 内容详情
         * - image_url: 图片URL
         * - video_url: 视频URL
         * - likes: 点赞数
         * - comments: 评论数
         * - status: 内容状态（草稿、已发布、已删除）
         * - tags: 标签
         * - category: 分类
         * - created_at: 创建时间
         * - updated_at: 更新时间
         */
        $createTableSql = "CREATE TABLE content (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            title VARCHAR(255) NOT NULL,
            content TEXT,
            image_url VARCHAR(255),
            video_url VARCHAR(255),
            likes INT DEFAULT 0,
            comments INT DEFAULT 0,
            status ENUM('draft', 'published', 'deleted') DEFAULT 'published',
            tags VARCHAR(255),
            category VARCHAR(100) DEFAULT 'photography',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
        $createTableStmt = $db->prepare($createTableSql);
        $createTableStmt->execute();
    }
    
    // 获取请求方法
    $method = $_SERVER['REQUEST_METHOD'];
    
    /**
     * 处理不同的请求方法
     */
    switch ($method) {
        case 'GET':
            /**
             * GET请求处理
             * 功能：获取内容列表或单个内容
             * 
             * 单个内容请求：
             * - URL: /content.php?id=1
             * - 返回：单个内容详情
             * 
             * 内容列表请求：
             * - URL: /content.php?limit=20&offset=0&status=published
             * - 参数：
             *   - limit: 每页数量，默认20
             *   - offset: 偏移量，默认0
             *   - status: 内容状态，默认published
             * - 返回：内容列表，包含总数、分页信息
             */
            if (isset($_GET['id'])) {
                // 获取单个内容
                $id = $_GET['id'];
                // 关联查询users表，获取真实的用户名
                $sql = "SELECT c.*, u.username AS author FROM content c LEFT JOIN users u ON c.user_id = u.id WHERE c.id = ?";
                $stmt = $db->prepare($sql);
                $stmt->execute(array($id));
                $content = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($content) {
                    $content = contentFormatItem($content, $db);
                    http_response_code(200);
                    echo json_encode(array(
                        "message" => "获取内容成功",
                        "code" => 200,
                        "data" => $content
                    ), JSON_UNESCAPED_UNICODE);
                } else {
                    http_response_code(404);
                    echo json_encode(array(
                        "message" => "内容不存在",
                        "code" => 404
                    ), JSON_UNESCAPED_UNICODE);
                }
            } else {
                // 获取内容列表
                // sort=simple：首页两层排序（置顶 → 最新）；不传保持旧行为；其他值 400
                $sort = isset($_GET['sort']) ? $_GET['sort'] : '';
                if ($sort !== '' && $sort !== 'simple') {
                    http_response_code(400);
                    echo json_encode(array("message" => "sort 参数无效", "code" => 400), JSON_UNESCAPED_UNICODE);
                    exit;
                }
                $status = isset($_GET['status']) ? $_GET['status'] : 'published';
                // 分页：新参数 page/page_size 优先；否则沿用旧 limit/offset
                if (isset($_GET['page']) || isset($_GET['page_size'])) {
                    $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
                    $pageSize = isset($_GET['page_size']) ? (int)$_GET['page_size'] : 20;
                    $pageSize = max(1, min(100, $pageSize));
                    $limit = $pageSize;
                    $offset = ($page - 1) * $pageSize;
                } else {
                    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 20;
                    $offset = isset($_GET['offset']) ? (int)$_GET['offset'] : 0;
                    if ($limit < 1) $limit = 20;
                    if ($limit > 100) $limit = 100;
                    if ($offset < 0) $offset = 0;
                    $pageSize = $limit;
                    $page = (int)floor($offset / max(1, $limit)) + 1;
                }
                $orderBy = ($sort === 'simple') ? "c.is_pinned DESC, c.created_at DESC" : "c.created_at DESC";

                // 关联查询users表，获取真实的用户名
                $sql = "SELECT c.*, u.username AS author FROM content c LEFT JOIN users u ON c.user_id = u.id WHERE c.status = ? ORDER BY $orderBy LIMIT ? OFFSET ?";
                $stmt = $db->prepare($sql);
                $stmt->bindValue(1, $status);
                $stmt->bindValue(2, $limit, PDO::PARAM_INT);
                $stmt->bindValue(3, $offset, PDO::PARAM_INT);
                $stmt->execute();
                $contents = $stmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($contents as $i => $row) {
                    $contents[$i] = contentFormatItem($row, $db);
                }
                
                // 获取总数
                $countSql = "SELECT COUNT(*) FROM content WHERE status = ?";
                $countStmt = $db->prepare($countSql);
                $countStmt->execute(array($status));
                $total = (int)$countStmt->fetchColumn();
                
                http_response_code(200);
                echo json_encode(array(
                    "message" => "获取内容列表成功",
                    "code" => 200,
                    "data" => array(
                        "contents" => $contents,
                        "total" => $total,
                        "limit" => $limit,
                        "offset" => $offset,
                        "page" => $page,
                        "page_size" => $pageSize,
                        "has_more" => ($offset + $limit) < $total
                    )
                ), JSON_UNESCAPED_UNICODE);
            }
            break;
            
        case 'POST':
            /**
             * POST请求处理
             * 功能：创建新内容
             * 
             * 请求体：
             * {
             *   "user_id": 1,
             *   "title": "内容标题",
             *   "content": "内容详情",
             *   "image_url": "图片URL",
             *   "video_url": "视频URL",
             *   "tags": "标签1,标签2",
             *   "category": "分类",
             *   "status": "published"
             * }
             * 
             * 必需参数：
             * - user_id: 用户ID
             * - title: 内容标题
             * 
             * 可选参数：
             * - content: 内容详情
             * - image_url: 图片URL
             * - video_url: 视频URL
             * - tags: 标签
             * - category: 分类，默认photography
             * - status: 状态，默认published
             */
            $data = json_decode(file_get_contents('php://input'), true);
            if (!is_array($data)) $data = array();

            // ===== 图文发帖 type=image（OpenAPI v1.0.0；不带 type 走下面旧逻辑）=====
            if (isset($data['type']) && $data['type'] === 'image') {
                $userId = contentAuthUser($db);
                if ($userId <= 0) {
                    http_response_code(401);
                    echo json_encode(array("message" => "请先登录", "code" => 401), JSON_UNESCAPED_UNICODE);
                    exit;
                }

                $title = isset($data['title']) && is_string($data['title']) ? trim($data['title']) : '';
                $body = isset($data['content']) && is_string($data['content']) ? trim($data['content']) : '';
                $rawImages = isset($data['images']) && is_array($data['images']) ? $data['images'] : array();
                $images = array();
                foreach ($rawImages as $u) {
                    if (is_string($u) && trim($u) !== '') $images[] = trim($u);
                }
                $rawTags = isset($data['tags']) ? $data['tags'] : array();
                $tagList = array();
                if (is_string($rawTags)) {
                    foreach (preg_split('/[,，]/u', $rawTags) as $t) {
                        if (trim($t) !== '') $tagList[] = trim($t);
                    }
                } elseif (is_array($rawTags)) {
                    foreach ($rawTags as $t) {
                        if (is_string($t) && trim($t) !== '') $tagList[] = trim($t);
                    }
                }
                $category = isset($data['category']) && is_string($data['category']) && trim($data['category']) !== ''
                    ? trim($data['category']) : 'photography';

                if (mb_strlen($title, 'UTF-8') > 40) {
                    http_response_code(400);
                    echo json_encode(array("message" => "标题最多40字", "code" => 400), JSON_UNESCAPED_UNICODE);
                    exit;
                }
                $bodyLen = mb_strlen($body, 'UTF-8');
                if ($bodyLen < 1 || $bodyLen > 1000) {
                    http_response_code(400);
                    echo json_encode(array("message" => "内容需1-1000字", "code" => 400), JSON_UNESCAPED_UNICODE);
                    exit;
                }
                if (count($images) > 9) {
                    http_response_code(400);
                    echo json_encode(array("message" => "图片最多9张", "code" => 400), JSON_UNESCAPED_UNICODE);
                    exit;
                }
                if (count($tagList) > 3) {
                    http_response_code(400);
                    echo json_encode(array("message" => "标签最多3个", "code" => 400), JSON_UNESCAPED_UNICODE);
                    exit;
                }

                $imagesJson = json_encode(array_values($images), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $tagsStr = implode(',', array_slice($tagList, 0, 3));
                $insertSql = "INSERT INTO content (user_id, title, content, image_url, images, video_url, tags, category, status, source) VALUES (?, ?, ?, ?, ?, '', ?, ?, 'published', 'doo')";
                $insertStmt = $db->prepare($insertSql);
                $insertStmt->execute(array($userId, $title, $body, isset($images[0]) ? $images[0] : '', $imagesJson, $tagsStr, $category));
                $newId = $db->lastInsertId();

                $getStmt = $db->prepare("SELECT c.*, u.username AS author FROM content c LEFT JOIN users u ON c.user_id = u.id WHERE c.id = ?");
                $getStmt->execute(array($newId));
                $created = contentFormatItem($getStmt->fetch(PDO::FETCH_ASSOC), $db);

                http_response_code(201);
                echo json_encode(array(
                    "message" => "发布成功",
                    "code" => 201,
                    "data" => $created
                ), JSON_UNESCAPED_UNICODE);
                exit;
            }

            // ===== 视频发帖 type=video（OpenAPI v1.0.4；不带 type 走下面旧逻辑）=====
            if (isset($data['type']) && $data['type'] === 'video') {
                $userId = contentAuthUser($db);
                if ($userId <= 0) {
                    http_response_code(401);
                    echo json_encode(array("message" => "请先登录", "code" => 401), JSON_UNESCAPED_UNICODE);
                    exit;
                }

                $title = isset($data['title']) && is_string($data['title']) ? trim($data['title']) : '';
                $body = isset($data['content']) && is_string($data['content']) ? trim($data['content']) : '';
                $videoUrl = isset($data['video_url']) && is_string($data['video_url']) ? trim($data['video_url']) : '';
                $coverUrl = isset($data['image_url']) && is_string($data['image_url']) ? trim($data['image_url']) : '';
                $rawTags = isset($data['tags']) ? $data['tags'] : array();
                $tagList = array();
                if (is_string($rawTags)) {
                    foreach (preg_split('/[,，]/u', $rawTags) as $t) {
                        if (trim($t) !== '') $tagList[] = trim($t);
                    }
                } elseif (is_array($rawTags)) {
                    foreach ($rawTags as $t) {
                        if (is_string($t) && trim($t) !== '') $tagList[] = trim($t);
                    }
                }
                $category = isset($data['category']) && is_string($data['category']) && trim($data['category']) !== ''
                    ? trim($data['category']) : 'photography';

                if ($videoUrl === '') {
                    http_response_code(400);
                    echo json_encode(array("message" => "缺少视频地址", "code" => 400), JSON_UNESCAPED_UNICODE);
                    exit;
                }
                if (mb_strlen($videoUrl, 'UTF-8') > 255 || mb_strlen($coverUrl, 'UTF-8') > 255) {
                    http_response_code(400);
                    echo json_encode(array("message" => "地址过长", "code" => 400), JSON_UNESCAPED_UNICODE);
                    exit;
                }
                if (mb_strlen($title, 'UTF-8') > 40) {
                    http_response_code(400);
                    echo json_encode(array("message" => "标题最多40字", "code" => 400), JSON_UNESCAPED_UNICODE);
                    exit;
                }
                $bodyLen = mb_strlen($body, 'UTF-8');
                if ($bodyLen > 1000) {
                    http_response_code(400);
                    echo json_encode(array("message" => "内容最多1000字", "code" => 400), JSON_UNESCAPED_UNICODE);
                    exit;
                }
                if (count($tagList) > 3) {
                    http_response_code(400);
                    echo json_encode(array("message" => "标签最多3个", "code" => 400), JSON_UNESCAPED_UNICODE);
                    exit;
                }

                $tagsStr = implode(',', array_slice($tagList, 0, 3));
                $insertSql = "INSERT INTO content (user_id, title, content, image_url, images, video_url, tags, category, status, source) VALUES (?, ?, ?, ?, NULL, ?, ?, ?, 'published', 'doo')";
                $insertStmt = $db->prepare($insertSql);
                $insertStmt->execute(array($userId, $title, $body, $coverUrl, $videoUrl, $tagsStr, $category));
                $newId = $db->lastInsertId();

                $getStmt = $db->prepare("SELECT c.*, u.username AS author FROM content c LEFT JOIN users u ON c.user_id = u.id WHERE c.id = ?");
                $getStmt->execute(array($newId));
                $created = contentFormatItem($getStmt->fetch(PDO::FETCH_ASSOC), $db);

                http_response_code(201);
                echo json_encode(array(
                    "message" => "发布成功",
                    "code" => 201,
                    "data" => $created
                ), JSON_UNESCAPED_UNICODE);
                exit;
            }

            if (!isset($data['title']) || !isset($data['user_id'])) {
                throw new Exception('缺少必要的参数');
            }
            
            $user_id = $_SESSION["user_id"] ?? $data["user_id"];
            $title = $data['title'];
            $content = isset($data['content']) ? $data['content'] : '';
            $image_url = isset($data['image_url']) ? $data['image_url'] : '';
            $video_url = isset($data['video_url']) ? $data['video_url'] : '';
            $tags = isset($data['tags']) ? $data['tags'] : '';
            $category = isset($data['category']) ? $data['category'] : 'photography';
            $status = isset($data['status']) ? $data['status'] : 'published';
            
            $sql = "INSERT INTO content (user_id, title, content, image_url, video_url, tags, category, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt = $db->prepare($sql);
            $result = $stmt->execute(array($user_id, $title, $content, $image_url, $video_url, $tags, $category, $status));
            
            if ($result) {
                $id = $db->lastInsertId();
                
                // 获取创建的内容
                $getSql = "SELECT * FROM content WHERE id = ?";
                $getStmt = $db->prepare($getSql);
                $getStmt->execute(array($id));
                $createdContent = $getStmt->fetch(PDO::FETCH_ASSOC);
                
                http_response_code(201);
                echo json_encode(array(
                    "message" => "创建内容成功",
                    "code" => 201,
                    "data" => $createdContent
                ), JSON_UNESCAPED_UNICODE);
            } else {
                throw new Exception('创建内容失败');
            }
            break;
            
        case 'PUT':
            /**
             * PUT请求处理
             * 功能：更新内容
             * 
             * URL: /content.php?id=1
             * 
             * 请求体：
             * {
             *   "title": "新标题",
             *   "content": "新内容",
             *   "status": "published"
             * }
             * 
             * 可选更新字段：
             * - title: 内容标题
             * - content: 内容详情
             * - image_url: 图片URL
             * - video_url: 视频URL
             * - likes: 点赞数
             * - comments: 评论数
             * - status: 内容状态
             * - tags: 标签
             * - category: 分类
             */
            if (!isset($_GET['id'])) {
                throw new Exception('缺少内容ID');
            }
            
            $id = $_GET['id'];
            $data = json_decode(file_get_contents('php://input'), true);
            
            // 构建更新字段
            $updateFields = array();
            $params = array();
            
            if (isset($data['title'])) {
                $updateFields[] = "title = ?";
                $params[] = $data['title'];
            }
            if (isset($data['content'])) {
                $updateFields[] = "content = ?";
                $params[] = $data['content'];
            }
            if (isset($data['image_url'])) {
                $updateFields[] = "image_url = ?";
                $params[] = $data['image_url'];
            }
            if (isset($data['video_url'])) {
                $updateFields[] = "video_url = ?";
                $params[] = $data['video_url'];
            }
            if (isset($data['likes'])) {
                $updateFields[] = "likes = ?";
                $params[] = $data['likes'];
            }
            if (isset($data['comments'])) {
                $updateFields[] = "comments = ?";
                $params[] = $data['comments'];
            }
            if (isset($data['status'])) {
                $updateFields[] = "status = ?";
                $params[] = $data['status'];
            }
            if (isset($data['tags'])) {
                $updateFields[] = "tags = ?";
                $params[] = $data['tags'];
            }
            if (isset($data['category'])) {
                $updateFields[] = "category = ?";
                $params[] = $data['category'];
            }
            
            if (empty($updateFields)) {
                throw new Exception('没有需要更新的字段');
            }
            
            $params[] = $id;
            $sql = "UPDATE content SET " . implode(', ', $updateFields) . " WHERE id = ?";
            $stmt = $db->prepare($sql);
            $result = $stmt->execute($params);
            
            if ($result) {
                // 获取更新后的内容
                $getSql = "SELECT * FROM content WHERE id = ?";
                $getStmt = $db->prepare($getSql);
                $getStmt->execute(array($id));
                $updatedContent = $getStmt->fetch(PDO::FETCH_ASSOC);
                
                http_response_code(200);
                echo json_encode(array(
                    "message" => "更新内容成功",
                    "code" => 200,
                    "data" => $updatedContent
                ), JSON_UNESCAPED_UNICODE);
            } else {
                throw new Exception('更新内容失败');
            }
            break;
            
        case 'DELETE':
            /**
             * DELETE请求处理
             * 功能：删除内容
             * 
             * URL: /content.php?id=1
             * 
             * 参数：
             * - id: 内容ID
             */
            if (!isset($_GET['id'])) {
                throw new Exception('缺少内容ID');
            }
            
            $id = $_GET['id'];
            
            // 检查内容是否存在
            $checkSql = "SELECT * FROM content WHERE id = ?";
            $checkStmt = $db->prepare($checkSql);
            $checkStmt->execute(array($id));
            $contentExists = $checkStmt->rowCount() > 0;
            
            if (!$contentExists) {
                http_response_code(404);
                echo json_encode(array(
                    "message" => "内容不存在",
                    "code" => 404
                ), JSON_UNESCAPED_UNICODE);
                exit;
            }
            
            // 执行删除操作
            $sql = "DELETE FROM content WHERE id = ?";
            $stmt = $db->prepare($sql);
            $result = $stmt->execute(array($id));
            
            if ($result) {
                http_response_code(200);
                echo json_encode(array(
                    "message" => "删除内容成功",
                    "code" => 200
                ), JSON_UNESCAPED_UNICODE);
            } else {
                throw new Exception('删除内容失败');
            }
            break;
            
        default:
            throw new Exception('不支持的请求方法');
    }
    
} catch (Exception $e) {
    /**
     * 异常处理
     * 捕获所有执行过程中的异常，并返回统一的错误响应格式
     * 
     * 响应格式：
     * {
     *   "message": "错误信息",
     *   "code": 400
     * }
     */
    http_response_code(400);
    echo json_encode(array(
        "message" => $e->getMessage(),
        "code" => 400
    ), JSON_UNESCAPED_UNICODE);
}
?>