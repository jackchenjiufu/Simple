<?php
/**
 * fetch_hot_item_details.php — 热榜条目详情抓取（摘要 + 首图），只读文章表，写 hot_item_details。
 *
 * 覆盖来源：微博、头条、知乎 三个来源「当天最新一篇热榜文章」的全部条目。
 *  - 知乎：官方 hot-list API（excerpt_area + image_area + link），按标题匹配；
 *  - 头条：官方 hot-board API（官方首图 + Url），摘要用 Bing RSS（按标题，相关性校验后写入）；
 *  - 微博：源 API 需登录，摘要用 Bing RSS（相关性校验），不配图（按技术负责人确认：微博只出摘要+来源占位）。
 * 图片统一下载转存到 doo/server/uploads/hot/，库里存相对路径（/doo/server/uploads/hot/xxx.jpg）。
 *
 * 用法：
 *   php fetch_hot_item_details.php              # 正式：写库 + 转存图片
 *   php fetch_hot_item_details.php --dry-run    # 演练：不写库、图片存 /tmp/hot_item_dryrun/
 *   php fetch_hot_item_details.php --dry-run --limit=5
 * 建议 cron（08:30 auto_operate.php 之后；越贴近 08:30 标题漂移越小）：
 *   35 8 * * * php /www/wwwroot/139.196.185.197_7070/doo/server/sql/fetch_hot_item_details.php >> /var/log/doo_hot_item_details.log 2>&1
 */
if (php_sapi_name() !== 'cli') { http_response_code(403); exit("CLI only\n"); }

$DRY = in_array('--dry-run', $argv, true);
$LIMIT = 0;
foreach ($argv as $a) { if (preg_match('/^--limit=(\d+)$/', $a, $m)) $LIMIT = (int)$m[1]; }

require __DIR__ . '/../config/Database.php';

const UA_PC = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
const UA_ZH = 'Mozilla/5.0 (Linux; Android 10; zhihu)';
const UPLOAD_REL = '/doo/server/uploads/hot/';

$pdo = (new Database())->getConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$saveDir = $DRY ? '/tmp/hot_item_dryrun' : __DIR__ . '/../uploads/hot';
if (!is_dir($saveDir)) { @mkdir($saveDir, 0775, true); }

/* ---------------- HTTP 工具 ---------------- */
function http_get($url, $ua = UA_PC, $headers = [], $timeout = 20) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_USERAGENT => $ua,
        CURLOPT_HTTPHEADER => array_merge(['Accept-Language: zh-CN,zh;q=0.9'], $headers),
        CURLOPT_ENCODING => '',
    ]);
    $body = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($body === false) { return ['', $err]; }
    return [(string)$body, ''];
}

/** 并发请求（默认并发 5），返回 [url => body] */
function http_get_multi(array $urls, $ua = UA_PC, $timeout = 20, $concurrency = 5) {
    $out = [];
    $chunks = array_chunk($urls, max(1, $concurrency));
    foreach ($chunks as $chunk) {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($chunk as $u) {
            $ch = curl_init($u);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_USERAGENT => $ua, CURLOPT_ENCODING => '',
                CURLOPT_HTTPHEADER => ['Accept-Language: zh-CN,zh;q=0.9'],
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[(int)$ch] = [$u, $ch];
        }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) { curl_multi_select($mh, 1.0); }
        } while ($running && $status == CURLM_OK);
        foreach ($handles as [$u, $ch]) {
            $body = curl_multi_getcontent($ch);
            $out[$u] = $body === null ? '' : (string)$body;
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
    }
    return $out;
}

