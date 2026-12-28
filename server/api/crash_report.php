<?php
/**
 * App 崩溃上报（仅用于排障）。
 * 客户端 POST 纯文本堆栈，服务端追加写入 ../logs/app_crash.log
 */
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');

$raw = file_get_contents('php://input');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $raw === false || trim($raw) === '') {
    echo json_encode(['code' => 200, 'message' => 'POST a stack trace body']);
    exit;
}

$dir = __DIR__ . '/../logs';
if (!is_dir($dir)) {
    @mkdir($dir, 0777, true);
}
$file = $dir . '/app_crash.log';

$body = substr($raw, 0, 20000);
$line = "===== " . date('Y-m-d H:i:s') . " from " . ($_SERVER['REMOTE_ADDR'] ?? '-') . " =====\n"
      . $body . "\n\n";

@file_put_contents($file, $line, FILE_APPEND | LOCK_EX);

// 只保留最近 500KB，防止无限增长
if (@filesize($file) > 500000) {
    $all = @file_get_contents($file);
    @file_put_contents($file, substr($all, -300000));
}

echo json_encode(['code' => 200, 'message' => 'logged']);
