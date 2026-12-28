<?php
/**
 * recommend_images.php - 图片推荐（融合算法 P1+P2+P3）
 *
 * Score = 0.4 x ContentBased + 0.2 x UserCF + 0.2 x ItemCF + 0.2 x HotNorm
 *  - 基于内容：行为加权画像（click/stay/view + 时间衰减）x 分类匹配 + 标签 Jaccard
 *  - 协同过滤 UserCF：行为交集相似用户 -> 其点击过且当前用户未看过的内容
 *  - 协同过滤 ItemCF：用户点过的物品 -> 被同一批人点过的相似物品（物品共现，内容少/用户多场景主力）
 *  - 热门兜底：全局 content_click 排行
 *  - 最新兜底：无任何信号时
 *  - 内容冷启动：近 fresh_days 天新内容新鲜度加权（线性衰减）
 * 工程：已看过去重 / 类别配额(exploit/explore 平衡) / 冷启动降级 / 按用户缓存
 * 行为口径：画像只统计主动行为（content_click / page_stay / page_view），
 *           排除 rec_view 曝光（仅用于 CTR 统计，与 admin_behaviors 偏好口径一致）
 */
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/../config/Database.php';
require_once __DIR__ . '/../config/Cache.php';

try {
    $db = (new Database())->getConnection();
    // limit 不传=0 时无限制（推荐池全量出）；传了则按数值
    $limit = isset($_GET['limit']) ? max(1, (int)$_GET['limit']) : 0;
    $userId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
    // scope=all 时不过滤来源（Goo 客户端调用：推荐池 = 全部图）；默认只推 Doo 图
    $scope = $_GET['scope'] ?? 'all';
    $allScope = ($scope === 'all');
    // 推荐算法参数（后台「内容推荐」可手调，存 api_settings）
    $algo = algoSettings($db);

    $cacheKey = 'recommend:images:' . ($userId > 0 ? $userId : 'anon') . ':' . $limit . ':' . $scope . ':' . md5(json_encode($algo));
    // 默认全池推荐（Doo + Goo 迁移图，同源指纹去重保证不刷屏）；scope=doo 时仅推 Doo 内容
    $imageWhere = "c.image_url != '' AND c.status = 'published' AND c.recommended = 1 AND (c.moderation_status IS NULL OR c.moderation_status NOT IN ('blocked','unsafe'))"
        . ($allScope ? "" : " AND c.source = 'doo'");
    // 无限制上限（limit=0 时取全池，10 万兜底防异常）
    $needLimit = $limit > 0 ? $limit : 100000;
    // 视觉指纹分组(第三层):同源图去重 + 用户点击偏好向同组泛化
    // 指纹组不常变 → 单独缓存，避免每次重算都全表扫描 image_fingerprints
    $groupMap = Cache::remember('recommend:imgfp:groupmap', 600, function () use ($db) {
        $map = array();
        $stFp = $db->query("SELECT source_id, group_id FROM image_fingerprints WHERE source_table = 'content' AND group_id > 0");
        foreach ($stFp->fetchAll(PDO::FETCH_ASSOC) as $rFp) $map[(int)$rFp['source_id']] = (int)$rFp['group_id'];
        return $map;
    });
    // 结果缓存 600s（10 分钟）：大幅降低重算尖峰频率（原 60s）
    $result = Cache::remember($cacheKey, 600, function () use ($db, $userId, $limit, $algo, $allScope, $imageWhere, $needLimit, $groupMap) {
        $needCand = min(100000, $needLimit * 2);

        // ── 1. 用户画像（仅登录且有行为时）──
        if ($userId > 0) {
            $profile = buildUserProfile($db, $userId, $algo);
            if (!empty($profile['cats']) || !empty($profile['clicked_ids'])) {
                $candidates = recommendCandidates($db, $userId, $profile, $needCand, $imageWhere);
                if (count($candidates) >= 3) {
                    $ranked = rankCandidates($candidates, $profile, $userId, $groupMap, $algo, $needLimit);
                    return array('type' => 'personal', 'title' => '为你推荐', 'items' => array_slice($ranked, 0, $needLimit));
                }
            }
        }

        // ── 2. 热门 ──
        $qHot = "SELECT c.id, c.title, c.image_url, c.video_url, c.category, c.tags, c.created_at, u.nickname AS author_name,
                        COALESCE(t.cnt, 0) AS click_cnt
                FROM content c
                LEFT JOIN users u ON u.id = c.user_id
                LEFT JOIN (SELECT content_id, COUNT(*) AS cnt FROM user_behaviors WHERE type = 'content_click' GROUP BY content_id) t ON t.content_id = c.id
                WHERE $imageWhere
                ORDER BY click_cnt DESC, c.id DESC LIMIT $needLimit";
        $hotRows = $db->query($qHot)->fetchAll(PDO::FETCH_ASSOC);
        $hasClick = false;
        foreach ($hotRows as $r) { if ((int)$r['click_cnt'] > 0) { $hasClick = true; break; } }
        if ($hasClick) {
            // 同源图去重:同组只留点击数最高的一条(第三层)
            $seenGroup = array();
            $hotDedup = array();
            foreach ($hotRows as $r) {
                $g = isset($groupMap[(int)$r['id']]) ? $groupMap[(int)$r['id']] : 0;
                if ($g > 0 && isset($seenGroup[$g])) continue;
                if ($g > 0) $seenGroup[$g] = true;
                $hotDedup[] = $r;
            }
            return array('type' => 'hot', 'title' => '热门图片', 'items' => $hotDedup);
        }

        // ── 3. 最新兜底 ──
        $qLatest = "SELECT c.id, c.title, c.image_url, c.video_url, c.category, c.tags, c.created_at, u.nickname AS author_name
                    FROM content c LEFT JOIN users u ON u.id = c.user_id
                    WHERE $imageWhere ORDER BY c.id DESC LIMIT $needLimit";
        return array('type' => 'latest', 'title' => '最新图片', 'items' => $db->query($qLatest)->fetchAll(PDO::FETCH_ASSOC));
    });

    // ── 置顶主推：is_pinned=1 的内容强制排推荐流最前（后台「内容推荐」置顶，所有用户可见）──
    // 三路径（个性化/热门/最新）统一在此前置，算法结果中剔除重复项
    if (!empty($result) && isset($result['items'])) {
        $stPin = $db->query("SELECT c.id, c.title, c.image_url, c.video_url, c.category, c.tags, c.created_at, u.nickname AS author_name,
                    COALESCE(t.cnt, 0) AS click_cnt
                FROM content c
                LEFT JOIN users u ON u.id = c.user_id
                LEFT JOIN (SELECT content_id, COUNT(*) AS cnt FROM user_behaviors WHERE type = 'content_click' GROUP BY content_id) t ON t.content_id = c.id
                WHERE $imageWhere AND c.is_pinned = 1
                ORDER BY c.pin_time DESC, c.id DESC");
        $pinnedRows = $stPin->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($pinnedRows)) {
            $pinnedIds = array();
            $finalItems = array();
            foreach ($pinnedRows as $p) { $pinnedIds[(int)$p['id']] = true; $finalItems[] = $p; }
            foreach ($result['items'] as $it) {
                if (!isset($pinnedIds[(int)$it['id']])) $finalItems[] = $it;
            }
            $result['items'] = array_slice($finalItems, 0, $needLimit);
        }
    }

    echo json_encode(array('code' => 200, 'message' => '成功', 'data' => $result), JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(array('code' => 500, 'message' => '推荐失败: ' . $e->getMessage()), JSON_UNESCAPED_UNICODE);
}

/**
 * 标签解析：兼容 JSON 数组（GLM 打标写回的 ["a","b"]）与逗号分隔（a,b）
 * @return string[]
 */
function parseTags($raw) {
    $raw = trim((string)$raw);
    if ($raw === '') return array();
    $out = array();
    if ($raw[0] === '[') {
        $j = json_decode($raw, true);
        if (is_array($j)) {
            foreach ($j as $t) {
                if (is_string($t) || is_numeric($t)) {
                    $t = trim((string)$t);
                    if ($t !== '' && !in_array($t, $out, true)) $out[] = $t;
                }
            }
            return $out;
        }
    }
    foreach (explode(',', $raw) as $t) {
        $t = trim($t);
        if ($t !== '' && !in_array($t, $out, true)) $out[] = $t;
    }
    return $out;
}

/**
 * 用户画像：近 365 天行为加权（click / stay 时长/60 上限 / view）x 时间衰减
 * 只统计主动行为（content_click / page_stay / page_view），排除 rec_view 曝光。
 * @param array $algo 算法参数（行为权重/衰减天数）
 * @return array {cats: 分类权重, tags: 标签集合, clicked_ids: 已点击 content_id}
 */
function buildUserProfile($db, $userId, $algo = []) {
    $wClick = (float)($algo['w_click'] ?? 10);
    $wStayMax = (float)($algo['w_stay_max'] ?? 5);
    $wView = (float)($algo['w_view'] ?? 1);
    $decayDays = max(1, (float)($algo['decay_days'] ?? 30));
    // content_id 兼容两套图片表：content（新）与 images（旧），任一匹配取分类/标签
    // timestamp 为 BIGINT 毫秒（历史数据），窗口与衰减均按毫秒计算
    $windowMs = (time() - 365 * 86400) * 1000;
    // 排除 rec_view：推荐曝光量随首页刷新大量产生，若计入画像会挤占近 300 条窗口并虚增分类权重
    $q = "SELECT b.type, b.content_id, b.duration, b.timestamp,
                 COALESCE(c.category, i.category) AS category,
                 COALESCE(c.tags, i.tags) AS tags
          FROM user_behaviors b
          LEFT JOIN content c ON c.id = b.content_id
          LEFT JOIN images i ON i.id = b.content_id
          WHERE b.user_id = ? AND b.timestamp > ? AND b.content_id > 0
            AND b.type IN ('content_click', 'page_stay', 'page_view')
          ORDER BY b.timestamp DESC LIMIT 300";
    $st = $db->prepare($q);
    $st->execute(array($userId, $windowMs));
    $cats = array();
    $tagSet = array();
    $clicked = array();
    $now = time();
    while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
        $w = $wView;
        if ($row['type'] === 'content_click') { $w = $wClick; }
        elseif ($row['type'] === 'page_stay') { $w = min($wStayMax, max(1, (int)$row['duration'] / 60)); }
        // 已点击集合：只记 content_click（供已看过降权 / ItemCF 种子 / 视觉同组泛化；浏览与曝光不算）
        if ($row['type'] === 'content_click' && $row['content_id'] > 0) $clicked[(int)$row['content_id']] = true;
        // 时间衰减 exp(-天数/decay_days)（timestamp 为毫秒）
        $days = ($now - (int)$row['timestamp'] / 1000) / 86400;
        if ($days > 0) $w *= exp(-$days / $decayDays);
        if (!empty($row['category'])) {
            $cats[$row['category']] = ($cats[$row['category']] ?? 0) + $w;
        }
        foreach (parseTags($row['tags']) as $t) {
            $tagSet[$t] = true;
        }
    }
    return array(
        'cats' => $cats,
        'tags' => array_keys($tagSet),
        'clicked_ids' => array_keys($clicked)
    );
}

