<?php
/**
 * 反馈表迁移修复 API
 * 检查 feedback 表结构，自动添加缺失的列（reply、updated_at）
 *
 * 用法：GET /api/migrate_feedback.php（统一 admin 鉴权）
 */

require_once __DIR__ . '/../config/Session.php';
Session::start();
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");

// 统一 RBAC 鉴权（Session / Token 双模式）
require_once __DIR__ . '/admin_auth.php';
checkAdminAuth("manage_feedback");

require_once __DIR__ . '/../config/Database.php';

try {
    $db = (new Database())->getConnection();

    // 检查 feedback 表是否存在
    $tableCheck = $db->prepare("SHOW TABLES LIKE 'feedback'");
    $tableCheck->execute();
    if ($tableCheck->rowCount() === 0) {
        echo json_encode(["code" => 400, "message" => "feedback 表不存在，请先运行 create_feedback_table.sql"]);
        exit;
    }

    // 获取现有列
    $colStmt = $db->prepare("SHOW COLUMNS FROM feedback");
    $colStmt->execute();
    $columns = [];
    while ($col = $colStmt->fetch(PDO::FETCH_ASSOC)) {
        $columns[] = $col['Field'];
    }

    $results = [];

    // 添加 reply 列
    if (!in_array('reply', $columns)) {
        $db->exec("ALTER TABLE feedback ADD COLUMN `reply` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '管理员回复内容' AFTER `status`");
        $results[] = "✓ 已添加 reply 列";
    } else {
        $results[] = "- reply 列已存在";
    }

    // 添加 updated_at 列
    if (!in_array('updated_at', $columns)) {
        $db->exec("ALTER TABLE feedback ADD COLUMN `updated_at` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间' AFTER `created_at`");
        $results[] = "✓ 已添加 updated_at 列";
    } else {
        $results[] = "- updated_at 列已存在";
    }

    echo json_encode([
        "code" => 200,
        "message" => "数据库检查完成",
        "data" => [
            "table" => "feedback",
            "columns" => $columns,
            "actions" => $results
        ]
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["code" => 500, "message" => "迁移失败: " . $e->getMessage()]);
}
