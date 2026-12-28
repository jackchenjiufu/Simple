<?php
// WGT 静默热更新结果上报（App 安装成功/失败时调用）
header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
require_once __DIR__ . '/../config/Database.php';

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) $input = $_POST;
$device = isset($input['device']) ? substr($input['device'], 0, 64) : 'unknown';
$wgt = isset($input['wgt']) ? substr($input['wgt'], 0, 100) : '';
$status = isset($input['status']) ? substr($input['status'], 0, 20) : 'ok';   // ok=成功 fail=失败 skip=跳过
$msg = isset($input['msg']) ? substr($input['msg'], 0, 500) : '';
$ver = isset($input['ver']) ? substr($input['ver'], 0, 20) : '';
$model = isset($input['model']) ? substr($input['model'], 0, 50) : '';
$sysVersion = isset($input['sysVersion']) ? substr($input['sysVersion'], 0, 30) : '';

if ($wgt === '') { echo json_encode(['code' => 400]); exit; }

try {
    $db = (new Database())->getConnection();
    // 确保 sys_version 列存在（老表补列）
    $cols = $db->query("SHOW COLUMNS FROM wgt_installs LIKE 'sys_version'")->fetchAll();
    if (!$cols) $db->exec("ALTER TABLE wgt_installs ADD COLUMN sys_version VARCHAR(30) DEFAULT '' AFTER model");
    $stmt = $db->prepare(
        "INSERT INTO wgt_installs (device_id, wgt_name, status, version, model, sys_version, message, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, NOW())"
    );
    $stmt->execute([$device, $wgt, $status, $ver, $model, $sysVersion, $msg]);
    echo json_encode(['code' => 200]);
} catch (Exception $e) {
    // 表不存在时自动建表
    if (strpos($e->getMessage(), "doesn't exist") !== false) {
        $db->exec(
            "CREATE TABLE IF NOT EXISTS wgt_installs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                device_id VARCHAR(64) NOT NULL,
                wgt_name VARCHAR(100) NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'ok',
                version VARCHAR(20) DEFAULT '',
                model VARCHAR(50) DEFAULT '',
                sys_version VARCHAR(30) DEFAULT '',
                message VARCHAR(500) DEFAULT '',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                KEY idx_wgt (wgt_name),
                KEY idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        $stmt = $db->prepare(
            "INSERT INTO wgt_installs (device_id, wgt_name, status, version, model, sys_version, message, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())"
        );
        $stmt->execute([$device, $wgt, $status, $ver, $model, $sysVersion, $msg]);
        echo json_encode(['code' => 200]);
    } else {
        http_response_code(500);
        echo json_encode(['code' => 500, 'error' => $e->getMessage()]);
    }
}
