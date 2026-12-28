<?php
// 设置CORS头，允许跨域请求
// 设置响应内容类型为JSON
require_once __DIR__ . '/cors_headers.php';
header("Content-Type: application/json; charset=UTF-8");

if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/admin_auth.php';
checkAdminAuth("manage_versions");

// 引入配置与数据库连接类
require_once __DIR__ . '/../config/Config.php';
include_once __DIR__ . '/../config/Database.php';

// 上传目录
$uploadDir = __DIR__ . '/../downloads/';

try {
    // 创建数据库实例
    $database = new Database();
    // 获取数据库连接
    $db = $database->getConnection();

    // 检查上传目录是否存在，不存在则创建
    if (!file_exists($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }

    // 检查是否有文件上传
    if (!isset($_FILES['apk_file'])) {
        // 返回400错误状态码
        http_response_code(400);
        // 返回JSON响应
        echo json_encode(array(
            "message" => "请选择APK文件",
            "code" => 400
        ), JSON_UNESCAPED_UNICODE);
        exit;
    }

    $file = $_FILES['apk_file'];
    
    // 验证文件类型：按扩展名校验（兼容 APK / WGT 热更新包，浏览器 MIME 识别差异不影响）
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, array('apk', 'wgt'))) {
        // 返回400错误状态码
        http_response_code(400);
        // 返回JSON响应
        echo json_encode(array(
            "message" => "文件类型不正确，请上传 APK 或 WGT 文件",
            "code" => 400
        ), JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 验证文件大小（最大50MB）
    $maxSize = 50 * 1024 * 1024;
    if ($file['size'] > $maxSize) {
        // 返回400错误状态码
        http_response_code(400);
        // 返回JSON响应
        echo json_encode(array(
            "message" => "文件大小超过限制（最大50MB）",
            "code" => 400
        ), JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 获取版本号和描述
    $version = $_POST['version'] ?? '';
    $description = $_POST['description'] ?? '';
    $updateType = $_POST['update_type'] ?? 'wgt';  // wgt=热更新 apk=全量
    $platform = $_POST['platform'] ?? '';  // apk: ''; wgt: ''(android) / 'ios'
    $platform = in_array($platform, ['ios', 'android'], true) ? $platform : '';
    $forceUpdate = (int)($_POST['force_update'] ?? 0) ? 1 : 0;

    // 验证版本号格式
    if (!preg_match('/^\d+\.\d+(\.\d+){1,2}$/', $version)) {
        // 返回400错误状态码
        http_response_code(400);
        // 返回JSON响应
        echo json_encode(array(
            "message" => "版本号格式不正确，请使用X.X.X格式",
            "code" => 400
        ), JSON_UNESCAPED_UNICODE);
        exit;
    }

    // 生成文件名：wgt → app_wgt_vX_X_X.wgt, apk → app_vX_X_X.apk
    $updateType = in_array($updateType, ['wgt', 'apk']) ? $updateType : 'wgt';
    $versionUnderscore = str_replace('.', '_', $version);
    if ($updateType === 'wgt') {
        $fileName = ($platform === 'ios' ? 'app_wgt_ios_v' : 'app_wgt_v') . $versionUnderscore . '.wgt';
    } else {
        $platform = '';
        $fileName = 'app_v' . $versionUnderscore . '.apk';
    }
    $filePath = $uploadDir . $fileName;

    // 移动上传的文件
    if (move_uploaded_file($file['tmp_name'], $filePath)) {
        // 插入版本信息到数据库（表结构无 update_type 列，类型由文件名 .wgt/.apk 推断）
        $query = "INSERT INTO app_versions (version, description, download_url, created_at, update_type, platform, force_update) VALUES (?, ?, ?, NOW(), ?, ?, ?)";
        $stmt = $db->prepare($query);
        $stmt->execute([$version, $description, $fileName, $updateType, $platform, $forceUpdate]);

        // 返回200成功状态码
        http_response_code(200);
        // 返回JSON响应
        echo json_encode(array(
            "message" => "上传成功",
            "code" => 200,
            "data" => array(
                "version" => $version,
                "description" => $description,
                "fileName" => $fileName,
                "downloadUrl" => (Config::get('api.download_base_url') ?: (isset($_SERVER['HTTP_HOST']) ? 'http://' . $_SERVER['HTTP_HOST'] . '/doo' : '')) . '/server/downloads/' . $fileName
            )
        ), JSON_UNESCAPED_UNICODE);
    } else {
        // 返回500错误状态码
        http_response_code(500);
        // 返回JSON响应
        echo json_encode(array(
            "message" => "文件上传失败",
            "code" => 500
        ), JSON_UNESCAPED_UNICODE);
    }

} catch (Exception $e) {
    // 捕获异常
    // 返回500错误状态码
    http_response_code(500);
    // 返回错误信息
    echo json_encode(array(
        "message" => "上传失败",
        "code" => 500,
        "error" => $e->getMessage()
    ), JSON_UNESCAPED_UNICODE);
}
?>
