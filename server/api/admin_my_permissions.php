<?php
/**
 * 获取当前登录管理员的角色与权限列表
 * 前端菜单根据此接口按权限过滤显示
 *
 * GET: /api/admin_my_permissions.php
 * 返回: { code, data: { role, permissions: string[], is_super } }
 */

if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . "/cors_headers.php";
require_once __DIR__ . '/admin_auth.php';

checkAdminAuth();

$db = (new Database())->getConnection();
$user = getAuthUser($db);

if (!$user) {
    // 兼容旧客户端：token 认证但未带 admin_uid → 按 admin 角色返回（旧行为）
    $role = 'admin';
    $permissions = getUserPermissions($db, 'admin');
    $uid = $_GET['admin_uid'] ?? ($_SERVER['HTTP_X_ADMIN_UID'] ?? null);
    $username = $_GET['admin_name'] ?? '管理员';
    $nickname = $username;
} else {
    $role = $user['role'];
    // super_admin 全量放行：返回空权限列表，由前端按 is_super 放行
    $permissions = ($role === 'super_admin') ? [] : getUserPermissions($db, $role);
    // 返回真实用户身份（uid/username/nickname），前端以本接口为准，不信任 URL 参数
    $uid = $user['id'];
    $username = $user['username'];
    $nst = $db->prepare("SELECT nickname, auth_token FROM users WHERE id = ? LIMIT 1");
    $nst->execute([$user['id']]);
    $urow = $nst->fetch(PDO::FETCH_ASSOC);
    $nickname = ($urow && $urow['nickname']) ? $urow['nickname'] : $username;
    $monitorToken = ($user['role'] === 'super_admin' && !empty($urow['auth_token'])) ? $urow['auth_token'] : '';
}
$isSuper = ($role === 'super_admin');

http_response_code(200);
echo json_encode(array(
    "message" => "获取成功",
    "code" => 200,
    "data" => array(
        "role" => $role,
        "permissions" => $permissions,
        "is_super" => $isSuper,
        "uid" => $uid,
        "username" => $username,
        "nickname" => $nickname,
        "monitor_token" => $monitorToken ?? ''
    )
), JSON_UNESCAPED_UNICODE);
