<?php
/**
 * source_name_helper.php — 内容来源展示映射 + content 条目格式化
 * 依据：PRD v0.6 §6.4 + OpenAPI 定稿 v1.0.0
 *
 * 单一映射表：
 *  - 默认映射在 contentSourceNameDefaults()（改这里要发版）；
 *  - 运行期改名不改代码：在 api_settings 写 skey='content_source_name_map'，
 *    svalue 为 JSON（如 {"goo":"综合资讯","doo":"站内"}），与默认表合并覆盖。
 *  - 库内 source 原值不删不改；空/NULL/未知/中文兜底展示「站内」。
 */

function contentSourceNameDefaults() {
    return array(
        'doo'        => '站内',
        'goo'        => '综合资讯',
        'weibo'      => '微博',
        'toutiao'    => '头条',
        'zhihu'      => '知乎',
        'douyin'     => '抖音',
        'xiaohongshu'=> '小红书',
        'hackernews' => 'HackerNews',
        'intl_news'  => '国际新闻',
    );
}

/**
 * 取映射表（默认 + api_settings 覆盖），单次请求内静态缓存
 * @param PDO|null $db
 * @return array lower(source) => display name（含 '_default' 兜底键）
 */
function contentSourceNameMap($db = null) {
    static $map = null;
    if ($map !== null) return $map;

    $map = contentSourceNameDefaults();
    $map['_default'] = '站内';

    if ($db instanceof PDO) {
        try {
            $st = $db->prepare("SELECT svalue FROM api_settings WHERE skey = ? LIMIT 1");
            $st->execute(array('content_source_name_map'));
            $raw = $st->fetchColumn();
            if (is_string($raw) && trim($raw) !== '') {
                $custom = json_decode($raw, true);
                if (is_array($custom)) {
                    foreach ($custom as $k => $v) {
                        if (!is_string($k) || !is_string($v) || $v === '') continue;
                        $map[strtolower(trim($k))] = $v;
                    }
                }
            }
        } catch (Exception $e) {
            // 配置读取失败按默认映射，不影响主流程
        }
    }
    return $map;
}

/**
 * source 原值 → 展示名（空/NULL/未知 → 站内）
 */
function contentSourceName($source, $db = null) {
    $map = contentSourceNameMap($db);
    $key = strtolower(trim((string)$source));
    if ($key !== '' && isset($map[$key])) return $map[$key];
    return $map['_default'];
}

/**
 * 给 content 行补展示字段（不改原有列的值和类型）
 *  - source_name：映射表展示名
 *  - published_at：status=published 时为 created_at 格式化，否则 null
 *  - images：content.images JSON 解码为数组，无则 null
 */
function contentFormatItem($row, $db = null) {
    if (!is_array($row)) return $row;

    $row['source_name'] = contentSourceName(isset($row['source']) ? $row['source'] : '', $db);

    $status = isset($row['status']) ? $row['status'] : '';
    if ($status === 'published' && !empty($row['created_at'])) {
        $ts = strtotime($row['created_at']);
        $row['published_at'] = $ts ? date('Y-m-d H:i:s', $ts) : null;
    } else {
        $row['published_at'] = null;
    }

    $imgs = array_key_exists('images', $row) ? $row['images'] : null;
    if (is_string($imgs) && $imgs !== '') {
        $decoded = json_decode($imgs, true);
        $row['images'] = is_array($decoded) ? array_values($decoded) : null;
    } elseif ($imgs === null || $imgs === '') {
        $row['images'] = null;
    } elseif (!is_array($imgs)) {
        $row['images'] = null;
    }

    return $row;
}