/**
 * 候选集：画像分类 + 协同过滤（相似用户点击过）+ 热门补充
 */
function recommendCandidates($db, $userId, $profile, $need, $imageWhere) {
    $candidates = array();
    $seenIds = array();

    // A. 画像偏好分类的内容
    if (!empty($profile['cats'])) {
        $cats = array_keys($profile['cats']);
        $placeholders = implode(',', array_fill(0, count($cats), '?'));
        $q = "SELECT c.id, c.title, c.image_url, c.video_url, c.category, c.tags, c.created_at,
                     UNIX_TIMESTAMP(c.created_at) AS created_ts,
                     (SELECT COUNT(*) FROM user_behaviors cb WHERE cb.content_id = c.id AND cb.type = 'content_click') AS click_cnt,
                     u.nickname AS author_name
              FROM content c LEFT JOIN users u ON u.id = c.user_id
              WHERE $imageWhere AND c.category IN ($placeholders)
              ORDER BY c.id DESC LIMIT $need";
        $st = $db->prepare($q);
        $st->execute($cats);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($seenIds[$r['id']])) continue;
            $seenIds[$r['id']] = true;
            $candidates[] = $r;
        }
    }

    // B. 协同过滤：相似用户点击过、当前用户未看过的
    $simUsers = similarUsers($db, $userId, 3);
    if (!empty($simUsers)) {
        $placeholders = implode(',', array_fill(0, count($simUsers), '?'));
        $q = "SELECT c.id, c.title, c.image_url, c.video_url, c.category, c.tags, c.created_at,
                     UNIX_TIMESTAMP(c.created_at) AS created_ts,
                     (SELECT COUNT(*) FROM user_behaviors cb WHERE cb.content_id = c.id AND cb.type = 'content_click') AS click_cnt,
                     u.nickname AS author_name,
                     COUNT(*) AS sim_cnt
              FROM user_behaviors b
              JOIN content c ON c.id = b.content_id
              LEFT JOIN users u ON u.id = c.user_id
              WHERE b.user_id IN ($placeholders) AND b.type = 'content_click'
                AND $imageWhere
              GROUP BY c.id ORDER BY sim_cnt DESC LIMIT $need";
        $st = $db->prepare($q);
        $st->execute($simUsers);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($seenIds[$r['id']])) continue;
            $seenIds[$r['id']] = true;
            $r['sim_cnt'] = (int)$r['sim_cnt'];
            $candidates[] = $r;
        }
    }

    // D. ItemCF：用户点过的物品 -> 被同一批人点过的相似物品（共现相似，排除已点过的）
    $itemcfMap = itemSimilarItems($db, $profile['clicked_ids'], 30);
    if (!empty($itemcfMap)) {
        $placeholders = implode(',', array_fill(0, count($itemcfMap), '?'));
        $q = "SELECT c.id, c.title, c.image_url, c.video_url, c.category, c.tags, c.created_at,
                     UNIX_TIMESTAMP(c.created_at) AS created_ts,
                     (SELECT COUNT(*) FROM user_behaviors cb WHERE cb.content_id = c.id AND cb.type = 'content_click') AS click_cnt,
                     u.nickname AS author_name
              FROM content c LEFT JOIN users u ON u.id = c.user_id
              WHERE $imageWhere AND c.id IN ($placeholders)";
        $st = $db->prepare($q);
        $st->execute(array_keys($itemcfMap));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($seenIds[$r['id']])) continue;
            $seenIds[$r['id']] = true;
            $r['itemcf_cnt'] = $itemcfMap[(int)$r['id']];
            $candidates[] = $r;
        }
    }

    // E. 探索通道：用户未点过/弱偏好的类别内容（explore，避免只推同类别导致信息茧房）
    //    取非画像类别的较新内容，每类最多 2 条，保证候选集覆盖足够类别供配额分配
    if (!empty($profile['cats']) && count($profile['cats']) < 15) {
        $prefCats = array_keys($profile['cats']);
        $ph = implode(',', array_fill(0, count($prefCats), '?'));
        $q = "SELECT c.id, c.title, c.image_url, c.video_url, c.category, c.tags, c.created_at,
                     UNIX_TIMESTAMP(c.created_at) AS created_ts,
                     (SELECT COUNT(*) FROM user_behaviors cb WHERE cb.content_id = c.id AND cb.type = 'content_click') AS click_cnt,
                     u.nickname AS author_name
              FROM content c LEFT JOIN users u ON u.id = c.user_id
              WHERE $imageWhere AND (c.category NOT IN ($ph) OR c.category IS NULL OR c.category = '')
              ORDER BY c.id DESC LIMIT $need";
        $st = $db->prepare($q);
        $st->execute($prefCats);
        $exploreByCat = array();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($seenIds[$r['id']])) continue;
            $cat = $r['category'] ?: '_none';
            if (($exploreByCat[$cat] ?? 0) >= 2) continue; // 探索类别每类最多 2 条
            $exploreByCat[$cat] = ($exploreByCat[$cat] ?? 0) + 1;
            $seenIds[$r['id']] = true;
            $r['explore'] = 1;
            $candidates[] = $r;
        }
    }

    // C. 不足补热门
    if (count($candidates) < $need) {
        $exclude = empty($seenIds) ? '0' : implode(',', array_map('intval', array_keys($seenIds)));
        $q = "SELECT c.id, c.title, c.image_url, c.video_url, c.category, c.tags, c.created_at,
                     UNIX_TIMESTAMP(c.created_at) AS created_ts,
                     (SELECT COUNT(*) FROM user_behaviors cb WHERE cb.content_id = c.id AND cb.type = 'content_click') AS click_cnt,
                     u.nickname AS author_name
              FROM content c LEFT JOIN users u ON u.id = c.user_id
              WHERE $imageWhere AND c.id NOT IN ($exclude)
              ORDER BY c.id DESC LIMIT " . ($need - count($candidates));
        foreach ($db->query($q)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $candidates[] = $r;
        }
    }

    return $candidates;
}

