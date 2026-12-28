<?php
/**
 * 文件上传API
 */
require_once __DIR__ . '/cors_headers.php';
require_once __DIR__ . '/../config/Database.php';

// 设置CORS头
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST, GET");
header("Access-Control-Max-Age: 3600");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

// 开启错误报告

// 处理GET请求（用于测试API是否正常）
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $uploadDir = __DIR__ . '/../uploads/';
    $exists = file_exists($uploadDir);
    $writable = is_writable($uploadDir);
    
    $response = array(
        "message" => "上传API运行正常",
        "code" => 200,
        "server_info" => array(
            "php_version" => phpversion(),
            "upload_dir" => $uploadDir,
            "dir_exists" => $exists,
            "dir_writable" => $writable,
            "request_method" => $_SERVER['REQUEST_METHOD']
        )
    );
    
    echo json_encode($response);
    exit;
}

// ═══ 鉴权：普通用户/管理员（session 或 token 双模式；上传不允许匿名）═══
if (session_status() === PHP_SESSION_NONE) session_start();
$authUserId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
if (!$authUserId && isset($_SESSION['admin_id'])) $authUserId = (int)$_SESSION['admin_id'];
if (!$authUserId) {
    $tk = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? ($_GET['admin_token'] ?? ($_POST['admin_token'] ?? ''));
    $uid = isset($_SERVER['HTTP_X_ADMIN_UID']) ? (int)$_SERVER['HTTP_X_ADMIN_UID']
        : (isset($_GET['admin_uid']) ? (int)$_GET['admin_uid'] : (isset($_POST['admin_uid']) ? (int)$_POST['admin_uid'] : 0));
    $globalToken = getenv('ADMIN_TOKEN') ?: (class_exists('Config') ? Config::get('api.admin_token', '') : '');
    $tokenValid = false;
    if (is_string($tk) && $tk !== '' && $globalToken !== '' && $tk === $globalToken) {
        // 全局管理员 token：放行（uid 缺失时 user_id 用 0）
        $tokenValid = true;
        $authUserId = $uid > 0 ? $uid : 0;
    } elseif (is_string($tk) && strlen($tk) === 64 && ctype_xdigit($tk)) {
        $db = (new Database())->getConnection();
        if ($uid > 0) {
            $chk = $db->prepare("SELECT id FROM users WHERE id = ? AND auth_token = ?");
            $chk->execute(array($uid, $tk));
            if ($chk->fetch()) { $tokenValid = true; $authUserId = $uid; }
        }
        if (!$tokenValid) {
            $chk = $db->prepare("SELECT id FROM users WHERE auth_token = ?");
            $chk->execute(array($tk));
            $row = $chk->fetch(PDO::FETCH_ASSOC);
            if ($row) { $tokenValid = true; $authUserId = (int)$row['id']; }
        }
    }
    if (!$tokenValid && $authUserId === 0) {
        http_response_code(401);
        echo json_encode(array("message" => "请先登录", "code" => 401), JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// 上传目录
$uploadDir = __DIR__ . '/../uploads/';

// 如果上传目录不存在，创建它
if (!file_exists($uploadDir)) {
    mkdir($uploadDir, 0777, true);
}

// 处理文件上传
if (isset($_FILES['file']) && $_FILES['file']['error'] === UPLOAD_ERR_OK) {
    $fileTmpPath = $_FILES['file']['tmp_name']; // 临时文件路径
    $fileName = $_FILES['file']['name']; // 原始文件名
    $fileSize = $_FILES['file']['size']; // 文件大小
    $fileType = $_FILES['file']['type']; // 文件类型

    // 获取文件扩展名
    $fileNameCmps = explode(".", $fileName);
    $fileExtension = strtolower(end($fileNameCmps));

    // 生成唯一文件名（随机，不可枚举/预测）
    $newFileName = bin2hex(random_bytes(12)) . '.' . $fileExtension;
    $uploadFilePath = $uploadDir . $newFileName;

    // 允许的文件类型
    $allowedTypes = array('image/jpeg', 'image/png', 'image/jpg', 'image/gif', 'video/mp4', 'video/quicktime', 'video/x-msvideo', 'video/avi');
    // 允许的扩展名（二次校验）
    $allowedExts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4', 'mov', 'avi'];

    // 验证文件类型
    if (in_array($fileType, $allowedTypes) && in_array($fileExtension, $allowedExts)) {
        // 用 magic bytes 验证文件内容（防止伪造 MIME）
        $fh = fopen($fileTmpPath, 'rb');
        $magicBytes = fread($fh, 12);
        fclose($fh);
        $realMime = '';
        $magicHex = bin2hex($magicBytes);
        if (strpos($magicHex, 'ffd8ff') === 0) $realMime = 'image/jpeg';
        elseif (strpos($magicHex, '89504e47') === 0) $realMime = 'image/png';
        elseif (strpos($magicHex, '47494638') === 0) $realMime = 'image/gif';
        elseif (strpos($magicHex, '52494646') === 0 && stripos($magicBytes, 'WEBP')) $realMime = 'image/webp';
        elseif (strpos($magicHex, '000000') === 0 && stripos($magicBytes, 'ftyp')) $realMime = 'video/mp4';
        elseif (strpos($magicHex, '000000') === 0 && stripos($magicBytes, 'qt')) $realMime = 'video/quicktime';
        elseif (strpos($magicHex, '52494646') === 0 && stripos($magicBytes, 'AVI')) $realMime = 'video/x-msvideo';
        if (!$realMime || !in_array($realMime, $allowedTypes)) {
            $response = array("message" => "文件内容不匹配，请上传合法文件", "code" => 400);
            http_response_code(400);
            echo json_encode($response);
            exit;
        }
        // 根据文件类型设置最大文件大小
        $maxSize = in_array($fileType, array('video/mp4', 'video/quicktime', 'video/x-msvideo', 'video/avi')) ? 50 * 1024 * 1024 : 5 * 1024 * 1024;
        
        // 验证文件大小（>0 且 <= 上限）
        if ($fileSize > 0 && $fileSize <= $maxSize) {
            // 移动文件到上传目录
            if (move_uploaded_file($fileTmpPath, $uploadFilePath)) {
                // 生成文件URL（确保包含端口号）
                $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
                $host = $_SERVER['HTTP_HOST'];
                $port = $_SERVER['SERVER_PORT'];
                // 如果HTTP_HOST中不包含端口号且是非标准端口，手动追加
                if (strpos($host, ':') === false && !in_array($port, ['80', '443'])) {
                    $host = $host . ':' . $port;
                }
                // 站点前缀从请求 URI 动态推导（兼容任意部署路径），默认 /doo
                $sitePrefix = '/doo';
                if (preg_match('#^(.*?)/server/api/upload(?:.php)?#', (string)($_SERVER['REQUEST_URI'] ?? ''), $m) && trim($m[1], '/') !== '') {
                    $sitePrefix = rtrim($m[1], '/');
                }
                $fileUrl = $protocol . '://' . $host . $sitePrefix . '/server/uploads/' . $newFileName;
                
                // 返回成功响应
                $response = array(
                    "message" => "上传成功",
                    "code" => 200,
                    "data" => array(
                        "url" => $fileUrl,
                        "filename" => $newFileName
                    )
                );
                
                http_response_code(200);
                echo json_encode($response);
            } else {
                // 文件移动失败
                $response = array("message" => "文件上传失败", "code" => 500);
                http_response_code(500);
                echo json_encode($response);
            }
        } else {
            // 文件大小超出限制
            $isVideo = in_array($fileType, array('video/mp4', 'video/quicktime', 'video/x-msvideo', 'video/avi'));
            $maxSizeText = $isVideo ? '50MB' : '5MB';
            $response = array("message" => "文件大小不能超过" . $maxSizeText, "code" => 400);
            http_response_code(400);
            echo json_encode($response);
        }
    } else {
        // 文件类型不允许
        $response = array("message" => "只支持JPG、PNG、GIF、MP4格式的文件", "code" => 400);
        http_response_code(400);
        echo json_encode($response);
    }
} else {
    // 没有文件被上传或上传出错
    $errorMsg = isset($_FILES['file']) ? "上传错误: " . $_FILES['file']['error'] : "没有文件被上传";
    $response = array("message" => $errorMsg, "code" => 400);
    http_response_code(400);
    echo json_encode($response);
}
