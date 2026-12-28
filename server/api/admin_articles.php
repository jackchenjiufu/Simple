<?php
require_once __DIR__ . "/cors_headers.php";
require_once __DIR__ . '/../config/Cache.php';

require_once __DIR__ . '/../config/Session.php';
Session::start();

require_once __DIR__ . '/admin_auth.php';
checkAdminAuth("manage_articles");

// 使用统一数据库配置
require_once __DIR__ . '/../config/Database.php';
try {
    $database = new Database();
    $pdo = $database->getConnection();
} catch (Exception $e) {
    echo json_encode(['code' => 500, 'message' => '数据库连接失败']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    try {
        $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
        $limit = isset($_GET['limit']) ? max(1, min(100, (int)$_GET['limit'])) : 10;
        $offset = ($page - 1) * $limit;

        $countStmt = $pdo->query('SELECT COUNT(*) as total FROM articles');
        $total = (int)$countStmt->fetch(PDO::FETCH_ASSOC)['total'];

        $stmt = $pdo->prepare('SELECT a.*, u.avatar AS author_avatar FROM articles a LEFT JOIN users u ON a.user_id = u.id ORDER BY a.created_at DESC LIMIT :limit OFFSET :offset');
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $articles = $stmt->fetchAll(PDO::FETCH_ASSOC);
        echo json_encode([
            'code' => 200,
            'message' => '获取文章成功',
            'data' => $articles,
            'total' => $total,
            'page' => $page,
            'limit' => $limit
        ]);
    } catch (Exception $e) {
        echo json_encode(['code' => 500, 'message' => '获取文章失败']);
    }
    exit;

} else if ($method === 'PUT') {
    $input = json_decode(file_get_contents('php://input'), true);
    if (!isset($input['id'])) {
        echo json_encode(['code' => 400, 'message' => '缺少必要参数']);
        exit;
    }

    $id = $input['id'];

    if (isset($input['top'])) {
        try {
            $stmt = $pdo->prepare('UPDATE articles SET top = :top WHERE id = :id');
            $stmt->bindParam(':top', $input['top']);
            $stmt->bindParam(':id', $id);
            $stmt->execute();
            Cache::forget('articles:*');
            echo json_encode(['code' => 200, 'message' => '置顶状态更新成功']);
        } catch (Exception $e) {
            echo json_encode(['code' => 500, 'message' => '操作失败']);
        }
        exit;
    }

    try {
        $fields = [];
        $params = [':id' => $id];

        foreach (['title', 'content', 'excerpt', 'author', 'status', 'cover'] as $field) {
            if (isset($input[$field])) {
                $fields[] = "$field = :$field";
                $params[":$field"] = $input[$field];
            }
        }

        // 分类：写入 tags 首项（与 get_articles.php 的"首标签即分类"体系一致）
        if (isset($input['category'])) {
            $fields[] = 'tags = :tags';
            $params[':tags'] = trim($input['category']);
        }

        if (!empty($fields)) {
            $sql = 'UPDATE articles SET ' . implode(', ', $fields) . ' WHERE id = :id';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
        }
        Cache::forget('articles:*');

        echo json_encode(['code' => 200, 'message' => '更新成功']);
    } catch (Exception $e) {
        echo json_encode(['code' => 500, 'message' => '更新失败']);
    }
    exit;

} else if ($method === 'DELETE') {
    $id = isset($_GET['id']) ? $_GET['id'] : null;
    if (!$id) {
        echo json_encode(['code' => 400, 'message' => '缺少文章ID']);
        exit;
    }

    try {
        $stmt = $pdo->prepare('DELETE FROM articles WHERE id = :id');
        $stmt->bindParam(':id', $id);
        $stmt->execute();
        Cache::forget('articles:*');
        echo json_encode(['code' => 200, 'message' => '删除成功']);
    } catch (Exception $e) {
        echo json_encode(['code' => 500, 'message' => '删除失败']);
    }
    exit;

} else if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);

    $title = $input['title'] ?? '';
    $content = $input['content'] ?? '';
    $excerpt = $input['excerpt'] ?? '';
    $author = $input['author'] ?? '';
    $status = $input['status'] ?? 'draft';
    // 分类：写入 tags 首项（与 get_articles.php 的"首标签即分类"体系一致）
    $category = isset($input['category']) ? trim($input['category']) : '';

    if (empty($title)) {
        echo json_encode(['code' => 400, 'message' => '标题不能为空']);
        exit;
    }

    try {
        $stmt = $pdo->prepare('INSERT INTO articles (title, content, excerpt, author, status, tags, created_at) VALUES (:title, :content, :excerpt, :author, :status, :tags, NOW())');
        $stmt->bindParam(':title', $title);
        $stmt->bindParam(':content', $content);
        $stmt->bindParam(':excerpt', $excerpt);
        $stmt->bindParam(':author', $author);
        $stmt->bindParam(':status', $status);
        $stmt->bindParam(':tags', $category);
        $stmt->execute();
        Cache::forget('articles:*');

        echo json_encode(['code' => 201, 'message' => '创建成功', 'data' => ['id' => $pdo->lastInsertId()]]);
    } catch (Exception $e) {
        echo json_encode(['code' => 500, 'message' => '创建失败']);
    }
    exit;
}