/**
 * 相似用户：行为交集（content_id 重合数）TOP-N
 */
function similarUsers($db, $userId, $n = 3) {
    $q = "SELECT b2.user_id, COUNT(DISTINCT b2.content_id) cnt
          FROM user_behaviors b1
          JOIN user_behaviors b2 ON b2.content_id = b1.content_id AND b2.user_id != b1.user_id
          WHERE b1.user_id = ? AND b1.type = 'content_click' AND b2.type = 'content_click'
          GROUP BY b2.user_id ORDER BY cnt DESC LIMIT " . (int)$n;
    $st = $db->prepare($q);
    $st->execute(array($userId));
    $users = array();
    while ($r = $st->fetch(PDO::FETCH_ASSOC)) $users[] = (int)$r['user_id'];
    return $users;
}

/**
 * ItemCF 相似物品：被同一批用户点过的物品互为相似（共现计数）
 * 输入用户已点过的 content_id 列表，返回 map: 相似content_id => 共现用户数
 * 排除用户已点过的（只推新物品）；取最近至多 50 个已点物品做种子
 */
function itemSimilarItems($db, $clickedIds, $n = 30) {
    $seeds = array_slice(array_map('intval', array_values(array_filter($clickedIds))), 0, 50);
    if (empty($seeds)) return array();
    $ph = implode(',', array_fill(0, count($seeds), '?'));
    $q = "SELECT b2.content_id AS item_id, COUNT(DISTINCT b2.user_id) AS co_cnt
          FROM user_behaviors b1
          JOIN user_behaviors b2 ON b2.user_id = b1.user_id AND b2.type = 'content_click'
          WHERE b1.type = 'content_click' AND b1.content_id IN ($ph)
            AND b2.content_id NOT IN ($ph)
          GROUP BY b2.content_id ORDER BY co_cnt DESC, b2.content_id DESC LIMIT " . (int)$n;
    $st = $db->prepare($q);
    $st->execute(array_merge($seeds, $seeds));
    $map = array();
    while ($r = $st->fetch(PDO::FETCH_ASSOC)) $map[(int)$r['item_id']] = (int)$r['co_cnt'];
    return $map;
}

