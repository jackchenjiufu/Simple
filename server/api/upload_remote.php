<?php
/**
 * upload_remote.php —— 服务端拉取式上传
 *
 * 用途：微信小程序真机不能直连未备案的 http 地址，uni.uploadFile 无法走云函数代理，
 *      故小程序先把文件传到微信云存储，再把临时下载链交给本接口，由服务端 curl 拉取落盘，
 *      返回与 upload.php / upload_image.php 完全一致的响应结构。
 *
 * 入参(JSON)：{ "url": "<云存储临时链>", "kind": "image|file" }
 * 限制：只允许 *.tcb.qcloud.la / *.tcloudbaseapp.com 域名，单文件 <= 20MB
 */
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

function fail($msg, $code) {
    http_response_code($code);
    echo json_encode(array("message" => $msg, "code" => $code));
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") fail("只支持POST请求", 405);

$raw = file_get_contents("php://input");
$in  = json_decode($raw, true);
if (!is_array($in) || empty($in["url"])) {
    // 兼容表单提交
    $in = $_POST;
}
if (empty($in["url"])) fail("缺少 url 参数", 400);

$srcUrl = $in["url"];
$host   = parse_url($srcUrl, PHP_URL_HOST);
$scheme = parse_url($srcUrl, PHP_URL_SCHEME);
if (!$host || !in_array(strtolower($scheme), array("http", "https"), true)) fail("url 非法", 400);

$allow = array(".tcb.qcloud.la", ".tcloudbaseapp.com", ".myqcloud.com");
$ok = false;
foreach ($allow as $suffix) {
    if (substr(strtolower($host), -strlen($suffix)) === $suffix) { $ok = true; break; }
}
if (!$ok) fail("只允许微信云存储域名", 403);

$uploadDir = __DIR__ . "/../uploads/";
if (!file_exists($uploadDir)) mkdir($uploadDir, 0777, true);

// 下载
$ch = curl_init($srcUrl);
curl_setopt_array($ch, array(
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_TIMEOUT        => 30,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_MAXFILESIZE    => 20 * 1024 * 1024,
));
$body = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err  = curl_error($ch);
curl_close($ch);

if ($body === false || $err) fail("拉取失败: " . $err, 502);
if ($httpCode !== 200) fail("拉取失败, HTTP " . $httpCode, 502);
if (strlen($body) === 0) fail("拉取内容为空", 502);
if (strlen($body) > 20 * 1024 * 1024) fail("文件超过 20MB", 413);

// 按魔数判断真实类型
$head = substr($body, 0, 12);
$hex  = bin2hex($head);
$mime = "";
if (strpos($hex, "ffd8ff") === 0) $mime = "image/jpeg";
elseif (strpos($hex, "89504e47") === 0) $mime = "image/png";
elseif (strpos($hex, "47494638") === 0) $mime = "image/gif";
elseif (strpos($hex, "52494646") === 0 && stripos($head, "WEBP") !== false) $mime = "image/webp";
elseif (strpos($hex, "000000") === 0 && stripos($head, "ftyp") !== false) $mime = "video/mp4";
elseif (strpos($hex, "000000") === 0 && stripos($head, "qt") !== false) $mime = "video/quicktime";
elseif (strpos($hex, "52494646") === 0 && stripos($head, "AVI") !== false) $mime = "video/x-msvideo";

$map = array(
    "image/jpeg" => "jpg", "image/png" => "png", "image/gif" => "gif",
    "image/webp" => "webp", "video/mp4" => "mp4",
    "video/quicktime" => "mov", "video/x-msvideo" => "avi",
);
if (!isset($map[$mime])) fail("不支持的文件类型(仅图片/视频)", 400);

$newFileName = md5(uniqid("", true) . microtime(true)) . "." . $map[$mime];
if (file_put_contents($uploadDir . $newFileName, $body) === false) fail("写入失败", 500);

$protocol = (isset($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] === "on") ? "https" : "http";
$host2 = $_SERVER["HTTP_HOST"];
$port  = $_SERVER["SERVER_PORT"];
if (strpos($host2, ":") === false && !in_array($port, array("80", "443"))) $host2 .= ":" . $port;

http_response_code(200);
echo json_encode(array(
    "message" => "上传成功",
    "code"    => 200,
    "data"    => array(
        "url"      => $protocol . "://" . $host2 . "/doo/server/uploads/" . $newFileName,
        "filename" => $newFileName,
        "bytes"    => strlen($body),
        "mime"     => $mime,
    ),
));
