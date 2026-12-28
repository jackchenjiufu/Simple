<?php
require_once __DIR__ . '/cors_headers.php';
require_once __DIR__ . '/../config/Cache.php';
if (session_status() === PHP_SESSION_NONE) session_start();
header("Content-Type: application/json; charset=UTF-8");

try {
    include_once __DIR__ . '/../config/Database.php';
    $database = new Database();
    $db = $database->getConnection();
    
    $method = $_SERVER['REQUEST_METHOD'];
    
    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
    } else {
        $input = $_GET;
    }
    if (!is_array($input)) $input = array();
    
    if ($method === 'POST') {
        $action = isset($input['action']) ? $input['action'] : '';
        
        if ($action === 'get_announcements') {
            // v1：支持 only_active=1 只返回启用中的公告；输出 is_active/is_pinned/sort_order 供后台管理
            $onlyActive = !empty($input['only_active']) && (string)$input['only_active'] === '1';
            $cacheKey = $onlyActive ? 'announcements:list:active' : 'announcements:list';
            $result = Cache::remember($cacheKey, 300, function () use ($db, $onlyActive) {
                $where = $onlyActive ? " WHERE is_active = 1" : "";
                $query = "SELECT id, title, content, created_at, updated_at, is_active, is_pinned, sort_order
                          FROM announcements" . $where . "
                          ORDER BY is_pinned DESC, sort_order DESC, created_at DESC";
                $stmt = $db->prepare($query);
                $stmt->execute();
                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            });
            
            http_response_code(200);
            echo json_encode(array(
                "message" => "获取成功",
                "code" => 200,
                "data" => $result
            ), JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'create_announcement') {
            // 统一 RBAC 鉴权（Session / Token 双模式 + 权限校验）
            require_once __DIR__ . '/admin_auth.php';
            checkAdminAuth("manage_announcements");
            $title = isset($input['title']) ? trim($input['title']) : '';
            $content = isset($input['content']) ? trim($input['content']) : '';
            
            if (empty($title) || empty($content)) {
                http_response_code(400);
                echo json_encode(array(
                    "message" => "标题和内容不能为空",
                    "code" => 400
                ), JSON_UNESCAPED_UNICODE);
                exit;
            }

            // v1：可选启用状态 / 置顶 / 排序（缺省 启用=1、置顶=0、排序=0，行为与旧版一致）
            $isActive = isset($input['is_active']) ? ((int)$input['is_active'] ? 1 : 0) : 1;
            $isPinned = isset($input['is_pinned']) ? ((int)$input['is_pinned'] ? 1 : 0) : 0;
            $sortOrder = isset($input['sort_order']) ? (int)$input['sort_order'] : 0;
            
            $query = "INSERT INTO announcements (title, content, is_active, is_pinned, sort_order, created_at) VALUES (?, ?, ?, ?, ?, NOW())";
            $stmt = $db->prepare($query);
            $stmt->execute([$title, $content, $isActive, $isPinned, $sortOrder]);
            Cache::forget('announcements:*');

            http_response_code(201);
            echo json_encode(array(
                "message" => "创建成功",
                "code" => 201
            ), JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'update_announcement') {
            // 编辑公告
            require_once __DIR__ . '/admin_auth.php';
            checkAdminAuth("manage_announcements");
            $id = isset($input['id']) ? intval($input['id']) : 0;
            $title = isset($input['title']) ? trim($input['title']) : '';
            $content = isset($input['content']) ? trim($input['content']) : '';

            if ($id <= 0 || empty($title) || empty($content)) {
                http_response_code(400);
                echo json_encode(array("message" => "标题和内容不能为空", "code" => 400));
                exit;
            }

            // v1：可选更新 is_active / is_pinned / sort_order；未传的字段保持原值
            $sets = array("title = ?", "content = ?");
            $params = array($title, $content);
            if (isset($input['is_active'])) {
                $sets[] = "is_active = ?";
                $params[] = (int)$input['is_active'] ? 1 : 0;
            }
            if (isset($input['is_pinned'])) {
                $sets[] = "is_pinned = ?";
                $params[] = (int)$input['is_pinned'] ? 1 : 0;
            }
            if (isset($input['sort_order'])) {
                $sets[] = "sort_order = ?";
                $params[] = (int)$input['sort_order'];
            }
            $params[] = $id;

            $query = "UPDATE announcements SET " . implode(', ', $sets) . " WHERE id = ?";
            $stmt = $db->prepare($query);
            $stmt->execute($params);
            Cache::forget('announcements:*');

            http_response_code(200);
            echo json_encode(array("message" => "更新成功", "code" => 200), JSON_UNESCAPED_UNICODE);
        } elseif ($action === 'delete_announcement') {
            // 统一 RBAC 鉴权（Session / Token 双模式 + 权限校验）
            require_once __DIR__ . '/admin_auth.php';
            checkAdminAuth("manage_announcements");
            $id = isset($input['id']) ? intval($input['id']) : 0;
            
            if ($id <= 0) {
                http_response_code(400);
                echo json_encode(array(
                    "message" => "ID不能为空",
                    "code" => 400
                ), JSON_UNESCAPED_UNICODE);
                exit;
            }
            
            $query = "DELETE FROM announcements WHERE id = ?";
            $stmt = $db->prepare($query);
            $stmt->execute([$id]);
            Cache::forget('announcements:*');
            
            http_response_code(200);
            echo json_encode(array(
                "message" => "删除成功",
                "code" => 200
            ), JSON_UNESCAPED_UNICODE);
        } else {
            http_response_code(400);
            echo json_encode(array(
                "message" => "无效的操作",
                "code" => 400
            ), JSON_UNESCAPED_UNICODE);
        }
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(array(
        "message" => "操作失败",
        "code" => 500,
        "error" => $e->getMessage()
    ), JSON_UNESCAPED_UNICODE);
}
?>
