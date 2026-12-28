<?php
/**
 * 生日祝福 API
 * GET  - 获取祝福配置 + 当前用户今天是否生日（App 首页调用）
 * GET  ?action=stats       - 后台统计：已填生日人数 / 今日寿星 / 近 7 日（需 manage_splash）
 * POST - 更新祝福配置（需 manage_splash）
 */
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Admin-Token, X-Admin-Uid");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/../config/Database.php';
$db = (new Database())->getConnection();

// ---------- 结构自愈：表 / 字段 ----------
$db->exec("CREATE TABLE IF NOT EXISTS birthday_config (
  id int NOT NULL PRIMARY KEY,
  enabled tinyint(1) DEFAULT 1,
  title varchar(100) DEFAULT '生日快乐',
  message varchar(500) DEFAULT '今天是你的生日，DOO 全体祝你生日快乐！愿新的一岁，所愿皆所得。',
  sub_message varchar(200) DEFAULT '祝你天天开心，事事顺利',
  emoji varchar(20) DEFAULT '🎂',
  bg_from varchar(20) DEFAULT '#2E6BF0',
  bg_to varchar(20) DEFAULT '#8B5CF6',
  button_text varchar(30) DEFAULT '谢谢，收下啦',
  updated_at timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("INSERT IGNORE INTO birthday_config (id) VALUES (1)");
$hasBirthdayCol = $db->query("SHOW COLUMNS FROM users LIKE 'birthday'")->fetch(PDO::FETCH_ASSOC);
if (!$hasBirthdayCol) {
    $db->exec("ALTER TABLE users ADD COLUMN birthday DATE NULL DEFAULT NULL");
}

$DEFAULTS = [
    'enabled' => 1,
    'title' => '生日快乐',
    'message' => '今天是你的生日，DOO 全体祝你生日快乐！愿新的一岁，所愿皆所得。',
    'sub_message' => '祝你天天开心，事事顺利',
    'emoji' => '🎂',
    'bg_from' => '#2E6BF0',
    'bg_to' => '#8B5CF6',
    'button_text' => '谢谢，收下啦',
];

function readConfig($db, $defaults) {
    $row = $db->query("SELECT * FROM birthday_config WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    if (!$row) return $defaults + [];
    $out = $defaults;
    foreach ($defaults as $k => $v) {
        if (array_key_exists($k, $row) && $row[$k] !== null) $out[$k] = $row[$k];
    }
    $out['enabled'] = intval($out['enabled']) ? 1 : 0;
    $out['updated_at'] = $row['updated_at'] ?? null;
    return $out;
}

// ---------- GET ----------
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $action = $_GET['action'] ?? '';

    // 后台统计
    if ($action === 'stats') {
        if (session_status() === PHP_SESSION_NONE) session_start();
        require_once __DIR__ . '/admin_auth.php';
        checkAdminAuth('manage_splash');
        $total = intval($db->query("SELECT COUNT(*) FROM users WHERE birthday IS NOT NULL AND birthday > '1900-01-01'")->fetchColumn());
        $today = intval($db->query("SELECT COUNT(*) FROM users WHERE birthday IS NOT NULL AND DATE_FORMAT(birthday,'%m-%d') = DATE_FORMAT(CURDATE(),'%m-%d')")->fetchColumn());
        $rows = $db->query(
            "SELECT id, username, nickname, DATE_FORMAT(birthday,'%Y-%m-%d') AS birthday
             FROM users
             WHERE birthday IS NOT NULL AND birthday > '1900-01-01'"
        )->fetchAll(PDO::FETCH_ASSOC);
        // 在 PHP 侧算「距下次生日天数」，规避 MySQL 跨年/闰日比较的坑
        $todayTs = strtotime(date('Y-m-d'));
        $list = [];
        foreach ($rows as $r) {
            $ts = strtotime($r['birthday']);
            if (!$ts) continue;
            $md = date('m-d', $ts);
            $thisYear = strtotime(date('Y') . '-' . $md);
            if ($md === '02-29' && !intval(date('L'))) {
                $thisYear = strtotime(date('Y') . '-03-01');
            }
            $days = (int)round(($thisYear - $todayTs) / 86400);
            if ($days < 0) {
                $nextYear = strtotime((date('Y') + 1) . '-' . $md);
                if ($md === '02-29') {
                    $nextYear = strtotime((date('Y') + 1) . '-03-01');
                    if (intval(date('L', strtotime((date('Y') + 1) . '-01-01')))) {
                        $nextYear = strtotime((date('Y') + 1) . '-02-29');
                    }
                }
                $days = (int)round(($nextYear - $todayTs) / 86400);
            }
            $r['md'] = $md;
            $r['days_left'] = $days;
            $list[] = $r;
        }
        usort($list, function ($a, $b) { return $a['days_left'] - $b['days_left']; });
        $list = array_slice($list, 0, 30);
        echo json_encode(['code' => 200, 'data' => [
            'total' => $total,
            'today' => $today,
            'upcoming' => $list,
        ]], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // App：配置 + 是否今天生日
    $cfg = readConfig($db, $DEFAULTS);

    $token = '';
    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $token = preg_replace('/^Bearer\s+/i', '', trim($_SERVER['HTTP_AUTHORIZATION']));
    }
    if ($token === '') $token = isset($_GET['auth_token']) ? trim($_GET['auth_token']) : '';
    $uid = isset($_GET['user_id']) ? intval($_GET['user_id']) : 0;

    $user = null;
    if ($token !== '') {
        $s = $db->prepare("SELECT id, nickname, username, birthday FROM users WHERE auth_token = ? LIMIT 1");
        $s->execute([$token]);
        $user = $s->fetch(PDO::FETCH_ASSOC);
    } elseif ($uid > 0) {
        $s = $db->prepare("SELECT id, nickname, username, birthday FROM users WHERE id = ? LIMIT 1");
        $s->execute([$uid]);
        $user = $s->fetch(PDO::FETCH_ASSOC);
    }

    $isBirthday = false;
    $age = null;
    $name = '';
    if ($user && !empty($user['birthday']) && $user['birthday'] !== '0000-00-00') {
        $name = $user['nickname'] !== null && $user['nickname'] !== '' ? $user['nickname'] : $user['username'];
        $bdTs = strtotime($user['birthday']);
        $bdMd = date('m-d', $bdTs);
        $todayMd = date('m-d');
        if ($bdMd === $todayMd) {
            $isBirthday = true;
        } elseif ($bdMd === '02-29') {
            // 闰日生日：平年顺延到 3 月 1 日
            $isLeap = intval(date('L')) === 1;
            if (!$isLeap && $todayMd === '03-01') $isBirthday = true;
        }
        $bdYear = intval(date('Y', $bdTs));
        if ($bdYear > 1900) {
            $age = intval(date('Y')) - $bdYear;
            if (date('md') < $bdMd) $age -= 1;
        }
    }

    echo json_encode(['code' => 200, 'data' => array_merge($cfg, [
        'is_birthday' => $isBirthday,
        'name' => $name,
        'age' => $age,
        'has_birthday' => (bool)($user && !empty($user['birthday'])),
        // 仅在 token 认证（本人）时回传生日日期，防止按 user_id 遍历泄露
        'birthday' => ($token !== '' && $user && !empty($user['birthday']) && $user['birthday'] !== '0000-00-00')
            ? substr($user['birthday'], 0, 10) : null,
    ])], JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------- POST（后台保存） ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (session_status() === PHP_SESSION_NONE) session_start();
    require_once __DIR__ . '/admin_auth.php';
    checkAdminAuth('manage_splash');

    $input = json_decode(file_get_contents("php://input"), true);
    if (!is_array($input)) $input = $_POST;

    $fields = ['enabled', 'title', 'message', 'sub_message', 'emoji', 'bg_from', 'bg_to', 'button_text'];
    $sets = [];
    $params = [];
    foreach ($fields as $f) {
        if (isset($input[$f])) {
            $v = $input[$f];
            if ($f === 'enabled') $v = intval($v) ? 1 : 0;
            if ($f === 'emoji') $v = mb_substr((string)$v, 0, 8);
            $sets[] = "$f = :$f";
            $params[$f] = is_string($v) ? trim($v) : $v;
        }
    }
    if (empty($sets)) {
        http_response_code(400);
        echo json_encode(['code' => 400, 'message' => '无参数']);
        exit;
    }
    $params['id'] = 1;
    $stmt = $db->prepare("UPDATE birthday_config SET " . implode(', ', $sets) . " WHERE id = :id");
    // 行不存在时补一条
    $stmt->execute($params);
    if ($stmt->rowCount() === 0) {
        $exists = $db->query("SELECT id FROM birthday_config WHERE id = 1")->fetch();
        if (!$exists) {
            $db->exec("INSERT INTO birthday_config (id) VALUES (1)");
            $stmt->execute($params);
        }
    }
    echo json_encode(['code' => 200, 'message' => '保存成功'], JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(405);
echo json_encode(['code' => 405, 'message' => 'Method Not Allowed']);
