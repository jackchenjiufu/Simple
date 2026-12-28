<?php
// WGT 热更新日志上报（App 静默流程关键节点）
header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
$msg = isset($_POST['msg']) ? $_POST['msg'] : '';
if ($msg === '') { echo json_encode(['code' => 400]); exit; }
$logDir = __DIR__ . '/../logs/';
if (!is_dir($logDir)) mkdir($logDir, 0755, true);
$remote = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
file_put_contents($logDir . 'wgt_update.log', date('Y-m-d H:i:s') . ' [' . $remote . '] ' . $msg . "\n", FILE_APPEND);
echo json_encode(['code' => 200]);