/* ---------------- 文本工具 ---------------- */
function clean_text($s) {
    $s = html_entity_decode(strip_tags((string)$s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = preg_replace('/\s+/u', ' ', $s);
    return trim((string)$s);
}
function norm_title($s) {
    $s = mb_strtolower((string)$s, 'UTF-8');
    return preg_replace('/[^\p{L}\p{N}]+/u', '', $s);
}
function bigrams($s) {
    $s = preg_replace('/[^\p{L}\p{N}]+/u', '', (string)$s);
    $len = mb_strlen($s, 'UTF-8');
    $set = [];
    for ($i = 0; $i < $len - 1; $i++) { $set[mb_substr($s, $i, 2, 'UTF-8')] = 1; }
    return $set;
}
/** 摘要与标题的相关度（中文二字节重合比例） */
function overlap($title, $desc) {
    if ($title === '' || $desc === '') return 0.0;
    $a = bigrams($title); $b = bigrams($desc);
    if (!$a) return 0.0;
    return count(array_intersect_key($a, $b)) / count($a);
}

/** 从热榜文章正文解析 `**N. 标题** ... [看原文](url)` */
function parse_items($content) {
    $items = [];
    if (!preg_match_all('/\*\*(\d+)\.\s*(.+?)\*\*(.*?)(?=\*\*\d+\.\s|\z)/us', (string)$content, $m, PREG_SET_ORDER)) {
        return $items;
    }
    foreach ($m as $x) {
        $no = (int)$x[1];
        $title = trim($x[2]);
        $link = '';
        if (preg_match('/\[看原文\]\((https?:\/\/[^)\s]+)\)/u', $x[3], $lm)) { $link = $lm[1]; }
        if ($no > 0 && $title !== '') { $items[] = ['no' => $no, 'title' => $title, 'link' => $link]; }
    }
    return $items;
}

/** Bing RSS 按标题取摘要：返回 [title => ['summary'=>..., 'link'=>...]]，不相关的不写摘要 */
function bing_summaries(array $titles) {
    $result = [];
    $titles = array_values(array_unique($titles));
    if (!$titles) return $result;
    $urlOf = [];
    foreach ($titles as $t) {
        $u = 'https://cn.bing.com/search?format=rss&q=' . rawurlencode($t);
        $urlOf[$u] = $t;
    }
    $bodies = http_get_multi(array_keys($urlOf), UA_PC, 20, 5);
    foreach ($bodies as $u => $xml) {
        $t = $urlOf[$u];
        $summary = ''; $link = '';
        if (preg_match('/<item>(.*?)<\/item>/s', $xml, $im)) {
            $item = $im[1];
            if (preg_match('/<description>(.*?)<\/description>/s', $item, $dm)) {
                $desc = clean_text($dm[1]);
                $desc = rtrim($desc, '… .');
                if (mb_strlen($desc, 'UTF-8') >= 15 && overlap($t, $desc) >= 0.2) {
                    $summary = mb_substr($desc, 0, 300, 'UTF-8');
                }
            }
            if (preg_match('/<link>(.*?)<\/link>/s', $item, $lm)) { $link = html_entity_decode(trim($lm[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'); }
        }
        $result[$t] = ['summary' => $summary, 'link' => $link];
    }
    return $result;
}

/** 兜底首图：从搜索结果落地页取 og:image / twitter:image */
function fetch_og_images(array $urls, $ua = UA_PC, $timeout = 20, $concurrency = 5) {
    $out = [];
    $urls = array_values(array_unique(array_filter($urls)));
    if (!$urls) return $out;
    $bodies = http_get_multi($urls, $ua, $timeout, $concurrency);
    foreach ($bodies as $u => $html) {
        $img = '';
        if ($html !== '') {
            if (preg_match('/<meta[^>]+(?:property|name)=["\'](?:og:image|twitter:image)["\'][^>]*content=["\']([^"\']+)["\']/i', $html, $m)
                || preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]*(?:property|name)=["\'](?:og:image|twitter:image)["\']/i', $html, $m)) {
                $img = html_entity_decode(trim($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (strpos($img, '//') === 0) { $img = 'https:' . $img; }
                if (!preg_match('#^https?://#i', $img)) { $img = ''; }
                if ($img !== '' && preg_match('/logo|icon|avatar|qrcode|spacer|blank|pixel/i', $img)) { $img = ''; }
            }
        }
        $out[$u] = $img;
    }
    return $out;
}

function load_readability() {
    static $loaded = null;
    if ($loaded !== null) return $loaded;
    $p = __DIR__ . '/../lib/readability/vendor/autoload.php';
    if (is_file($p)) { require_once $p; $loaded = class_exists('fivefilters\\Readability\\Readability'); }
    else { $loaded = false; }
    return $loaded;
}

function resolve_url($src, $base) {
    $src = trim(html_entity_decode((string)$src, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($src === '' || stripos($src, 'data:') === 0) return '';
    if (strpos($src, '//') === 0) return (strpos($base, 'https://') === 0 ? 'https:' : 'http:') . $src;
    if (preg_match('#^https?://#i', $src)) return $src;
    $p = parse_url($base);
    if (!$p || empty($p['scheme']) || empty($p['host'])) return '';
    $root = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    if ($src[0] === '/') return $root . $src;
    $dir = preg_replace('#/[^/]*$#', '/', $p['path'] ?? '/');
    return $root . $dir . $src;
}

/** 正文 HTML 白名单净化 + 图片转存（最多 6 张），返回净化后的 HTML */
function sanitize_content($html, $base, $articleId, $saveDir, $dry) {
    if (trim((string)$html) === '') return '';
    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body><div id="rw-root">' . $html . '</div></body></html>', LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    $xp = new DOMXPath($doc);
    foreach ($xp->query('//script|//style|//iframe|//noscript|//form|//input|//button|//svg|//canvas|//video|//audio|//object|//embed') as $n) {
        if ($n->parentNode) $n->parentNode->removeChild($n);
    }
    $allow = ['p','br','h1','h2','h3','h4','ul','ol','li','strong','b','em','i','blockquote','a','img','figure','figcaption','table','thead','tbody','tr','td','th','code','pre','hr','span','div','section'];
    $nodes = [];
    foreach ($xp->query('//div[@id="rw-root"]//*') as $n) { $nodes[] = $n; }
    foreach ($nodes as $n) {
        if (!$n->parentNode) continue;
        $tag = strtolower($n->nodeName);
        if (!in_array($tag, $allow, true)) {
            while ($n->firstChild) { $n->parentNode->insertBefore($n->firstChild, $n); }
            $n->parentNode->removeChild($n);
            continue;
        }
        $attrs = [];
        foreach ($n->attributes as $a) { $attrs[] = $a->nodeName; }
        foreach ($attrs as $an) {
            $anl = strtolower($an);
            $keep = ($tag === 'img' && in_array($anl, ['src', 'alt'], true)) || ($tag === 'a' && in_array($anl, ['href'], true));
            if (!$keep) $n->removeAttribute($an);
        }
        if ($tag === 'a') {
            $href = $n->getAttribute('href');
            if ($href === '' || !preg_match('#^https?://#i', $href)) { $n->removeAttribute('href'); }
            else { $n->setAttribute('rel', 'nofollow noopener'); $n->setAttribute('target', '_blank'); }
        }
    }
    $imgs = [];
    foreach ($xp->query('//div[@id="rw-root"]//img') as $im) { $imgs[] = $im; }
    $imgIdx = 0;
    foreach ($imgs as $im) {
        if (!$im->parentNode) continue;
        if ($imgIdx >= 6) { $im->parentNode->removeChild($im); continue; }
        $src = resolve_url($im->getAttribute('src'), $base);
        if ($src === '') { $im->parentNode->removeChild($im); continue; }
        $rel = save_image($src, $articleId, 'c' . $imgIdx, $saveDir, $dry);
        if ($rel === '') { $im->parentNode->removeChild($im); continue; }
        $im->setAttribute('src', $rel);
        $im->setAttribute('loading', 'lazy');
        $imgIdx++;
    }
    $root = $xp->query('//div[@id="rw-root"]')->item(0);
    if (!$root) return '';
    $out = '';
    foreach ($root->childNodes as $c) { $out .= $doc->saveHTML($c); }
    return trim($out);
}

/** fivefilters/readability 抽正文（头条/知乎；无正文返回 ''） */
function extract_readability($html, $url, $articleId, $saveDir, $dry) {
    if (!load_readability()) return '';
    try {
        $rd = new \fivefilters\Readability\Readability(new \fivefilters\Readability\Configuration());
        $rd->parse($html);
        $body = (string)$rd->getContent();
        if ($body === '') return '';
        if (mb_strlen(trim(strip_tags($body)), 'UTF-8') < 120) return '';
        $clean = sanitize_content($body, $url, $articleId, $saveDir, $dry);
        if (mb_strlen(trim(strip_tags($clean)), 'UTF-8') < 120) return '';
        return $clean;
    } catch (\Throwable $e) {
        return '';
    }
}

function save_image($url, $articleId, $no, $saveDir, $dry) {
    static $cache = [];
    if ($url === '') return '';
    if (isset($cache[$url])) return $cache[$url];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_USERAGENT => UA_PC, CURLOPT_ENCODING => '',
        CURLOPT_MAXFILESIZE => 5 * 1024 * 1024,
        CURLOPT_HTTPHEADER => ['Accept: image/avif,image/webp,image/*,*/*;q=0.8'],
    ]);
    $body = curl_exec($ch);
    $ctype = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false || $code !== 200 || strlen($body) < 500 || stripos($ctype, 'image/') === false) {
        $cache[$url] = '';
        return '';
    }
    $ext = 'jpg';
    if (stripos($ctype, 'png') !== false) $ext = 'png';
    elseif (stripos($ctype, 'webp') !== false) $ext = 'webp';
    elseif (stripos($ctype, 'gif') !== false) $ext = 'gif';
    $name = 'hot_' . $articleId . '_' . $no . '_' . substr(md5($url), 0, 8) . '.' . $ext;
    if (@file_put_contents($saveDir . '/' . $name, $body) === false) {
        $cache[$url] = '';
        return '';
    }
    $rel = UPLOAD_REL . $name;
    $cache[$url] = $rel;
    return $rel;
}

/* ---------------- 各来源实时索引 ---------------- */
$zhMap = [];
[$zhRaw, $zhErr] = http_get('https://api.zhihu.com/topstory/hot-list?limit=50', UA_ZH, ['x-api-version: 3.0.91', 'x-app-version: 9.27.0']);
$zhJson = json_decode($zhRaw, true);
foreach (($zhJson['data'] ?? []) as $it) {
    $tg = $it['target'] ?? [];
    $t = trim((string)($tg['title_area']['text'] ?? ''));
    if ($t === '') continue;
    $zhMap[norm_title($t)] = [
        'title' => $t,
        'summary' => trim((string)($tg['excerpt_area']['text'] ?? '')),
        'image' => (string)($tg['image_area']['url'] ?? ''),
        'url' => (string)($tg['link']['url'] ?? ''),
    ];
}

$ttMap = [];
[$ttRaw, $ttErr] = http_get('https://www.toutiao.com/hot-event/hot-board/?origin=toutiao_pc');
$ttJson = json_decode($ttRaw, true);
foreach (($ttJson['data'] ?? []) as $it) {
    $t = trim((string)($it['Title'] ?? ''));
    if ($t === '') continue;
    $ttMap[norm_title($t)] = [
        'title' => $t,
        'image' => (string)($it['Image']['url'] ?? ''),
        'url' => (string)($it['Url'] ?? ''),
    ];
}

function match_index(array $map, $title) {
    $k = norm_title($title);
    if ($k === '') return null;
    if (isset($map[$k])) return $map[$k];
    if (mb_strlen($k, 'UTF-8') < 10) return null;
    foreach ($map as $mk => $v) {
        if ($mk !== '' && mb_strlen($mk, 'UTF-8') >= 10 && (strpos($k, $mk) !== false || strpos($mk, $k) !== false)) {
            return $v;
        }
    }
    return null;
}

/* ---------------- 主流程 ---------------- */
$totalStats = ['items' => 0, 'summary' => 0, 'image' => 0, 'saved' => 0];
$tAll = microtime(true);

foreach (['微博', '头条', '知乎'] as $cat) {
    $t0 = microtime(true);
    $st = $pdo->prepare("SELECT id, content, created_at FROM articles WHERE category = ? AND DATE(created_at) = CURDATE() ORDER BY id DESC LIMIT 1");
    $st->execute([$cat]);
    $article = $st->fetch(PDO::FETCH_ASSOC);
    if (!$article) {
        echo "[{$cat}] 今日无热榜文章，跳过\n";
        continue;
    }
    $articleId = (int)$article['id'];
    $items = parse_items($article['content']);
    if ($LIMIT > 0) { $items = array_slice($items, 0, $LIMIT); }
    if (!$items) {
        echo "[{$cat}] article={$articleId} 正文未解析到条目，跳过\n";
        continue;
    }

    // 1) 先用实时索引匹配（知乎摘要/图、头条官方图/链接）
    $needBing = [];
    $rows = [];
    foreach ($items as $it) {
        $row = [
            'no' => $it['no'], 'title' => $it['title'], 'summary' => '', 'content' => '', 'image_url' => '',
            'source_url' => $it['link'], 'src_image' => '',
        ];
        if ($cat === '知乎') {
            $m = match_index($zhMap, $it['title']);
            if ($m) {
                $row['summary'] = $m['summary'] !== '' ? mb_substr($m['summary'], 0, 300, 'UTF-8') : '';
                $row['src_image'] = $m['image'];
                if ($m['url'] !== '') $row['source_url'] = $m['url'];
            }
            $needBing[] = $it['title']; // 官方摘要已有也要 Bing 链接：供 og 兜底/正文抽取（zhihu.com 直连 403）
        } elseif ($cat === '头条') {
            $m = match_index($ttMap, $it['title']);
            if ($m) {
                $row['src_image'] = $m['image'];
                if ($m['url'] !== '' && $row['source_url'] === '') $row['source_url'] = $m['url'];
            }
            $needBing[] = $it['title'];
        } else { // 微博
            if ($row['source_url'] === '') {
                $row['source_url'] = 'https://s.weibo.com/weibo?q=' . rawurlencode($it['title']);
            }
            $needBing[] = $it['title'];
        }
        $rows[$it['no']] = $row;
    }

    // 2) Bing 摘要（批量并发）
    $bingLinks = [];
    if ($needBing) {
        $bing = bing_summaries($needBing);
        foreach ($rows as $no => &$r) {
            $bt = $bing[$r['title']] ?? null;
            if ($bt && !empty($bt['link'])) $bingLinks[$no] = $bt['link'];
            if ($r['summary'] === '' && $bt && !empty($bt['summary'])) $r['summary'] = $bt['summary'];
            if ($r['source_url'] === '' && $bt && !empty($bt['link'])) $r['source_url'] = $bt['link'];
        }
        unset($r);
    }

    // 2.5) 知乎/头条：官方榜没匹配到（或没图）时，用搜索结果落地页 og:image 兜底首图；微博不配图
    if ($cat !== '微博') {
        $needOg = [];
        foreach ($rows as $no => $r) {
            if ($r['src_image'] === '' && !empty($bingLinks[$no])) $needOg[$no] = $bingLinks[$no];
        }
        if ($needOg) {
            $og = fetch_og_images(array_values($needOg));
            foreach ($needOg as $no => $link) {
                if (!empty($og[$link])) $rows[$no]['src_image'] = $og[$link];
            }
        }
    }

    // 2.8) readability 正文抽取（头条/知乎；微博不抽；zhihu.com 直连 403 跳过）
    $contentOk = 0;
    if ($cat !== '微博') {
        foreach ($rows as $no => &$r) {
            $cu = $bingLinks[$no] ?? $r['source_url'];
            if ($cu === '' || !preg_match('#^https?://#i', $cu)) continue;
            $host = strtolower((string)parse_url($cu, PHP_URL_HOST));
            if ($host === '' || strpos($host, 'zhihu.com') !== false || strpos($host, 'weibo.com') !== false) continue;
            [$page, $err] = http_get($cu, UA_PC, [], 20);
            if ($page === '' || strlen($page) < 500) continue;
            $clean = extract_readability($page, $cu, $articleId, $saveDir, $DRY);
            if ($clean !== '') { $r['content'] = $clean; $contentOk++; }
        }
        unset($r);
    }

    // 3) 图片转存（知乎、头条；微博不配图）
    $saved = 0;
    foreach ($rows as &$r) {
        if ($cat !== '微博' && $r['src_image'] !== '') {
            $rel = save_image($r['src_image'], $articleId, $r['no'], $saveDir, $DRY);
            if ($rel !== '') { $r['image_url'] = $rel; $saved++; }
        }
        $r['status'] = ($r['summary'] !== '' || $r['image_url'] !== '' || $r['content'] !== '') ? 1 : 0;
    }
    unset($r);

    // 4) 写库（dry-run 不写）
    if (!$DRY) {
        $pdo->beginTransaction();
        $up = $pdo->prepare("INSERT INTO hot_item_details
            (article_id, item_no, source, title, summary, content, image_url, source_url, fetched_at, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
            ON DUPLICATE KEY UPDATE source=VALUES(source), title=VALUES(title), summary=VALUES(summary),
              content=VALUES(content), image_url=VALUES(image_url), source_url=VALUES(source_url),
              fetched_at=VALUES(fetched_at), status=VALUES(status)");
        foreach ($rows as $r) {
            $up->execute([$articleId, $r['no'], $cat, $r['title'], $r['summary'], ($r['content'] !== '' ? $r['content'] : null),
                          $r['image_url'], mb_substr($r['source_url'], 0, 500, 'UTF-8'), $r['status']]);
        }
        $pdo->commit();
    }

    $sumSummary = 0; $sumImage = 0; $sumContent = 0;
    foreach ($rows as $r) {
        if ($r['summary'] !== '') $sumSummary++;
        if ($r['image_url'] !== '') $sumImage++;
        if ($r['content'] !== '') $sumContent++;
    }
    $elapsed = round(microtime(true) - $t0, 1);
    echo "[{$cat}] article={$articleId} items=" . count($rows) . " summary={$sumSummary} content={$sumContent} image={$sumImage} saved={$saved} status1=" . count(array_filter($rows, fn($r) => $r['status'] === 1)) . " {$elapsed}s" . ($DRY ? " (dry-run)" : "") . "\n";

    $totalStats['items'] += count($rows);
    $totalStats['summary'] += $sumSummary;
    $totalStats['content'] = ($totalStats['content'] ?? 0) + $sumContent;
    $totalStats['image'] += $sumImage;
    $totalStats['saved'] += $saved;
}
echo "== done items={$totalStats['items']} summary={$totalStats['summary']} content={$totalStats['content']} image={$totalStats['image']} saved={$totalStats['saved']} total=" . round(microtime(true) - $tAll, 1) . "s" . ($DRY ? " (dry-run, 未写库)" : "") . " ==\n";