/**
 * 融合排序：0.4 CB + 0.2 UserCF + 0.2 ItemCF + 0.2 Hot，MMR 分类打散，已看过去重，同源图去重(第三层)
 * @param array $groupMap content_id => group_id(视觉指纹分组)
 */
function rankCandidates($candidates, $profile, $userId, $groupMap = array(), $algo = [], $needLimit = 0) {
    // 融合权重
    $wCb = (float)($algo['w_cb'] ?? 0.4);
    $wCf = (float)($algo['w_cf'] ?? 0.2);
    $wItemcf = (float)($algo['w_itemcf'] ?? 0.2);
    $wHot = (float)($algo['w_hot'] ?? 0.2);
    // total_need=0 表示无限制（按请求上限 needLimit 出全部候选）
    $totalNeed = (int)($algo['total_need'] ?? 50);
    if ($totalNeed <= 0) $totalNeed = $needLimit > 0 ? $needLimit : 100000;
    $exploreCold = (float)($algo['explore_cold'] ?? 0.5);
    $exploreGrow = (float)($algo['explore_grow'] ?? 0.35);
    $exploreMature = (float)($algo['explore_mature'] ?? 0.2);
    // 内容冷启动：近 fresh_days 天新内容新鲜度加权
    $freshDays = (float)($algo['fresh_days'] ?? 7);
    $freshBoost = (float)($algo['fresh_boost'] ?? 0.15);
    $nowTs = time();
    // 计算各候选分数
    $scored = array();
    $catMax = empty($profile['cats']) ? 1 : max($profile['cats']);
    $profileTags = $profile['tags'];
    $clickedSet = array_flip($profile['clicked_ids']);
    // 用户点击过的视觉组:兴趣向同源图泛化
    $clickedGroups = array();
    foreach ($profile['clicked_ids'] as $cid) {
        if (isset($groupMap[$cid])) $clickedGroups[$groupMap[$cid]] = true;
    }

    foreach ($candidates as $c) {
        // 已看过：降权而非排除（避免老用户推荐池被清空，未看过的自然排前面）
        $viewed = isset($clickedSet[$c['id']]);

        // CB：分类权重 + 标签 Jaccard
        $catW = isset($profile['cats'][$c['category']]) ? $profile['cats'][$c['category']] : 0;
        $scoreCat = $catMax > 0 ? $catW / $catMax : 0;
        $contentTags = parseTags($c['tags'] ?? '');
        $inter = count(array_intersect($contentTags, $profileTags));
        $union = count(array_unique(array_merge($contentTags, $profileTags)));
        $scoreJ = $union > 0 ? $inter / $union : 0;
        $cb = 0.7 * $scoreCat + 0.3 * $scoreJ;

        // 视觉偏好泛化(第三层):候选图与用户点过的图同源(pHash/SIFT 组)-> CB 加分
        $gid = isset($groupMap[$c['id']]) ? $groupMap[$c['id']] : 0;
        if ($gid > 0 && isset($clickedGroups[$gid])) $cb = min(1.0, $cb + 0.3);

        // CF(UserCF)：相似用户点击次数（sim_cnt）归一化
        $simCnt = isset($c['sim_cnt']) ? (int)$c['sim_cnt'] : 0;
        $cf = $simCnt > 0 ? min(1, $simCnt / 3) : 0;

        // ItemCF：物品共现相似度（co_cnt）归一化——内容少场景下是多样性主力
        $itemcfCnt = isset($c['itemcf_cnt']) ? (int)$c['itemcf_cnt'] : 0;
        $itemcf = $itemcfCnt > 0 ? min(1, $itemcfCnt / 3) : 0;

        // Hot：候选里的点击数（无则 0）
        $hot = isset($c['click_cnt']) ? min(1, (int)$c['click_cnt'] / 10) : 0;

        $score = $wCb * $cb + $wCf * $cf + $wItemcf * $itemcf + $wHot * $hot;
        // 内容冷启动：近 fresh_days 天新内容按年龄线性衰减加权（0 天 +fresh_boost，满 fresh_days 天回到 0）
        if ($freshDays > 0 && $freshBoost > 0 && !empty($c['created_ts'])) {
            $ageDays = ($nowTs - (int)$c['created_ts']) / 86400;
            if ($ageDays < 0) $ageDays = 0;
            if ($ageDays < $freshDays) {
                $score *= 1 + $freshBoost * (1 - $ageDays / $freshDays);
            }
        }
        if ($viewed) $score *= 0.2;
        $scored[] = array('score' => $score, 'item' => $c, 'gid' => $gid);
    }

    // 按分数降序
    usort($scored, function ($a, $b) { return $b['score'] <=> $a['score']; });

    // ── 类别配额制（exploit/explore 平衡）──
    // 分组维度 = 类别（如"人物/美女"一组），不是视觉同源图：
    //   1. 用户偏好类别（画像加权）占主导配额 → 喜欢的类别多推荐
    //   2. 探索配额保留给其他类别 → 探索用户可能喜欢/不喜欢的类别
    //   3. 探索比例随行为量动态调整：行为少(冷启动)探索多，行为丰富后收敛
    $totalBehav = array_sum($profile['cats']);
    if ($totalBehav < 30)      $exploreRatio = $exploreCold;    // 冷启动：探索多
    elseif ($totalBehav < 100) $exploreRatio = $exploreGrow;    // 行为增长中
    else                       $exploreRatio = $exploreMature;  // 成熟用户：偏好主导

    // 偏好类别配额：按画像权重比例分配 (1-exploreRatio) 的席位
    $catQuota = array();          // category => max 条数
    $prefTotal = 0;
    foreach ($profile['cats'] as $cat => $w) {
        if (!empty($cat)) $prefTotal += $w;
    }
    if ($prefTotal > 0) {
        $prefSeats = (int)floor($totalNeed * (1 - $exploreRatio));
        $allocated = 0;
        foreach ($profile['cats'] as $cat => $w) {
            if (empty($cat)) continue;
            $q = (int)floor($prefSeats * $w / $prefTotal);
            if ($q < 1) $q = 1;                     // 偏好类别至少 1 席
            $catQuota[$cat] = $q;
            $allocated += $q;
        }
        // 席位盈余（偏好类别全占满后）计入探索池
        $exploreSeats = $totalNeed - $allocated;
        if ($exploreSeats < $totalNeed * $exploreRatio) {
            $exploreSeats = (int)ceil($totalNeed * $exploreRatio);
        }
    } else {
        $exploreSeats = $totalNeed;                 // 无画像：全探索
    }

    // MMR：按类别配额贪心选高分，配额耗尽则该类别不再入选
    $ranked = array();
    $usedCat = array();
    $usedGroup = array();
    $exploreUsed = array();      // 探索候选已选
    $prefCatSet = array_flip(array_keys($catQuota));
    foreach ($scored as $s) {
        if (count($ranked) >= $totalNeed) break;
        $cat = $s['item']['category'] ?? '';
        $isExplore = !empty($s['item']['explore']) || !isset($prefCatSet[$cat]);
        // 同视觉组只推 1 条（防同款刷屏，保留）
        if ($s['gid'] > 0 && ($usedGroup[$s['gid']] ?? 0) >= 1) continue;
        if ($isExplore) {
            // 探索类别：全局共享探索席位，且同类最多 1 条保证多样性
            if ($exploreSeats <= 0) continue;
            if (!empty($cat) && ($exploreUsed[$cat] ?? 0) >= 1) continue;
            $exploreSeats--;
            if (!empty($cat)) $exploreUsed[$cat] = 1;
        } else {
            // 偏好类别：按配额，配额耗尽则跳过
            $quota = $catQuota[$cat] ?? 1;
            if (($usedCat[$cat] ?? 0) >= $quota) continue;
            $usedCat[$cat] = ($usedCat[$cat] ?? 0) + 1;
        }
        if ($s['gid'] > 0) $usedGroup[$s['gid']] = ($usedGroup[$s['gid']] ?? 0) + 1;
        $it = $s['item'];
        unset($it['created_ts']);
        $ranked[] = $it;
    }
    // 打散后补足（允许同类别，同组仍只留 1 条）
    if (count($ranked) < count($scored) && count($ranked) < $totalNeed) {
        foreach ($scored as $s) {
            if (count($ranked) >= $totalNeed) break;
            if ($s['gid'] > 0 && ($usedGroup[$s['gid']] ?? 0) >= 1) continue;
            $dup = false;
            foreach ($ranked as $r) { if ($r['id'] == $s['item']['id']) { $dup = true; break; } }
            if (!$dup) {
                if ($s['gid'] > 0) $usedGroup[$s['gid']] = ($usedGroup[$s['gid']] ?? 0) + 1;
                $it = $s['item'];
                unset($it['created_ts']);
                $ranked[] = $it;
            }
        }
    }
    return $ranked;
}

