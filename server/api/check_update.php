<?php
// 设置CORS头，允许跨域请求
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");

// 获取请求方法
$method = $_SERVER['REQUEST_METHOD'];

// 当前APP版本号（默认值）—— 兼容旧客户端的单一版本字段
$currentVersion = '1.0.0';
// 安装包（APK）版本号：决定要不要推全量包
$appVersion = '';
// 已装热更新资源包版本：只用于热更新比对，不参与全量包判断
$clientWgtVersion = '';
// 客户端平台：ios / android（热更新包按平台区分，compilerVersion 不同）
$clientPlatform = '';
// 最新APP版本号
$latestVersion = '1.0.0';
// 是否有更新
$hasUpdate = false;
// 更新下载地址
$downloadUrl = '';
// 更新说明
$description = '';

try {
    // 如果是POST请求，从请求体获取版本号
    if ($method === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (isset($input['currentVersion'])) {
            $currentVersion = $input['currentVersion'];
        }
        // 新客户端把两个号分开上报：appVersion=安装包版本，wgtVersion=资源包版本
        if (isset($input['appVersion']) && $input['appVersion'] !== '') {
            $appVersion = $input['appVersion'];
        }
        if (isset($input['wgtVersion'])) {
            $clientWgtVersion = $input['wgtVersion'];
        }
        if (isset($input['platform'])) {
            $clientPlatform = strtolower(trim((string)$input['platform']));
        }
    } else if (isset($_GET['currentVersion'])) {
        // 如果是GET请求，从URL参数获取
        $currentVersion = $_GET['currentVersion'];
        if (isset($_GET['platform'])) {
            $clientPlatform = strtolower(trim((string)$_GET['platform']));
        }
    }

    // 没带 platform 的旧客户端：按 UA 兜底认 iOS（iPhone/iPad 的 UA）
    if ($clientPlatform !== 'ios') {
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        if (stripos($ua, 'iPhone') !== false || stripos($ua, 'iPad') !== false) {
            $clientPlatform = 'ios';
        } else {
            $clientPlatform = 'android';
        }
    }

    // 旧客户端只报一个号，且热更新过的设备报的是「资源包号」（可能高于安装包号）。
    // 全量包判断优先用 appVersion；老客户端没有这个字段就只能用它上报的号。
    $apkVersionForCheck = $appVersion !== '' ? $appVersion : $currentVersion;

    // 引入数据库连接类
    include_once __DIR__ . '/../config/Database.php';

    include_once __DIR__ . '/../config/Config.php';
    Config::init();

    $downloadBaseUrl = Config::get('app.download_base_url', '');
    if (!$downloadBaseUrl) {
        $serverName = $_SERVER['SERVER_NAME'] ?? 'localhost';
        $serverPort = $_SERVER['SERVER_PORT'] ?? 80;
        $protocol = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
        $downloadBaseUrl = $protocol . '://' . $serverName . ($serverPort != 80 && $serverPort != 443 ? ':' . $serverPort : '') . '/doo/server/downloads/';
    }
    $downloadBaseUrl = rtrim($downloadBaseUrl, '/') . '/';

    // 创建数据库实例
    $database = new Database();
    // 获取数据库连接
    $db = $database->getConnection();

    // 查询最新正式版本（仅 apk 类型参与版本控制与更新日志；wgt 热更新不计入）
    $query = "SELECT version, description, download_url, update_type, force_update FROM app_versions WHERE update_type='apk' ORDER BY id DESC LIMIT 1";
    $stmt = $db->prepare($query);
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);

    // 查询全部正式版本历史（更新日志，不含热更新）
    $logQuery = "SELECT version, description, created_at FROM app_versions WHERE update_type='apk' ORDER BY created_at DESC";
    $logStmt = $db->prepare($logQuery);
    $logStmt->execute();
    $changelog = $logStmt->fetchAll(PDO::FETCH_ASSOC);

    // 查询最新热更新（wgt）记录：仅供 App 静默热更新，不参与版本提示与更新日志
    $hotUpdate = null;
    // 热更新包按平台下发：iOS 的包 compilerVersion=5.24（配 iOS 基座），Android 的 5.15 —— 不能混装
    if ($clientPlatform === 'ios') {
        $hotQuery = "SELECT version, download_url, description FROM app_versions WHERE update_type='wgt' AND platform='ios' ORDER BY id DESC LIMIT 1";
    } else {
        $hotQuery = "SELECT version, download_url, description FROM app_versions WHERE update_type='wgt' AND platform IN ('', 'android') ORDER BY id DESC LIMIT 1";
    }
    $hotStmt = $db->prepare($hotQuery);
    $hotStmt->execute();
    $hotRow = $hotStmt->fetch(PDO::FETCH_ASSOC);
    if ($hotRow && !empty($hotRow['download_url'])) {
        $wgtFile = basename($hotRow['download_url']);
        $wgtPath = $downloadBaseUrl . $wgtFile;
        if (file_exists(__DIR__ . '/../downloads/' . $wgtFile)) {
            $hotUpdate = array(
                "version" => $hotRow['version'],
                "downloadUrl" => $wgtPath,
                "description" => $hotRow['description'] ?? ''
            );
        }
    }

    if ($result) {
        $latestVersion = $result['version'];
        // 关键：只拿「安装包版本」跟最新 APK 比。热更新过的设备上报的资源包号
        // 可能已经等于甚至高于 APK 号，用它比会让这些设备永远收不到全量包。
        $hasUpdate = version_compare($latestVersion, $apkVersionForCheck, '>');

        // 读取管理员在上传时指定的更新类型（wgt=热更新 apk=全量）
        $updateType = $result['update_type'] ?? 'wgt';

        if ($updateType === 'apk') {
            // APK 全量
            $apkPath = $downloadBaseUrl . 'app_v' . str_replace('.', '_', $latestVersion) . '.apk';
            $downloadUrl = file_exists(__DIR__ . '/../downloads/app_v' . str_replace('.', '_', $latestVersion) . '.apk') ? $apkPath : '';
            $apkDownloadUrl = '';
        } else {
            // WGT 热更新（默认）
            $wgtPath = $downloadBaseUrl . 'app_wgt_v' . str_replace('.', '_', $latestVersion) . '.wgt';
            $wgtExists = file_exists(__DIR__ . '/../downloads/app_wgt_v' . str_replace('.', '_', $latestVersion) . '.wgt');
            if ($wgtExists) {
                $downloadUrl = $wgtPath;
                $apkDownloadUrl = $wgtPath;  // 新旧 App 都兼容
            } else {
                // WGT 文件不存在，降级 APK
                $apkPath = $downloadBaseUrl . 'app_v' . str_replace('.', '_', $latestVersion) . '.apk';
                $downloadUrl = file_exists(__DIR__ . '/../downloads/app_v' . str_replace('.', '_', $latestVersion) . '.apk') ? $apkPath : '';
                $apkDownloadUrl = '';
            }
        }
        $description = $result['description'] ?? '新版本已发布';
        $forceUpdate = (int)($result['force_update'] ?? 0);
    }

    // 2026-12-28：iOS 端只走 wgt 热更新（不能装 APK）；安卓端在存在 APK 全量更新或 wgt 不高于已装版本时不下发 wgt。
    if ($clientPlatform === "ios") {
        $hasUpdate = false;
        $downloadUrl = "";
        $apkDownloadUrl = "";
    }
    if ($hotUpdate) {
        $hotVer = $hotUpdate["version"] ?? "";
        if ($clientPlatform === "ios") {
            // iOS 4-Tab 壳从 2.9.6 起；2.9.4 老壳不能吃新 wgt（底栏 5 Tab 会错位），先装 ipa
            if (version_compare($apkVersionForCheck, "2.9.6", "<")) {
                $hotUpdate = null;
            }
            $baseWgt = $clientWgtVersion !== "" ? $clientWgtVersion : $apkVersionForCheck;
            if ($hotVer === "" || version_compare($hotVer, $baseWgt, "<=")) {
                $hotUpdate = null;
            }
        } else {
            // 安卓：小更新尽量热更新（陈先生决定）。仅 2.9.5+ (4 Tab 壳) 可吃 wgt；wgt 版本高于已装资源包时优先走 wgt、不提示 APK。
            $baseWgt = $clientWgtVersion !== "" ? $clientWgtVersion : $apkVersionForCheck;
            $wgtNewer = ($hotVer !== "" && version_compare($hotVer, $baseWgt, ">"));
            if ($wgtNewer && version_compare($apkVersionForCheck, "2.9.5", ">=")) {
                $hasUpdate = false;
                $downloadUrl = "";
            } else {
                $hotUpdate = null;
            }
        }
    }

    http_response_code(200);
    echo json_encode(array(
        "message" => "检查成功",
        "code" => 200,
        "data" => array(
            "currentVersion" => $currentVersion,
            "appVersion" => $apkVersionForCheck,
            "wgtVersion" => $clientWgtVersion,
            "latestVersion" => $latestVersion,
            "hasUpdate" => $hasUpdate,
            "downloadUrl" => $downloadUrl,
            "apkDownloadUrl" => $apkDownloadUrl ?? '',
            "description" => $description ?? '',
            "forceUpdate" => $forceUpdate ?? 0,
            "hotUpdate" => $hotUpdate,
            "platform" => $clientPlatform,
            "changelog" => $changelog ?? []
        )
    ), JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(array(
        "message" => "检查失败",
        "code" => 500,
        "error" => $e->getMessage()
    ), JSON_UNESCAPED_UNICODE);
}
?>