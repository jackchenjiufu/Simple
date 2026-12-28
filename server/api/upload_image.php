<?php
// 设置CORS头，允许跨域请求
// 设置响应内容类型为JSON
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
// 允许的请求方法
header("Access-Control-Allow-Methods: POST");
// 允许的请求头
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

// 引入配置与数据库连接类
require_once __DIR__ . '/../config/Config.php';
include_once __DIR__ . '/../config/Database.php';

try {
    // 检查请求方法
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception('只支持POST请求');
    }
    
    // 检查文件是否上传
    if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
        throw new Exception('图片上传失败: ' . $_FILES['image']['error']);
    }
    
    // 检查必要的POST参数
    if (!isset($_POST['title']) || !isset($_POST['author'])) {
        throw new Exception('缺少必要的参数');
    }
    
    // 获取POST参数
    $title = $_POST['title'];
    $author = $_POST['author'];
    $tags = isset($_POST['tags']) ? $_POST['tags'] : '';
    $category = isset($_POST['category']) ? $_POST['category'] : 'photography';
    
    // 图片上传处理
    $uploadDir = __DIR__ . '/../uploads/';
    
    // 确保上传目录存在
    if (!file_exists($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }
    
    // 获取文件信息
    $fileTmpPath = $_FILES['image']['tmp_name'];
    $fileName = $_FILES['image']['name'];
    $fileSize = $_FILES['image']['size'];
    $fileType = $_FILES['image']['type'];
    
    // 生成新的文件名
    $fileNameCmps = explode(".", $fileName);
    $fileExtension = strtolower(end($fileNameCmps));
    $newFileName = md5(time() . $fileName) . '.' . $fileExtension;
    $uploadFilePath = $uploadDir . $newFileName;
    
    // 检查文件类型
    $allowedTypes = array('image/jpeg', 'image/png', 'image/jpg', 'image/gif', 'image/webp');
    if (!in_array($fileType, $allowedTypes)) {
        throw new Exception('只支持JPG、PNG、GIF、WEBP格式的图片');
    }
    
    // 用 magic bytes 验证图片内容
    $fh = fopen($fileTmpPath, 'rb');
    $magicBytes = fread($fh, 20);
    fclose($fh);
    $magicHex = bin2hex($magicBytes);
    $realMime = '';
    if (strpos($magicHex, 'ffd8ff') === 0) $realMime = 'image/jpeg';
    elseif (strpos($magicHex, '89504e47') === 0) $realMime = 'image/png';
    elseif (strpos($magicHex, '47494638') === 0) $realMime = 'image/gif';
    // WebP: RIFF....WEBP（"RIFF"=52494646 起始，偏移 8 处为 "WEBP"=57454250）
    elseif (strpos($magicHex, '52494646') === 0 && substr($magicHex, 16, 8) === '57454250') $realMime = 'image/webp';
    $allowedMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    if (!$realMime || !in_array($realMime, $allowedMimes)) {
        throw new Exception('图片内容不合法，请上传真实图片文件');
    }
    
    // 检查文件大小（5MB限制）
    $maxSize = 5 * 1024 * 1024;
    if ($fileSize > $maxSize) {
        throw new Exception('文件大小不能超过5MB');
    }
    
    // 用 GD 重编码图片（去除潜在恶意代码）
    $imageResource = null;
    switch ($realMime) {
        case 'image/jpeg':
            $imageResource = @imagecreatefromjpeg($fileTmpPath);
            break;
        case 'image/png':
            $imageResource = @imagecreatefrompng($fileTmpPath);
            break;
        case 'image/gif':
            $imageResource = @imagecreatefromgif($fileTmpPath);
            break;
        case 'image/webp':
            $imageResource = @imagecreatefromwebp($fileTmpPath);
            break;
    }
    if (!$imageResource) {
        throw new Exception('图片格式损坏，无法处理');
    }
    
    // 重编码并保存为新文件
    $newFileName = md5(time() . $fileName) . '.' . $fileExtension;
    $uploadFilePath = $uploadDir . $newFileName;
    switch ($realMime) {
        case 'image/jpeg':
            imagejpeg($imageResource, $uploadFilePath, 90);
            break;
        case 'image/png':
            imagepng($imageResource, $uploadFilePath, 6);
            break;
        case 'image/gif':
            imagegif($imageResource, $uploadFilePath);
            break;
        case 'image/webp':
            imagewebp($imageResource, $uploadFilePath, 90);
            break;
    }
    imagedestroy($imageResource);
    
    // 生成文件URL（动态拼接 host + /doo/server/uploads/）
    $baseHost = isset($_SERVER['HTTP_HOST']) ? 'http://' . $_SERVER['HTTP_HOST'] : '';
    $fileUrl = $baseHost . '/doo/server/uploads/' . $newFileName;
    
    // 保存到数据库
    $database = new Database();
    $db = $database->getConnection();
    
    // 从会话获取用户ID（兼容普通用户与后台管理员）
    if (session_status() === PHP_SESSION_NONE) session_start();
    $userId = isset($_SESSION['user_id']) ? $_SESSION['user_id'] : null;
    if (!$userId && isset($_SESSION['admin_id'])) {
        $userId = $_SESSION['admin_id'];
    }
    // 兼容后台 Token 流（webview 免登录）：全局 admin_token / 用户级 auth_token(64hex) / 仅 token
    // 来源：query 参数 / POST form / X-Admin-Token 头均可
    if (!$userId) {
        $tk = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? ($_GET['admin_token'] ?? ($_POST['admin_token'] ?? ''));
        $uid = isset($_SERVER['HTTP_X_ADMIN_UID']) ? intval($_SERVER['HTTP_X_ADMIN_UID'])
            : (isset($_GET['admin_uid']) ? intval($_GET['admin_uid']) : (isset($_POST['admin_uid']) ? intval($_POST['admin_uid']) : 0));
        $globalToken = getenv('ADMIN_TOKEN') ?: Config::get('api.admin_token', '');
        $tokenValid = false;
        if (is_string($tk) && $tk !== '' && $globalToken !== '' && $tk === $globalToken) {
            // 全局管理员 token：放行（uid 缺失时 user_id 用 0）
            $tokenValid = true;
            $userId = $uid > 0 ? $uid : 0;
        } elseif (is_string($tk) && strlen($tk) === 64 && ctype_xdigit($tk)) {
            if ($uid > 0) {
                $chk = $db->prepare("SELECT id FROM users WHERE id = ? AND auth_token = ?");
                $chk->execute(array($uid, $tk));
                $row = $chk->fetch(PDO::FETCH_ASSOC);
                if ($row) $userId = (int)$row['id'];
            }
            if (!$userId) {
                $chk = $db->prepare("SELECT id FROM users WHERE auth_token = ?");
                $chk->execute(array($tk));
                $row = $chk->fetch(PDO::FETCH_ASSOC);
                if ($row) $userId = (int)$row['id'];
            }
            $tokenValid = $userId > 0;
        }
        if (!$tokenValid && !$userId) {
            throw new Exception('请先登录');
        }
    }
    
    // 检查content表是否存在，如果不存在则创建
    $checkTableSql = "SHOW TABLES LIKE 'content'";
    $checkTableStmt = $db->prepare($checkTableSql);
    $checkTableStmt->execute();
    $tableExists = $checkTableStmt->rowCount() > 0;
    
    if (!$tableExists) {
        // 创建content表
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
    
    // 准备SQL语句，插入到content表
    $sql = "INSERT INTO content (user_id, title, content, image_url, tags, category, status) VALUES (?, ?, ?, ?, ?, ?, ?)";
    $stmt = $db->prepare($sql);
    
    // 执行SQL语句
    $result = $stmt->execute(array($userId, $title, '', $fileUrl, $tags, $category, 'published'));
    
    if (!$result) {
        throw new Exception('数据库保存失败');
    }
    
    // 获取插入的ID
    $imageId = $db->lastInsertId();

    // ════════════════════════════════════════════════════════════
    // GLM 图片自动审核（不阻塞上传：任何失败/超时仅标记 pending）
    // 审核接口：tag_glm.php 的 moderate_image action
    // 鉴权方式：admin_auth.php 支持 GET 参数 admin_token（全局 ADMIN_TOKEN）
    // ════════════════════════════════════════════════════════════
    try {
        // 读取全局管理员 Token（与 admin_auth.php 的读取方式保持一致）
        $glmAdminToken = getenv('ADMIN_TOKEN') ?: Config::get('api.admin_token', '');
        // 审核接口地址：本机回环 7070，admin_token 通过 query 参数传递
        $moderateUrl = 'http://127.0.0.1:7070/doo/server/api/tag_glm.php?admin_token=' . urlencode($glmAdminToken);

        // 构造审核请求 JSON
        $moderatePayload = json_encode(array(
            'action'    => 'moderate_image',
            'image_url' => $fileUrl,   // 刚写入 content 表的图片 URL
        ), JSON_UNESCAPED_UNICODE);

        // 调用审核接口（curl 总超时 30 秒）
        $ch = curl_init($moderateUrl);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST            => true,
            CURLOPT_POSTFIELDS      => $moderatePayload,
            CURLOPT_HTTPHEADER      => array('Content-Type: application/json'),
            CURLOPT_TIMEOUT         => 30,          // 请求总超时 30 秒
            CURLOPT_CONNECTTIMEOUT  => 5,           // 连接超时 5 秒
            CURLOPT_SSL_VERIFYPEER  => false,
            CURLOPT_SSL_VERIFYHOST  => false,
        ));
        $moderateResp = curl_exec($ch);
        $moderateHttpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        // 审核接口调用成功（HTTP 200）且返回正常结构
        if ($moderateResp !== false && $moderateHttpCode === 200) {
            $moderateJson = json_decode($moderateResp, true);
            $moderateData = isset($moderateJson['data']) && is_array($moderateJson['data'])
                ? $moderateJson['data'] : null;

            if ($moderateData !== null && isset($moderateData['safe'])) {
                // 容错解析 safe（兼容布尔 true / 字符串 "true" / 数字 1）
                $safeValue = $moderateData['safe'];
                $isSafe = ($safeValue === true || $safeValue === 1 || $safeValue === '1'
                    || (is_string($safeValue) && strtolower($safeValue) === 'true'));
                // safe=true → safe；safe=false → blocked
                $modStatus = $isSafe ? 'safe' : 'blocked';
                // moderation_result 存 JSON {safe, risk, reason}
                $modResult = json_encode(array(
                    'safe'   => $isSafe,
                    'risk'   => isset($moderateData['risk']) ? $moderateData['risk'] : ($isSafe ? 'normal' : 'other'),
                    'reason' => isset($moderateData['reason']) ? $moderateData['reason'] : '',
                ), JSON_UNESCAPED_UNICODE);
                // 把审核结果写回 content 表
                $modStmt = $db->prepare("UPDATE content SET moderation_status = ?, moderation_result = ?, moderated_at = NOW() WHERE id = ?");
                $modStmt->execute(array($modStatus, $modResult, $imageId));
            } else {
                // 审核返回格式异常 → pending
                $db->prepare("UPDATE content SET moderation_status = 'pending' WHERE id = ?")->execute(array($imageId));
            }
        } else {
            // 审核接口调用失败/超时 → pending（不阻塞上传）
            $db->prepare("UPDATE content SET moderation_status = 'pending' WHERE id = ?")->execute(array($imageId));
        }
    } catch (Exception $e) {
        // 审核环节任何异常都不影响上传成功，仅标记 pending
        try {
            $db->prepare("UPDATE content SET moderation_status = 'pending' WHERE id = ?")->execute(array($imageId));
        } catch (Exception $ignored) {
            // 忽略写 pending 失败的异常
        }
    }

    // 返回成功响应
    http_response_code(200);
    echo json_encode(array(
        "message" => "图片上传成功",
        "code" => 200,
        "data" => array(
            "id" => $imageId,
            "title" => $title,
            "author" => $author,
            "url" => $fileUrl,
            "tags" => $tags,
            "category" => $category
        )
    ), JSON_UNESCAPED_UNICODE);

    // ════════════════════════════════════════════════════════════
    // GLM 自动打标（可选开关：.env 配 AI_UPLOAD_AUTOTAG=true，默认关闭）
    // 必须在响应发出后执行：fastcgi_finish_request() 先把响应 flush 给客户端再继续跑，
    // 不拉长上传响应时间；非 PHP-FPM 环境没有该函数，直接跳过（交给后台「批量 AI 打标」）。
    // ════════════════════════════════════════════════════════════
    if (Config::get('ai.upload_autotag', false)
        && function_exists('fastcgi_finish_request')
        && (string)Config::get('ai.glm_api_key', '') !== '') {
        fastcgi_finish_request();
        try {
            require_once __DIR__ . '/tag_glm.php';
            // 本地文件路径直接打标，避免 HTTP 回环下载
            $tagRes = glmTagImage($uploadFilePath);
            if (!empty($tagRes['ok'])) {
                $td = $tagRes['data'];
                $tagStmt = $db->prepare("UPDATE content SET category = ?, tags = ? WHERE id = ?");
                $tagStmt->execute(array($td['category'], json_encode($td['tags'], JSON_UNESCAPED_UNICODE), $imageId));
                require_once __DIR__ . '/../config/Cache.php';
                Cache::forget('recommend:images:*');
            }
        } catch (Throwable $e) {
            // 自动打标失败不影响已成功的上传
        }
    }

} catch (Exception $e) {
    // 捕获异常
    http_response_code(400);
    echo json_encode(array(
        "message" => $e->getMessage(),
        "code" => 400
    ), JSON_UNESCAPED_UNICODE);
}
?>