/**
 * 推荐算法参数（后台「内容推荐」页可手调，存 api_settings 表）
 * 键: w_cb/w_cf/w_itemcf/w_hot(融合权重) total_need(每屏条数) decay_days(行为衰减天数)
 *     w_click/w_stay_max/w_view(行为权重) explore_cold/explore_grow/explore_mature(探索比例)
 *     fresh_days/fresh_boost(内容冷启动新鲜度：近 N 天新内容线性衰减加权)
 * @return array<string,mixed>
 */
function algoSettings($db): array {
    $defaults = array(
        'w_cb' => 0.4, 'w_cf' => 0.2, 'w_itemcf' => 0.2, 'w_hot' => 0.2,
        'total_need' => 50, 'decay_days' => 30,
        'w_click' => 10, 'w_stay_max' => 5, 'w_view' => 1,
        'explore_cold' => 0.5, 'explore_grow' => 0.35, 'explore_mature' => 0.2,
        'fresh_days' => 7, 'fresh_boost' => 0.15,
    );
    try {
        $st = $db->query("SELECT skey, svalue FROM api_settings WHERE skey LIKE 'algo_%' OR skey LIKE 'recommend_%'");
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $out = $defaults;
        // 两趟读取：先旧键 recommend_w_cb 等（兼容历史配置），再 algo_* 新键（后台保存写入，优先生效）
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
                if (is_float($defaults[$k]) || is_int($defaults[$k])) $out[$k] = (float)$v;
                else $out[$k] = $v;
            }
        }
        return $out;
    } catch (Exception $e) {
        return $defaults;
    }
}
