<?php
/**
 * admin_behaviors.php - 用户行为分析与管理
 *
 * 统一 action 入口(admin_token 鉴权):
 *   GET  action=list        用户行为汇总列表(分页/搜索/按行为数排序)
 *   GET  action=detail      单用户行为明细(分页/类型筛选/关联内容标题)
 *   GET  action=types       行为类型统计(全站或单用户)
 *   POST action=delete      删除单条行为记录
 *   POST action=clear_user  清空某用户全部行为
 */
require_once __DIR__ . '/../config/Session.php';
Session::start();
require_once __DIR__ . '/cors_headers.php';
require_once __DIR__ . '/admin_auth.php';
checkAdminAuth();
require_once __DIR__ . '/../config/Database.php';

$db = (new Database())->getConnection();
$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_GET['action']) ? $_GET['action'] : ($method === 'POST' && isset($_POST['action']) ? $_POST['action'] : 'list');
if ($method === 'POST') {
    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in)) $in = $_POST;
} else {
    $in = $_GET;
}

try {
    switch ($action) {

        // ── 用户行为汇总列表 ──
        case 'list': {
            $page = max(1, (int)($in['page'] ?? 1));
            $limit = min(100, max(1, (int)($in['limit'] ?? 20)));
            $offset = ($page - 1) * $limit;
            $keyword = trim((string)($in['keyword'] ?? ''));

            $where = '';
            $bind = array();
            if ($keyword !== '') {
                $where = " AND (u.username LIKE ? OR u.nickname LIKE ?)";
                $bind[] = "%$keyword%";
                $bind[] = "%$keyword%";
            }
            // 总数
            $st = $db->prepare("SELECT COUNT(*) c FROM (SELECT u.id FROM users u JOIN user_behaviors b ON b.user_id=u.id WHERE 1=1 $where GROUP BY u.id) t");
            $st->execute($bind);
            $total = (int)$st->fetchColumn();

            $sql = "SELECT u.id, u.username, u.nickname, u.role, u.level,
                           COUNT(b.id) AS total,
                           SUM(b.type = 'content_click') AS clicks,
                           SUM(b.type = 'page_view') AS views,
                           SUM(b.type = 'page_stay') AS stays,
                           SUM(b.type = 'rec_view') AS exposures,
                           COALESCE(SUM(CASE WHEN b.type = 'page_stay' THEN b.duration ELSE 0 END), 0) AS stay_seconds,
                           COUNT(DISTINCT DATE(FROM_UNIXTIME(b.timestamp / 1000))) AS active_days,
                           MAX(b.timestamp) AS last_ts
                    FROM users u JOIN user_behaviors b ON b.user_id = u.id
                    WHERE 1=1 $where
                    GROUP BY u.id
                    ORDER BY total DESC, u.id ASC
                    LIMIT $limit OFFSET $offset";
            $st = $db->prepare($sql);
            $st->execute($bind);
            $users = array();
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                // 偏好分类 TOP1：只分析图片（content 表），不分析文章（articles）；
                // 时间判据：图片创建时间须 ≤ 行为时间（毫秒时间戳），避免新插入的 content 误匹配历史行为；
                // 只统计主动行为（点击/浏览/停留），排除 rec_view 曝光（推荐流自动展示，不代表主动偏好）
                $topCat = '';
                $q = $db->prepare(
                    "SELECT cat, COUNT(*) c FROM (
                        SELECT c.category COLLATE utf8mb4_general_ci AS cat
                        FROM user_behaviors b
                        JOIN content c ON c.id = b.content_id AND c.created_at <= FROM_UNIXTIME(b.timestamp / 1000)
                        WHERE b.user_id = ? AND b.content_id REGEXP '^[0-9]+$'
                          AND b.type IN ('content_click', 'page_view', 'page_stay')
                          AND c.category <> ''
                     ) t
                     GROUP BY cat ORDER BY c DESC LIMIT 1"
                );
                $q->execute(array($r['id']));
                if ($tc = $q->fetch(PDO::FETCH_ASSOC)) $topCat = $tc['cat'];
                $users[] = array(
                    'user_id' => (int)$r['id'],
                    'username' => $r['username'],
                    'nickname' => $r['nickname'] ?: $r['username'],
                    'role' => $r['role'],
                    'level' => (int)$r['level'],
                    'total' => (int)$r['total'],
                    'clicks' => (int)$r['clicks'],
                    'views' => (int)$r['views'],
                    'stays' => (int)$r['stays'],
                    'exposures' => (int)$r['exposures'],
                    'stay_seconds' => (int)$r['stay_seconds'],
                    'active_days' => (int)$r['active_days'],
                    'top_category' => $topCat,
                    'last_active' => $r['last_ts'] ? date('Y-m-d H:i:s', (int)($r['last_ts'] / 1000)) : null,
                );
            }
            echo json_encode(array('code' => 200, 'message' => '成功', 'data' => array('items' => $users, 'total' => $total)), JSON_UNESCAPED_UNICODE);
            break;
        }

        // ── 单用户行为明细 ──
        case 'detail': {
            $userId = (int)($in['user_id'] ?? 0);
            if ($userId <= 0) { echo json_encode(array('code' => 400, 'message' => 'user_id 必填'), JSON_UNESCAPED_UNICODE); break; }
            $page = max(1, (int)($in['page'] ?? 1));
            $limit = min(100, max(1, (int)($in['limit'] ?? 30)));
            $offset = ($page - 1) * $limit;
            $type = trim((string)($in['type'] ?? ''));

            $where = "b.user_id = ?";
            $bind = array($userId);
            if ($type !== '' && $type !== 'all') {
                $where .= " AND b.type = ?";
                $bind[] = $type;
            }
            $st = $db->prepare("SELECT COUNT(*) c FROM user_behaviors b WHERE $where");
            $st->execute($bind);
            $total = (int)$st->fetchColumn();

            $sql = "SELECT b.id, b.type, b.content_id, b.content_type, b.duration, b.timestamp,
                           NULLIF(c.title, '') AS title,
                           NULLIF(c.category, '') AS category,
                           c.image_url AS image_url
                    FROM user_behaviors b
                    LEFT JOIN content c ON c.id = b.content_id AND c.created_at <= FROM_UNIXTIME(b.timestamp / 1000)
                    WHERE $where
                    ORDER BY b.id DESC
                    LIMIT $limit OFFSET $offset";
            $st = $db->prepare($sql);
            $st->execute($bind);
            $items = array();
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                $items[] = array(
                    'id' => (int)$r['id'],
                    'type' => $r['type'],
                    'content_id' => $r['content_id'],
                    'content_type' => $r['content_type'],
                    'title' => $r['title'],
                    'category' => $r['category'],
                    'image_url' => $r['image_url'],
                    'duration' => (int)$r['duration'],
                    'timestamp' => $r['timestamp'] ? date('Y-m-d H:i:s', (int)($r['timestamp'] / 1000)) : null,
                );
            }
            // 用户信息
            $u = null;
            $st = $db->prepare("SELECT id, username, nickname, role, level FROM users WHERE id = ?");
            $st->execute(array($userId));
            if ($ur = $st->fetch(PDO::FETCH_ASSOC)) {
                $u = array('user_id' => (int)$ur['id'], 'username' => $ur['username'], 'nickname' => $ur['nickname'] ?: $ur['username'], 'role' => $ur['role'], 'level' => (int)$ur['level']);
            }
            echo json_encode(array('code' => 200, 'message' => '成功', 'data' => array('user' => $u, 'items' => $items, 'total' => $total)), JSON_UNESCAPED_UNICODE);
            break;
        }

        // ── 行为类型统计 ──
        case 'types': {
            $userId = (int)($in['user_id'] ?? 0);
            $where = '';
            $bind = array();
            if ($userId > 0) { $where = "WHERE user_id = ?"; $bind[] = $userId; }
            $st = $db->prepare("SELECT type, COUNT(*) c FROM user_behaviors $where GROUP BY type ORDER BY c DESC");
            $st->execute($bind);
            $rows = array();
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) $rows[] = array('type' => $r['type'], 'count' => (int)$r['c']);
            echo json_encode(array('code' => 200, 'message' => '成功', 'data' => $rows), JSON_UNESCAPED_UNICODE);
            break;
        }

        // ── 删除单条行为 ──
        case 'delete': {
            $id = (int)($in['id'] ?? 0);
            if ($id <= 0) { echo json_encode(array('code' => 400, 'message' => 'id 必填'), JSON_UNESCAPED_UNICODE); break; }
            $st = $db->prepare("DELETE FROM user_behaviors WHERE id = ?");
            $st->execute(array($id));
            echo json_encode(array('code' => 200, 'message' => '已删除', 'data' => array('id' => $id)), JSON_UNESCAPED_UNICODE);
            break;
        }

        // ── 清空某用户全部行为 ──
        case 'clear_user': {
            $userId = (int)($in['user_id'] ?? 0);
            if ($userId <= 0) { echo json_encode(array('code' => 400, 'message' => 'user_id 必填'), JSON_UNESCAPED_UNICODE); break; }
            $st = $db->prepare("DELETE FROM user_behaviors WHERE user_id = ?");
            $st->execute(array($userId));
            echo json_encode(array('code' => 200, 'message' => '已清空该用户全部行为', 'data' => array('user_id' => $userId)), JSON_UNESCAPED_UNICODE);
            break;
        }

        // ── 行为趋势（近 N 天，按日分类型） ──
        case 'trend': {
            $days = min(90, max(1, (int)($in['days'] ?? 30)));
            $since = (time() - $days * 86400) * 1000;
            $st = $db->prepare(
                "SELECT DATE(FROM_UNIXTIME(timestamp/1000)) AS d, type, COUNT(*) AS c
                 FROM user_behaviors WHERE timestamp >= ? GROUP BY d, type ORDER BY d"
            );
            $st->execute(array($since));
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            // 摊平成 {date: {type: count}} 并补全 0
            $series = array(); $dates = array();
            foreach ($rows as $r) {
                $series[$r['d']][$r['type']] = (int)$r['c'];
                if (!in_array($r['d'], $dates)) $dates[] = $r['d'];
            }
            $types = array('page_view', 'rec_view', 'content_click', 'page_stay');
            echo json_encode(array(
                'code' => 200,
                'data' => array(
                    'dates' => $dates,
                    'types' => $types,
                    'series' => $series
                )
            ), JSON_UNESCAPED_UNICODE);
            break;
        }

        // ── 24 小时活跃分布 ──
        case 'hourly': {
            $days = min(30, max(1, (int)($in['days'] ?? 7)));
            $since = (time() - $days * 86400) * 1000;
            $st = $db->prepare(
                "SELECT HOUR(FROM_UNIXTIME(timestamp/1000)) AS h, COUNT(*) AS c
                 FROM user_behaviors WHERE timestamp >= ? GROUP BY h"
            );
            $st->execute(array($since));
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            $hours = array_fill(0, 24, 0);
            foreach ($rows as $r) $hours[(int)$r['h']] = (int)$r['c'];
            echo json_encode(array('code' => 200, 'data' => array('hours' => $hours)), JSON_UNESCAPED_UNICODE);
            break;
        }

        // ── 行为类型分布（环形图数据） ──
        case 'type_dist': {
            $days = min(90, max(1, (int)($in['days'] ?? 30)));
            $since = (time() - $days * 86400) * 1000;
            $st = $db->prepare(
                "SELECT type, COUNT(*) AS c FROM user_behaviors WHERE timestamp >= ? GROUP BY type ORDER BY c DESC"
            );
            $st->execute(array($since));
            echo json_encode(array('code' => 200, 'data' => $st->fetchAll(PDO::FETCH_ASSOC)), JSON_UNESCAPED_UNICODE);
            break;
        }

        // ── 相似用户（min-max 归一化 + 欧氏距离，纳入行为量级） ──
        case 'similar': {
            $userId = (int)($in['user_id'] ?? 0);
            $topN = min(10, max(1, (int)($in['top'] ?? 5)));
            // 全用户行为特征向量
            $sql = "SELECT u.id, u.username, u.nickname, u.role,
                           COUNT(b.id) AS total,
                           SUM(b.type = 'content_click') AS clicks,
                           SUM(b.type = 'page_view') AS views,
                           SUM(b.type = 'page_stay') AS stays,
                           SUM(b.type = 'rec_view') AS exposures,
                           COALESCE(SUM(CASE WHEN b.type = 'page_stay' THEN b.duration ELSE 0 END), 0) AS stay_seconds,
                           COUNT(DISTINCT DATE(FROM_UNIXTIME(b.timestamp / 1000))) AS active_days
                    FROM users u JOIN user_behaviors b ON b.user_id = u.id
                    GROUP BY u.id, u.username, u.nickname, u.role
                    HAVING COUNT(b.id) > 0";
            $users = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            $vec = array();
            $l1p = function($x) { $x = (float)$x; return log(1 + $x); };
            foreach ($users as $u) {
                // log1p 对数压缩：抑制超活跃离群值把维度压死，让分数分布拉开、区分度更好
                $vec[(int)$u['id']] = array(
                    $l1p($u['clicks']), $l1p($u['views']), $l1p($u['stays']),
                    $l1p($u['exposures']), $l1p($u['stay_seconds']), $l1p($u['active_days'])
                );
            }
            if (!isset($vec[$userId])) {
                echo json_encode(array('code' => 200, 'data' => array('similar' => array())), JSON_UNESCAPED_UNICODE);
                break;
            }
            // min-max 归一化 + 欧氏距离：既保结构比例又纳入行为量级（余弦只对比例敏感、丢掉量级）
            $dims = count($vec[$userId]);
            $mins = array_fill(0, $dims, PHP_INT_MAX);
            $maxs = array_fill(0, $dims, 0);
            foreach ($vec as $v) {
                for ($i = 0; $i < $dims; $i++) {
                    if ($v[$i] < $mins[$i]) $mins[$i] = $v[$i];
                    if ($v[$i] > $maxs[$i]) $maxs[$i] = $v[$i];
                }
            }
            $norm = function($v) use ($mins, $maxs, $dims) {
                $r = array();
                for ($i = 0; $i < $dims; $i++) {
                    $span = $maxs[$i] - $mins[$i];
                    $r[$i] = $span > 0 ? ($v[$i] - $mins[$i]) / $span : 0.5;
                }
                return $r;
            };
            $euclid = function($a, $b) {
                $s = 0;
                for ($i = 0; $i < count($a); $i++) { $d = $a[$i] - $b[$i]; $s += $d * $d; }
                return sqrt($s);
            };
            $targetN = $norm($vec[$userId]);
            $similar = array();
            foreach ($users as $u) {
                $id = (int)$u['id'];
                if ($id === $userId) continue;
                $dist = $euclid($targetN, $norm($vec[$id]));
                $sim = 1 / (1 + $dist);
                $similar[] = array(
                    'id' => $id, 'username' => $u['username'], 'nickname' => $u['nickname'],
                    'role' => $u['role'], 'similarity' => round($sim * 100, 1),
                    'total' => (int)$u['total'], 'active_days' => (int)$u['active_days']
                );
            }
            usort($similar, fn($a, $b) => $b['similarity'] <=> $a['similarity']);
            $similar = array_slice($similar, 0, $topN);
            echo json_encode(array('code' => 200, 'data' => array('similar' => $similar)), JSON_UNESCAPED_UNICODE);
            break;
        }

        default:
            echo json_encode(array('code' => 400, 'message' => '未知 action'), JSON_UNESCAPED_UNICODE);
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(array('code' => 500, 'message' => '失败: ' . $e->getMessage()), JSON_UNESCAPED_UNICODE);
}
