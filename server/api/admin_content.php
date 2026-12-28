<?php
// 启动session，用于管理员认证
session_start();
require_once __DIR__ . "/cors_headers.php";
require_once __DIR__ . '/admin_auth.php';
checkAdminAuth("manage_content");
include_once __DIR__ . '/../config/Config.php';
include_once __DIR__ . '/../config/Database.php';

// 创建数据库实例
$database = new Database();
// 获取数据库连接
$db = $database->getConnection();

// 获取请求方法（GET、POST、PUT、DELETE）
$method = $_SERVER['REQUEST_METHOD'];

// 根据请求方法执行不同操作
switch ($method) {
    // GET请求：获取内容列表（支持图片/视频/回收站筛选）
    case 'GET':
        // 获取查询参数
        $user_id = isset($_GET['user_id']) ? $_GET['user_id'] : null;
        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 10;
        $offset = ($page - 1) * $limit;
        $type = isset($_GET['type']) ? $_GET['type'] : 'all'; // all/image/video/trash
        $status = isset($_GET['status']) ? $_GET['status'] : ''; // published/draft/deleted
        $search = isset($_GET['search']) ? trim($_GET['search']) : '';
        $category = isset($_GET['category']) ? trim($_GET['category']) : '';
        $moderation = isset($_GET['moderation']) ? $_GET['moderation'] : ''; // pending/safe/unsafe
        $sort = isset($_GET['sort']) ? strtolower($_GET['sort']) : 'desc'; // asc正序/desc倒序（默认），置顶始终最前
        
        // 构建查询条件
        $whereClause = '';
        $params = array();
        
        if ($user_id) {
            $whereClause = " WHERE c.user_id = :user_id";
            $params[":user_id"] = $user_id;
        } else {
            $whereClause = " WHERE 1=1";
        }
        
        // 类型筛选：image=有图无视频, video=有视频, trash=已删除
        if ($type === 'image') {
            $whereClause .= " AND c.image_url IS NOT NULL AND c.image_url != '' AND (c.video_url IS NULL OR c.video_url = '')" . ($status ? " AND c.status = :status" : " AND c.status = 'published'");
            if ($status) $params[":status"] = $status;
        } elseif ($type === 'video') {
            $whereClause .= " AND c.video_url IS NOT NULL AND c.video_url != ''" . ($status ? " AND c.status = :status" : " AND c.status = 'published'");
            if ($status) $params[":status"] = $status;
        } elseif ($type === 'trash') {
            $whereClause .= " AND c.status = 'deleted'";
        } else {
            // all：默认排除已删除
            if ($status) {
                $whereClause .= " AND c.status = :status";
                $params[":status"] = $status;
            } elseif ($type !== 'all') {
                $whereClause .= " AND c.status != 'deleted'";
            }
        }
        
        if ($search !== '') {
            $whereClause .= " AND (c.title LIKE :search OR u.username LIKE :search2 OR u.nickname LIKE :search3)";
            $params[":search"] = "%{$search}%";
            $params[":search2"] = "%{$search}%";
            $params[":search3"] = "%{$search}%";
        }
        
        if ($category !== '') {
            $whereClause .= " AND c.category = :category";
            $params[":category"] = $category;
        }
        
        if ($moderation !== '') {
            $whereClause .= " AND c.moderation_status " . ($moderation === 'pending' ? "IS NULL OR c.moderation_status = 'pending'" : "= :moderation");
            if ($moderation !== 'pending') $params[":moderation"] = $moderation;
        }
        
        // 准备SQL查询语句，查询所有内容，包括发布者信息
        $query = "SELECT 
                    c.id, 
                    c.user_id, 
                    c.title, 
                    c.content, 
                    c.image_url, 
                    c.video_url,
                    c.likes, 
                    c.comments, 
                    c.views_count,
                    c.status,
                    c.tags,
                    c.category,
                    c.recommended,
                    c.is_pinned,
                    c.moderation_status,
                    c.moderated_at,
                    c.source,
                    c.created_at,
                    c.updated_at,
                    u.username, 
                    u.nickname, 
                    u.avatar
                FROM content c 
                LEFT JOIN users u ON c.user_id = u.id 
                $whereClause
                ORDER BY c.is_pinned DESC, c.pin_time DESC, c.id " . ($sort === 'asc' ? 'ASC' : 'DESC') . "
                LIMIT :limit OFFSET :offset";
        // 预处理SQL语句
        $stmt = $db->prepare($query);
        
        // 显式绑定参数类型，确保limit和offset被当作整数处理
        if ($user_id) {
            $stmt->bindParam(":user_id", $user_id, PDO::PARAM_INT);
        }
        if (isset($params[":status"])) $stmt->bindParam(":status", $params[":status"], PDO::PARAM_STR);
        if (isset($params[":search"])) { $stmt->bindParam(":search", $params[":search"], PDO::PARAM_STR); $stmt->bindParam(":search2", $params[":search2"], PDO::PARAM_STR); $stmt->bindParam(":search3", $params[":search3"], PDO::PARAM_STR); }
        if (isset($params[":category"])) $stmt->bindParam(":category", $params[":category"], PDO::PARAM_STR);
        if (isset($params[":moderation"])) $stmt->bindParam(":moderation", $params[":moderation"], PDO::PARAM_STR);
        $stmt->bindParam(":limit", $limit, PDO::PARAM_INT);
        $stmt->bindParam(":offset", $offset, PDO::PARAM_INT);
        
        // 执行查询
        $stmt->execute();
        // 获取所有结果
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // 获取总数（过滤 user_id/搜索 用同一 where，但 type 的 status 条件含 c.image_url 判断需一致）
        $countWhere = $whereClause;
        $countQuery = "SELECT COUNT(*) as total FROM content c LEFT JOIN users u ON c.user_id = u.id $countWhere";
        $countStmt = $db->prepare($countQuery);
        
        // 为总数查询绑定参数
        if ($user_id) { $countStmt->bindParam(":user_id", $user_id, PDO::PARAM_INT); }
        if (isset($params[":status"])) $countStmt->bindParam(":status", $params[":status"], PDO::PARAM_STR);
        if (isset($params[":search"])) { $countStmt->bindParam(":search", $params[":search"], PDO::PARAM_STR); $countStmt->bindParam(":search2", $params[":search2"], PDO::PARAM_STR); $countStmt->bindParam(":search3", $params[":search3"], PDO::PARAM_STR); }
        if (isset($params[":category"])) $countStmt->bindParam(":category", $params[":category"], PDO::PARAM_STR);
        if (isset($params[":moderation"])) $countStmt->bindParam(":moderation", $params[":moderation"], PDO::PARAM_STR);
        $countStmt->execute();
        $total = $countStmt->fetch(PDO::FETCH_ASSOC)['total'];
        
        // 返回200成功状态码
        http_response_code(200);
        // 返回JSON响应
        echo json_encode(array("message" => "获取成功", "code" => 200, "data" => $result, "total" => $total, "page" => $page, "limit" => $limit));
        break;

    // DELETE请求：删除内容（软删除进回收站）
    case 'DELETE':
        // 获取内容ID
        $id = isset($_GET['id']) ? $_GET['id'] : 0;
        // 是否彻底删除
        $hard = isset($_GET['hard']) && $_GET['hard'] === '1';
        
        // 验证内容ID是否为空
        if (empty($id)) {
            http_response_code(400);
            echo json_encode(array("message" => "ID不能为空", "code" => 400));
            exit;
        }
        
        if ($hard) {
            // 彻底删除：先取图片路径清理文件，再删记录
            $stmt = $db->prepare("SELECT image_url FROM content WHERE id = :id");
            $stmt->bindParam(":id", $id);
            $stmt->execute();
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && !empty($row['image_url']) && strpos($row['image_url'], '/doo/server/uploads/') !== false) {
                $localPath = '/www/wwwroot/YOUR_SERVER_IP_7070/doo/server/uploads/' . basename($row['image_url']);
                if (is_file($localPath)) { @unlink($localPath); }
            }
            $query = "DELETE FROM content WHERE id = :id";
            $stmt = $db->prepare($query);
            $stmt->bindParam(":id", $id);
            if ($stmt->execute()) {
                // 清理关联数据
                $dl = $db->prepare("DELETE FROM content_likes WHERE content_id = :id");
                $dl->bindParam(":id", $id);
                $dl->execute();
                $dh = $db->prepare("DELETE FROM browse_history WHERE content_id = :id");
                $dh->bindParam(":id", $id);
                $dh->execute();
                http_response_code(200);
                echo json_encode(array("message" => "彻底删除成功", "code" => 200));
            } else {
                http_response_code(503);
                echo json_encode(array("message" => "删除失败", "code" => 503));
            }
        } else {
            // 软删除：status = deleted
            $query = "UPDATE content SET status = 'deleted' WHERE id = :id";
            $stmt = $db->prepare($query);
            $stmt->bindParam(":id", $id);
            if ($stmt->execute()) {
                http_response_code(200);
                echo json_encode(array("message" => "已移入回收站", "code" => 200));
            } else {
                http_response_code(503);
                echo json_encode(array("message" => "删除失败", "code" => 503));
            }
        }
        break;

    case 'POST':
        // 获取action参数
        $action = isset($_GET['action']) ? $_GET['action'] : '';
        $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
        
        // 处理图片上传
        if ($action === 'upload_image') {
            // 检查是否有文件上传
            if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
                http_response_code(400);
                echo json_encode(array("message" => "图片上传失败", "code" => 400));
                exit;
            }
            
            // 获取内容ID
            $content_id = isset($_POST['content_id']) ? $_POST['content_id'] : null;
            
            // 处理文件上传
            $uploadDir = __DIR__ . '/../uploads/';
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }
            
            $fileName = uniqid() . '_' . basename($_FILES['image']['name']);
            $filePath = $uploadDir . $fileName;
            
            if (move_uploaded_file($_FILES['image']['tmp_name'], $filePath)) {
                // 生成图片URL
                $imageUrl = 'http://YOUR_SERVER_IP:7070/doo/server/uploads/' . $fileName;

                // ── GLM 自动打标（可选开关，失败不影响上传）──
                $autoTag = true;
                try {
                    $cfg = Config::get('ai', []);
                    if (empty($cfg['glm_api_key'])) $autoTag = false;
                } catch (Throwable $e) { $autoTag = false; }
                $autoCategory = '';
                $autoTags = [];
                if ($autoTag) {
                    require_once __DIR__ . '/tag_glm.php';
                    $res = glmTagImage($imageUrl);
                    if ($res['ok']) {
                        $autoCategory = $res['data']['category'];
                        $autoTags = $res['data']['tags'];
                    }
                }

                http_response_code(200);
                echo json_encode(array(
                    "message" => "图片上传成功",
                    "code" => 200,
                    "data" => array(
                        "image_url" => $imageUrl,
                        "auto_category" => $autoCategory,
                        "auto_tags" => $autoTags
                    )
                ));
            } else {
                http_response_code(500);
                echo json_encode(array("message" => "图片保存失败", "code" => 500));
            }
            break;
        }
        
        // 更新内容元信息（标签/分类/推荐）
        if ($action === 'update_meta') {
            $id = (int) ($input['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(array("message" => "ID无效", "code" => 400)); break; }
            
            $tags = isset($input['tags']) ? $input['tags'] : null;
            $category = isset($input['category']) ? $input['category'] : null;
            $recommended = isset($input['recommended']) ? (int) $input['recommended'] : null;
            
            // 组装更新字段
            $sets = []; $p = [];
            if ($tags !== null) {
                // tags 传数组则 JSON，传字符串保留
                $tagsVal = is_array($tags) ? json_encode(array_values(array_filter(array_map('trim', $tags))), JSON_UNESCAPED_UNICODE) : $tags;
                $sets[] = "tags = :tags"; $p[':tags'] = $tagsVal;
            }
            if ($category !== null) {
                $sets[] = "category = :category"; $p[':category'] = $category === '' ? null : $category;
            }
            if ($recommended !== null) {
                $sets[] = "recommended = :recommended"; $p[':recommended'] = $recommended ? 1 : 0;
            }
            if (empty($sets)) { http_response_code(400); echo json_encode(array("message" => "没有要更新的字段", "code" => 400)); break; }
            
            $sets[] = "updated_at = NOW()";
            $p[':id'] = $id;
            $query = "UPDATE content SET " . implode(', ', $sets) . " WHERE id = :id";
            $stmt = $db->prepare($query);
            foreach ($p as $k => $v) { $stmt->bindValue($k, $v); }
            if ($stmt->execute()) {
                // 标签/分类/推荐状态变更后清空推荐结果缓存（与 admin_recommend 写操作保持一致）
                require_once __DIR__ . '/../config/Cache.php';
                Cache::forget('recommend:images:*');
                http_response_code(200);
                echo json_encode(array("message" => "更新成功", "code" => 200));
            } else {
                http_response_code(503);
                echo json_encode(array("message" => "更新失败", "code" => 503));
            }
            break;
        }
        
        // 恢复回收站内容
        if ($action === 'restore') {
            $id = (int) ($input['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(array("message" => "ID无效", "code" => 400)); break; }
            $query = "UPDATE content SET status = 'published' WHERE id = :id";
            $stmt = $db->prepare($query);
            $stmt->bindValue(":id", $id);
            if ($stmt->execute()) {
                http_response_code(200);
                echo json_encode(array("message" => "已恢复", "code" => 200));
            } else {
                http_response_code(503);
                echo json_encode(array("message" => "恢复失败", "code" => 503));
            }
            break;
        }
        
        // 设置审核状态
        if ($action === 'set_moderation') {
            $id = (int) ($input['id'] ?? 0);
            $modStatus = isset($input['moderation_status']) ? $input['moderation_status'] : 'safe';
            if (!in_array($modStatus, ['safe', 'unsafe', 'pending'], true)) { $modStatus = 'safe'; }
            if ($id <= 0) { http_response_code(400); echo json_encode(array("message" => "ID无效", "code" => 400)); break; }
            $query = "UPDATE content SET moderation_status = :ms, moderation_result = :mr, moderated_at = NOW() WHERE id = :id";
            $stmt = $db->prepare($query);
            $stmt->bindValue(":ms", $modStatus);
            $stmt->bindValue(":mr", json_encode(['source' => 'admin', 'time' => date('Y-m-d H:i:s')], JSON_UNESCAPED_UNICODE));
            $stmt->bindValue(":id", $id);
            if ($stmt->execute()) {
                http_response_code(200);
                echo json_encode(array("message" => "审核状态已更新", "code" => 200));
            } else {
                http_response_code(503);
                echo json_encode(array("message" => "更新失败", "code" => 503));
            }
            break;
        }

        // GLM 自动审核单条（复用 tag_glm.php 的 glmModerateImage，不重复 HTTP 调用）
        if ($action === 'glm_moderate') {
            $id = (int) ($input['id'] ?? 0);
            if ($id <= 0) { http_response_code(400); echo json_encode(array("message" => "ID无效", "code" => 400)); break; }
            $st = $db->prepare("SELECT id, image_url FROM content WHERE id = ?");
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row || empty($row['image_url'])) {
                http_response_code(404);
                echo json_encode(array("message" => "内容不存在或无图片", "code" => 404));
                break;
            }
            // 注意：tag_glm.php include 时会跑 HTTP 分发输出杂音，用输出缓冲吞掉（先 ob_start 再 require）
            ob_start();
            require_once __DIR__ . '/tag_glm.php';
            $res = glmModerateImage($row['image_url']);
            ob_end_clean();
            if (!$res['ok']) {
                http_response_code(500);
                echo json_encode(array("message" => "GLM 审核失败: " . $res['error'], "code" => 500));
                break;
            }
            $d = $res['data'];
            $status = $d['safe'] ? 'safe' : 'blocked';
            $st = $db->prepare("UPDATE content SET moderation_status = ?, moderation_result = ?, moderated_at = NOW() WHERE id = ?");
            $st->execute([$status, json_encode($d, JSON_UNESCAPED_UNICODE), $id]);
            echo json_encode(array(
                "message" => $d['safe'] ? "GLM 审核通过" : "GLM 判定违规: " . $d['reason'],
                "code" => 200,
                "data" => ['id' => $id, 'moderation_status' => $status, 'risk' => $d['risk'], 'reason' => $d['reason']]
            ), JSON_UNESCAPED_UNICODE);
            break;
        }
        
        // 批量操作：ids + op（soft_delete/restore/hard_delete/set_moderation）
        if ($action === 'batch') {
            $ids = isset($input['ids']) ? $input['ids'] : [];
            $op = isset($input['op']) ? $input['op'] : '';
            if (!is_array($ids) || empty($ids) || !in_array($op, ['soft_delete', 'restore', 'hard_delete', 'safe', 'unsafe'], true)) {
                http_response_code(400);
                echo json_encode(array("message" => "参数无效", "code" => 400));
                break;
            }
            $idList = array_map('intval', $ids);
            $idStr = implode(',', $idList);
            $count = 0;
            if ($op === 'soft_delete') {
                $count = $db->exec("UPDATE content SET status = 'deleted' WHERE id IN ($idStr)");
            } elseif ($op === 'restore') {
                $count = $db->exec("UPDATE content SET status = 'published' WHERE id IN ($idStr)");
            } elseif ($op === 'hard_delete') {
                // 先清文件
                $rows = $db->query("SELECT image_url FROM content WHERE id IN ($idStr)")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $row) {
                    if (!empty($row['image_url']) && strpos($row['image_url'], '/doo/server/uploads/') !== false) {
                        $localPath = '/www/wwwroot/YOUR_SERVER_IP_7070/doo/server/uploads/' . basename($row['image_url']);
                        if (is_file($localPath)) { @unlink($localPath); }
                    }
                }
                $count = $db->exec("DELETE FROM content WHERE id IN ($idStr)");
                $db->exec("DELETE FROM content_likes WHERE content_id IN ($idStr)");
                $db->exec("DELETE FROM browse_history WHERE content_id IN ($idStr)");
            } elseif ($op === 'safe' || $op === 'unsafe') {
                $st = $op;
                $count = $db->exec("UPDATE content SET moderation_status = '{$st}', moderation_result = '{\"source\":\"admin\",\"time\":\"" . date('Y-m-d H:i:s') . "\"}', moderated_at = NOW() WHERE id IN ($idStr)");
            }
            http_response_code(200);
            echo json_encode(array("message" => "批量操作完成", "code" => 200, "data" => array("affected" => (int) $count)));
            break;
        }
        
        http_response_code(400);
        echo json_encode(array("message" => "无效的操作", "code" => 400));
        break;
        
    // PUT请求：更新内容
    case 'PUT':
        $input = json_decode(file_get_contents('php://input'), true);
        if (!is_array($input)) { http_response_code(400); echo json_encode(array("message" => "无效的请求数据", "code" => 400)); break; }
        
        $id = isset($input['id']) ? $input['id'] : 0;
        $title = isset($input['title']) ? $input['title'] : '';
        $content = isset($input['content']) ? $input['content'] : '';
        
        if (empty($id) || empty($title)) {
            http_response_code(400);
            echo json_encode(array("message" => "缺少必要参数", "code" => 400));
            break;
        }
        
        // 更新内容记录
        $query = "UPDATE content SET title = :title, content = :content, updated_at = NOW() WHERE id = :id";
        $stmt = $db->prepare($query);
        $stmt->bindParam(":title", $title);
        $stmt->bindParam(":content", $content);
        $stmt->bindParam(":id", $id);
        
        // 执行更新操作
        if ($stmt->execute()) {
            http_response_code(200);
            echo json_encode(array("message" => "更新成功", "code" => 200));
        } else {
            http_response_code(503);
            echo json_encode(array("message" => "更新失败", "code" => 503));
        }
        break;
        
    default:
        http_response_code(405);
        echo json_encode(array("message" => "方法不允许", "code" => 405));
        break;
}