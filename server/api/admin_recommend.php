<?php
/**
 * admin_recommend.php - 内容推荐管理（管理员）
 *
 * GET  action=overview  → 推荐统计（内容数/参与推荐/行为数/用户数/热门TOP10）
 * GET  action=contents  → 图片内容列表（search/category 筛选，含推荐状态与点击数）
 * GET  action=groups    → 相似图片组（算法 pHash 分类识别结果 + 组内两两相似度）
 * POST action=toggle    → 切换内容推荐状态（content.recommended 0/1）
 */
require_once __DIR__ . '/../config/Session.php';
Session::start();
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");
header("Access-Control-Allow-Origin: *");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/admin_auth.php';
checkAdminAuth();

require_once __DIR__ . '/../config/Database.php';

$method = $_SERVER['REQUEST_METHOD'];
$input = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
$action = isset($_GET['action']) ? trim($_GET['action']) : (isset($input['action']) ? trim($input['action']) : 'overview');

try {
    $db = (new Database())->getConnection();

    if ($action === 'contents') {
        $search = trim($_GET['search'] ?? ($input['search'] ?? ''));
        $category = trim($_GET['category'] ?? ($input['category'] ?? ''));
        $source = trim($_GET['source'] ?? ($input['source'] ?? ''));
        $limit = min(100, max(1, (int)($_GET['limit'] ?? 50)));
        // 真分页：支持 page（默认 1）；未传 page 时保持向后兼容拉全量（LIMIT 生效）
        $page = max(1, (int)($_GET['page'] ?? ($input['page'] ?? 0)));
        $where = "c.image_url != ''";
        $params = array();
        if ($search !== '') {
            $where .= " AND c.title LIKE ?";
            $params[] = '%' . $search . '%';
        }
        if ($category !== '') {
            $where .= " AND c.category = ?";
            $params[] = $category;
        }
        if ($source === 'doo' || $source === 'goo') {
            $where .= " AND c.source = ?";
            $params[] = $source;
        }
        // 总条数（筛选条件下）
        $cntSt = $db->prepare("SELECT COUNT(*) FROM content c WHERE $where");
        $cntSt->execute($params);
        $total = (int)$cntSt->fetchColumn();
        $sql = "SELECT c.id, c.title, c.category, c.tags, c.image_url, c.video_url, c.status, c.recommended, c.is_pinned, c.pin_time, c.source, c.created_at,
                       (SELECT COUNT(*) FROM user_behaviors b WHERE b.content_id = c.id AND b.type = 'content_click') AS click_cnt
                FROM content c WHERE $where ORDER BY c.is_pinned DESC, c.pin_time DESC, c.id DESC LIMIT $limit";
        if ($page > 1) $sql .= " OFFSET " . (($page - 1) * $limit);
        $st = $db->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        // 分类列表
        $cats = array();
        foreach ($db->query("SELECT DISTINCT category FROM content WHERE image_url != '' AND category != ''") as $c) {
            $cats[] = $c['category'];
        }
        echo json_encode(array('code' => 200, 'message' => '成功', 'data' => array('items' => $rows, 'categories' => $cats, 'total' => $total, 'page' => $page, 'limit' => $limit)), JSON_UNESCAPED_UNICODE);

    } elseif ($action === 'algo_config') {
        // ── 推荐算法参数（GET：读取当前生效参数）──
        $algo = algoSettingsAdmin($db);
        echo json_encode(array(
            'code' => 200, 'message' => '成功',
            'data' => array(
                'algo' => $algo,
                'weights_text' => sprintf('CB %.2f + UserCF %.2f + ItemCF %.2f + Hot %.2f', $algo['w_cb'], $algo['w_cf'], $algo['w_itemcf'], $algo['w_hot']),
                'explore_text' => sprintf('冷启动 %.0f%% / 成长 %.0f%% / 成熟 %.0f%%', $algo['explore_cold'] * 100, $algo['explore_grow'] * 100, $algo['explore_mature'] * 100)
            )
        ), JSON_UNESCAPED_UNICODE);

    } elseif ($action === 'save_algo_config' && $method === 'POST') {
        // ── 推荐算法参数保存（POST）──
        $fields = array('w_cb', 'w_cf', 'w_itemcf', 'w_hot', 'total_need', 'decay_days', 'w_click', 'w_stay_max', 'w_view', 'explore_cold', 'explore_grow', 'explore_mature', 'fresh_days', 'fresh_boost');
        $saved = 0;
        foreach ($fields as $f) {
            if (!isset($input[$f])) continue;
            $v = trim((string)$input[$f]);
            if ($v === '' || !is_numeric($v)) continue;
            $db->prepare("INSERT INTO api_settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)")
                ->execute(array('algo_' . $f, $v));
            $saved++;
        }
        if ($saved > 0) {
            require_once __DIR__ . '/../config/Cache.php';
            Cache::forget('recommend:images:*');
        }
        echo json_encode(array('code' => 200, 'message' => "已保存 {$saved} 项算法参数（推荐缓存已清）"), JSON_UNESCAPED_UNICODE);

    } elseif ($action === 'groups') {
        // ── 相似图片组：按类别分组（人物/海/森林…每组一类），显示该类图片和数量 ──
        // 分组维度 = content.category（如"人物/美女"为一组），供后台查看推荐池类别构成
        $rows = $db->query(
            "SELECT c.id, c.title, c.image_url, c.category, c.recommended,
                    (SELECT COUNT(*) FROM user_behaviors b WHERE b.content_id = c.id AND b.type = 'content_click') AS click_cnt
             FROM content c
             WHERE c.image_url != '' AND c.status = 'published'
             ORDER BY c.category, c.id DESC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $groups = array();
        $byCat = array();
        foreach ($rows as $r) {
            $cat = $r['category'] ?: '未分类';
            $byCat[$cat][] = $r;
        }
        foreach ($byCat as $cat => $items) {
            $groups[] = array(
                'category' => $cat,
                'size' => count($items),
                'click_total' => array_sum(array_column($items, 'click_cnt')),
                'recommended_count' => count(array_filter($items, function ($it) { return (int)$it['recommended'] === 1; })),
                'items' => array_map(function ($it) {
                    return array(
                        'id' => (int)$it['id'],
                        'title' => $it['title'] ?: ('内容 #' . $it['id']),
                        'image_url' => $it['image_url'],
                        'category' => $it['category'],
                        'recommended' => (int)$it['recommended'],
                        'click_cnt' => (int)$it['click_cnt']
                    );
                }, array_slice($items, 0, 8)) // 每组最多展示 8 张缩略图
            );
        }
        // 按组内数量降序
        usort($groups, function ($a, $b) { return $b['size'] - $a['size']; });
        echo json_encode(array(
            'code' => 200, 'message' => '成功',
            'data' => array(
                'groups' => $groups,
                'total_categories' => count($groups),
                'total_items' => count($rows)
            )
        ), JSON_UNESCAPED_UNICODE);

    } elseif ($action === 'fingerprints') {
        // ── 视觉指纹去重：读指纹表同源组，组内两两算 pHash 相似度 ──
        // 独立于类别分组；用于识别"同一张图/同源图"并执行去重操作
        $rows = $db->query(
            "SELECT f.group_id, f.source_id, f.phash, f.dhash, c.title, c.image_url, c.recommended
             FROM image_fingerprints f
             LEFT JOIN content c ON f.source_table = 'content' AND c.id = f.source_id
             WHERE f.group_id > 0 AND f.phash IS NOT NULL AND f.phash <> ''
             ORDER BY f.group_id, f.source_id"
        )->fetchAll(PDO::FETCH_ASSOC);

        $groups = array();
        $byGroup = array();
        foreach ($rows as $r) {
            $byGroup[$r['group_id']][] = $r;
        }
        foreach ($byGroup as $gid => $items) {
            // 组内两两相似度（phash 汉明距离）
            $pairs = array();
            $n = count($items);
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    $h = hammingHex($items[$i]['phash'], $items[$j]['phash']);
                    $pairs[] = array(
                        'a' => (int)$items[$i]['source_id'],
                        'b' => (int)$items[$j]['source_id'],
                        'hamming' => $h,
                        'similarity' => round((64 - $h) / 64 * 100, 1)
                    );
                }
            }
            $groups[] = array(
                'group_id' => (int)$gid,
                'size' => $n,
                'recommended_count' => count(array_filter($items, function ($it) { return (int)$it['recommended'] === 1; })),
                'items' => array_map(function ($it) {
                    return array(
                        'id' => (int)$it['source_id'],
                        'title' => $it['title'] ?: ('内容 #' . $it['source_id']),
                        'image_url' => $it['image_url'],
                        'phash' => $it['phash'],
                        'recommended' => (int)$it['recommended']
                    );
                }, $items),
                'pairs' => $pairs
            );
        }
        // 按组大小降序，同大小的优先展示"推荐数>1"的组（有去重价值）
        usort($groups, function ($a, $b) {
            if ($b['size'] !== $a['size']) return $b['size'] - $a['size'];
            return ($b['recommended_count'] - $a['recommended_count']);
        });
        $total = (int)$db->query("SELECT COUNT(*) FROM image_fingerprints WHERE source_table = 'content'")->fetchColumn();
        $ungrouped = (int)$db->query("SELECT COUNT(*) FROM image_fingerprints WHERE source_table = 'content' AND (group_id <= 0 OR group_id IS NULL)")->fetchColumn();
        echo json_encode(array(
            'code' => 200, 'message' => '成功',
            'data' => array(
                'groups' => $groups,
                'total_fingerprints' => $total,
                'grouped' => $total - $ungrouped,
                'ungrouped' => $ungrouped
            )
        ), JSON_UNESCAPED_UNICODE);

    } elseif ($action === 'dedup' && $method === 'POST') {
        // ── 一键去重：支持单组 / 批量组 / 全部组（all=1）──
        //    每组保留 1 张推荐图（点击最高且 recommended=1 优先），其余同源图 recommended=0
        $groupId = (int)($input['group_id'] ?? 0);
        $all = !empty($input['all']);
        $groupIds = array();
        if ($all) {
            // 全部同源组（含不足 2 张的组，统一走函数判断）
            $st = $db->query("SELECT DISTINCT group_id FROM image_fingerprints WHERE source_table = 'content' AND group_id > 0");
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $g) $groupIds[] = (int)$g;
        } elseif (isset($input['group_ids']) && is_array($input['group_ids'])) {
            foreach ($input['group_ids'] as $g) { $g = (int)$g; if ($g > 0) $groupIds[] = $g; }
            $groupIds = array_values(array_unique($groupIds));
        } elseif (isset($input['group_ids']) && is_string($input['group_ids'])) {
            foreach (explode(',', (string)$input['group_ids']) as $g) { $g = (int)trim($g); if ($g > 0) $groupIds[] = $g; }
        } elseif ($groupId > 0) {
            $groupIds[] = $groupId;
        }
        if (empty($groupIds)) {
            http_response_code(400);
            echo json_encode(array('code' => 400, 'message' => '参数无效: 缺少 group_id / group_ids / all'), JSON_UNESCAPED_UNICODE);
            exit;
        }

        // 单组去重：返回 array('group_id', 'kept'(1/0), 'removed', 'kept_id')
        $dedupOne = function ($db, $gid) {
            $st = $db->prepare(
                "SELECT f.source_id, c.recommended,
                        (SELECT COUNT(*) FROM user_behaviors b WHERE b.content_id = f.source_id AND b.type = 'content_click') AS click_cnt
                 FROM image_fingerprints f
                 LEFT JOIN content c ON f.source_table = 'content' AND c.id = f.source_id
                 WHERE f.group_id = ? AND f.source_table = 'content'"
            );
            $st->execute(array($gid));
            $members = $st->fetchAll(PDO::FETCH_ASSOC);
            if (count($members) < 2) {
                return array('group_id' => $gid, 'kept' => 0, 'removed' => 0, 'kept_id' => 0);
            }
            // 保留规则：点击数最高且 recommended=1 的优先保留；其余全部 recommended=0
            usort($members, function ($a, $b) {
                if ($a['recommended'] != $b['recommended']) return $b['recommended'] - $a['recommended'];
                return $b['click_cnt'] - $a['click_cnt'];
            });
            $keepId = (int)$members[0]['source_id'];
            $removed = 0;
            $upd = $db->prepare("UPDATE content SET recommended = 0 WHERE id = ? AND recommended = 1");
            foreach ($members as $m) {
                $mid = (int)$m['source_id'];
                if ($mid === $keepId) continue;
                if ((int)$m['recommended'] === 1) {
                    $upd->execute(array($mid));
                    $removed++;
                }
            }
            // 确保保留的那张是推荐状态
            $db->prepare("UPDATE content SET recommended = 1 WHERE id = ?")->execute(array($keepId));
            return array('group_id' => $gid, 'kept' => 1, 'removed' => $removed, 'kept_id' => $keepId);
        };

        $processed = 0; $totalRemoved = 0; $keptIds = array();
        foreach ($groupIds as $gid) {
            $r = $dedupOne($db, $gid);
            $processed++;
            $totalRemoved += $r['removed'];
            if ($r['kept_id'] > 0) $keptIds[] = $r['kept_id'];
        }
        require_once __DIR__ . '/../config/Cache.php';
        Cache::forget('recommend:images:*');
        echo json_encode(array(
            'code' => 200,
            'message' => "已去重 {$processed} 组: 移出推荐 {$totalRemoved} 张, 保留 " . implode(',', $keptIds),
            'data' => array('processed' => $processed, 'removed' => $totalRemoved, 'kept' => $keptIds)
        ), JSON_UNESCAPED_UNICODE);

    } elseif ($action === 'pin' && $method === 'POST') {
        // ── 主推/置顶：content.is_pinned=1 的内容排推荐流最前（按 pin_time 倒序）──
        $id = (int)($input['id'] ?? 0);
        if ($id <= 0 || !isset($input['pinned'])) {
            http_response_code(400);
            echo json_encode(array('code' => 400, 'message' => '参数无效: 需要 id 和 pinned'), JSON_UNESCAPED_UNICODE);
            exit;
        }
        $pinned = !empty($input['pinned']) ? 1 : 0;
        $st = $db->prepare("UPDATE content SET is_pinned = ?, pin_time = ? WHERE id = ?");
        $st->execute(array($pinned, $pinned ? date('Y-m-d H:i:s') : null, $id));
        // 置顶变化影响所有用户推荐序，清缓存
        require_once __DIR__ . '/../config/Cache.php';
        Cache::forget('recommend:images:*');
        echo json_encode(array(
            'code' => 200,
            'message' => $pinned ? "已置顶 #{$id}（推荐流最前）" : "已取消置顶 #{$id}",
            'data' => array('id' => $id, 'is_pinned' => $pinned)
        ), JSON_UNESCAPED_UNICODE);

    } elseif ($action === 'toggle' && $method === 'POST') {
        $id = (int)($input['id'] ?? 0);
        $val = isset($input['recommended']) ? (int)$input['recommended'] : -1;
        if ($id <= 0 || !in_array($val, array(0, 1), true)) {
            http_response_code(400);
            echo json_encode(array('code' => 400, 'message' => '参数无效'), JSON_UNESCAPED_UNICODE);
            exit;
        }
        $st = $db->prepare("UPDATE content SET recommended = ? WHERE id = ?");
        $st->execute(array($val, $id));
        // 清推荐缓存
        require_once __DIR__ . '/../config/Cache.php';
        Cache::forget('recommend:images:*');
        echo json_encode(array('code' => 200, 'message' => '已' . ($val ? '加入' : '移出') . '推荐池', 'data' => array('id' => $id, 'recommended' => $val)), JSON_UNESCAPED_UNICODE);

    } elseif ($action === 'tag_one') {
        // ── 单张 AI 重打标（GLM-4V）──
        $id = (int)($input['id'] ?? 0);
        if ($id <= 0) { echo json_encode(array('code' => 400, 'message' => 'id 必填'), JSON_UNESCAPED_UNICODE); exit; }
        require_once __DIR__ . '/tag_glm.php';
        $st = $db->prepare("SELECT id, image_url FROM content WHERE id = ?");
        $st->execute(array($id));
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || empty($row['image_url'])) { echo json_encode(array('code' => 404, 'message' => '内容不存在或无图片'), JSON_UNESCAPED_UNICODE); exit; }
        $res = glmTagImage($row['image_url']);
        if (!$res['ok']) { echo json_encode(array('code' => 500, 'message' => '打标失败: ' . $res['error']), JSON_UNESCAPED_UNICODE); exit; }
        $d = $res['data'];
        $st = $db->prepare("UPDATE content SET category = ?, tags = ? WHERE id = ?");
        $st->execute(array($d['category'], json_encode($d['tags'], JSON_UNESCAPED_UNICODE), $id));
        require_once __DIR__ . '/../config/Cache.php';
        Cache::forget('recommend:images:*');
        echo json_encode(array('code' => 200, 'message' => '已重新打标', 'data' => array('id' => $id, 'category' => $d['category'], 'tags' => $d['tags'], 'desc' => $d['desc'])), JSON_UNESCAPED_UNICODE);

    } else { // overview（含算法信息 / 行为分布 / CTR）
        $total = (int)$db->query("SELECT COUNT(*) FROM content WHERE image_url != ''")->fetchColumn();
        $recOn = (int)$db->query("SELECT COUNT(*) FROM content WHERE image_url != '' AND recommended = 1")->fetchColumn();
        $clickCnt = (int)$db->query("SELECT COUNT(*) FROM user_behaviors WHERE type = 'content_click'")->fetchColumn();
        $viewCnt = (int)$db->query("SELECT COUNT(*) FROM user_behaviors WHERE type = 'page_view'")->fetchColumn();
        $stayCnt = (int)$db->query("SELECT COUNT(*) FROM user_behaviors WHERE type = 'page_stay'")->fetchColumn();
        $recViewCnt = (int)$db->query("SELECT COUNT(*) FROM user_behaviors WHERE type = 'rec_view'")->fetchColumn();
        $users = (int)$db->query("SELECT COUNT(DISTINCT user_id) FROM user_behaviors")->fetchColumn();
        // CTR：内容点击 / 推荐曝光（优先 rec_view；无曝光上报时退回 page_view；两者不相加，避免重复计数）
        $ctrBasis = $recViewCnt > 0 ? 'rec_view' : 'page_view';
        $denom = $recViewCnt > 0 ? $recViewCnt : $viewCnt;
        $ctr = $denom > 0 ? round($clickCnt / $denom * 100, 2) : 0;
        // 热门 TOP10
        $hot = $db->query("SELECT c.id, c.title, c.image_url, c.recommended,
                                  (SELECT COUNT(*) FROM user_behaviors b WHERE b.content_id = c.id AND b.type = 'content_click') AS click_cnt
                           FROM content c WHERE c.image_url != ''
                           ORDER BY click_cnt DESC, c.id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
        $algo = algoSettingsAdmin($db);
        echo json_encode(array(
            'code' => 200, 'message' => '成功',
            'data' => array(
                'algorithm' => array(
                    'version' => 'fusion-2.2',
                    'name' => '融合推荐（内容 + UserCF/ItemCF 协同 + 热度 + 类别配额探索）',
                    'weights' => sprintf('CB %.2f + UserCF %.2f + ItemCF %.2f + Hot %.2f', $algo['w_cb'], $algo['w_cf'], $algo['w_itemcf'], $algo['w_hot']),
                    'behavior_weights' => sprintf('click %s / stay(时长/60 上限%s) / view %s', (int)$algo['w_click'], (int)$algo['w_stay_max'], (int)$algo['w_view']),
                    'decay_days' => (float)$algo['decay_days'],
                    'freshness' => sprintf('近 %d 天新内容加权 +%.0f%%（随天数线性衰减）', (int)$algo['fresh_days'], $algo['fresh_boost'] * 100),
                    'diversity' => '类别配额探索（exploit/explore 平衡）+ 视觉同源去重（每组只推 1 条）',
                    'mmr_limit' => 4,
                    'visual' => 'pHash 粗分组 + SIFT RANSAC 复核,同源图去重/偏好泛化',
                    'explore' => sprintf('探索比例按行为量动态调整: 冷启动 %.0f%% / 成长 %.0f%% / 成熟 %.0f%%,偏好类别按画像权重分配配额', $algo['explore_cold'] * 100, $algo['explore_grow'] * 100, $algo['explore_mature'] * 100)
                ),
                'total' => $total, 'recommended_on' => $recOn,
                'behavior' => array(
                    'content_click' => $clickCnt,
                    'page_view' => $viewCnt,
                    'page_stay' => $stayCnt,
                    'rec_view' => $recViewCnt
                ),
                'behavior_count' => $clickCnt + $viewCnt + $stayCnt + $recViewCnt,
                'behavior_users' => $users,
                'ctr' => $ctr,
                'ctr_basis' => $ctrBasis,
                'hot_top' => $hot
            )
        ), JSON_UNESCAPED_UNICODE);
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(array('code' => 500, 'message' => '操作失败: ' . $e->getMessage()), JSON_UNESCAPED_UNICODE);
}

/** 计算两个 16 位 hex 字符串（pHash）的汉明距离（视觉指纹相似度） */
function hammingHex($a, $b)
{
    $a = strtolower(trim($a));
    $b = strtolower(trim($b));
    if (strlen($a) !== strlen($b)) return 64;
    $dist = 0;
    for ($i = 0; $i < strlen($a); $i++) {
        $x = hexdec($a[$i]) ^ hexdec($b[$i]);
        while ($x) { $dist += $x & 1; $x >>= 1; }
    }
    return $dist;
}

/** 读推荐算法参数（与 recommend_images.php 的 algoSettings 同为 api_settings 来源） */
function algoSettingsAdmin($db): array
{
    $defaults = array(
        'w_cb' => 0.4, 'w_cf' => 0.2, 'w_itemcf' => 0.2, 'w_hot' => 0.2,
        'total_need' => 50, 'decay_days' => 30,
        'w_click' => 10, 'w_stay_max' => 5, 'w_view' => 1,
        'explore_cold' => 0.5, 'explore_grow' => 0.35, 'explore_mature' => 0.2,
        'fresh_days' => 7, 'fresh_boost' => 0.15,
    );
    try {
        $st = $db->prepare("SELECT skey, svalue FROM api_settings WHERE skey LIKE 'algo_%' OR skey LIKE 'recommend_%'");
        $st->execute();
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $out = $defaults;
        // 与 recommend_images.php 的 algoSettings 保持同一优先级：旧键 recommend_* 先读，algo_* 后读生效
        foreach (array(0, 1) as $pass) {
            foreach ($rows as $r) {
                $k = (string)$r['skey'];
                $isNew = (strpos($k, 'algo_') === 0);
                $isOld = (!$isNew && strpos($k, 'recommend_') === 0);
                if ($pass === 0 && !$isOld) continue;
                if ($pass === 1 && !$isNew) continue;
                $k = $isNew ? substr($k, 5) : substr($k, 10); // algo_w_cb / recommend_w_cb → w_cb
                if (!array_key_exists($k, $defaults)) continue;
                $v = trim((string)$r['svalue']);
                if ($v === '') continue;
                $out[$k] = is_float($defaults[$k]) || is_int($defaults[$k]) ? (float)$v : $v;
            }
        }
        return $out;
    } catch (Exception $e) {
        return $defaults;
    }
}
