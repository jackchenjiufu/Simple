<?php
/**
 * 管理员认证辅助
 * 支持 Session 和 Token 两种方式
 */
function checkAdminAuth() {
    // 1. 检查 Session
    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }
    if (isset($_SESSION['is_admin']) && $_SESSION['is_admin']) {
        return true;
    }
    
    // 2. 检查 Token（从 GET/POST/Header 中读取，不消耗 php://input）
    $token = $_GET['admin_token'] ?? $_POST['admin_token'] ?? '';
    if ($token === (getenv("ADMIN_TOKEN") ?: "")) {
        return true;
    }
    
    return false;
}
