<?php
// 接收米家环境数据推送
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    die(json_encode(['code' => 405, 'message' => '仅支持POST']));
}

$input = json_decode(file_get_contents('php://input'), true);
if (!$input || !isset($input['temp'])) {
    die(json_encode(['code' => 400, 'message' => '缺少数据']));
}

$base = '/www/wwwroot/139.196.185.197_1010/monitor';
$data_file = $base . '/env_data.json';
$history_file = $base . '/env_history.json';

// 写入最新数据
$now = time();
$record = [
    'time'      => date('Y-m-d H:i:s', $now),
    'epoch'     => $now,
    'temp'      => round(floatval($input['temp']), 1),
    'humidity'  => round(floatval($input['humidity']), 1),
    'pm25'      => intval($input['pm25'] ?? 0),
    'filter'    => intval($input['filter'] ?? 0),
    'source'    => $input['source'] ?? 'air-purifier',
];

file_put_contents($data_file, json_encode($record));

// 追加历史（最多10000条）
$history = [];
if (file_exists($history_file)) {
    $history = json_decode(file_get_contents($history_file), true) ?? [];
}
$history[] = $record;
if (count($history) > 10000) {
    $history = array_slice($history, -10000);
}
file_put_contents($history_file, json_encode($history));

echo json_encode(['code' => 200, 'message' => 'ok', 'count' => count($history)]);
