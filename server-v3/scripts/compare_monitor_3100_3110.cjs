#!/usr/bin/env node
/**
 * 对比主服务 3100 与独立监控服务 3110 的 /api/v3/monitor/* 响应（只读）。
 *
 * 用法（在 139 上，源码仓库目录里）：
 *   /opt/node22/bin/node scripts/compare_monitor_3100_3110.cjs \
 *     [--a http://127.0.0.1:3100/api/v3] [--b http://127.0.0.1:3110/api/v3] \
 *     [--json-out /tmp/monitor-compare.json]
 *
 * 说明：
 * - 自动从 /www/server/doo-node-v3/.env 读 DB 配置并查一个 super_admin 的 auth_token；
 *   全程不打印 token / 密码。
 * - 不发任何写请求：不带 X-Device-Name（避免 touch 刷设备心跳），不调 ingest/io 控制。
 * - 逐条比较 HTTP 状态、X-V3-Backend、X-Request-Id 是否存在、content-type、信封 code/message、
 *   以及 JSON 结构（键集合+类型+数组长度）。数值/文本差异按 volatile 字段归一后单独列出。
 */
const fs = require('fs');
const path = require('path');
const { createRequire } = require('module');

const requireSrc = createRequire('/www/server/doo-node-v3-src/package.json');
const mysql = requireSrc('mysql2/promise');

function arg(name, def) {
  const i = process.argv.indexOf(`--${name}`);
  return i > -1 && process.argv[i + 1] ? process.argv[i + 1] : def;
}

const A = arg('a', 'http://127.0.0.1:3100/api/v3').replace(/\/+$/, '');
const B = arg('b', 'http://127.0.0.1:3110/api/v3').replace(/\/+$/, '');
const JSON_OUT = arg('json-out', '/tmp/monitor-compare-3100-3110.json');

function parseEnv(file) {
  const out = {};
  if (!fs.existsSync(file)) return out;
  for (const raw of fs.readFileSync(file, 'utf8').split(/\r?\n/)) {
    const line = raw.trim();
    if (!line || line.startsWith('#') || !line.includes('=')) continue;
    const i = line.indexOf('=');
    out[line.slice(0, i).trim()] = line.slice(i + 1).trim();
  }
  return out;
}

const env = parseEnv('/www/server/doo-node-v3/.env');

const VOLATILE_KEYS = new Set([
  'ts', 'checked_at', 'generated_at', 'last_seen_at', 'latency_ms', 'dblatencyms',
  'uptimesec', 'uptime_s', 'rssmb', 'heapusedmb', 'heaptotalmb', 'externalmb',
  'durationms', 'now',
]);
const DYNAMIC_ENDPOINTS = new Set([
  'GET monitor/hosts/上海服务器/detail',
  'GET monitor/hosts/盒子H68k/detail',
  'GET monitor/hosts/上海服务器/logs',
  'GET monitor/hosts/盒子H68k/logs',
  'GET monitor/hosts/上海服务器/logs/analysis',
  'GET monitor/hosts/盒子H68k/logs/analysis',
  'GET monitor/hosts/上海服务器/outages',
  'GET monitor/hosts/盒子H68k/outages',
  'GET monitor/dashboard',
  'GET monitor/io/status',
  'GET monitor/io/mode',
]);

function shapeOf(v, depth = 0) {
  if (v === null) return 'null';
  if (Array.isArray(v)) {
    if (!v.length) return 'array<empty>';
    return { array: v.length, item: shapeOf(v[0], depth + 1) };
  }
  if (typeof v === 'object') {
    const out = {};
    for (const k of Object.keys(v).sort()) out[k] = shapeOf(v[k], depth + 1);
    return out;
  }
  return typeof v;
}

function normalize(v, key = '') {
  if (Array.isArray(v)) return v.map((x) => normalize(x));
  if (v && typeof v === 'object') {
    const out = {};
    for (const k of Object.keys(v).sort()) {
      out[k] = VOLATILE_KEYS.has(k.toLowerCase()) ? '<volatile>' : normalize(v[k], k);
    }
    return out;
  }
  return v;
}

function diffValues(a, b, p = '', out = [], limit = 40) {
  if (out.length >= limit) return out;
  if (a === b) return out;
  if (a === null || b === null || typeof a !== typeof b) {
    out.push({ path: p || '$', a: preview(a), b: preview(b) });
    return out;
  }
  if (typeof a !== 'object') {
    out.push({ path: p || '$', a: preview(a), b: preview(b) });
    return out;
  }
  if (Array.isArray(a) || Array.isArray(b)) {
    if (!Array.isArray(a) || !Array.isArray(b)) {
      out.push({ path: p || '$', a: 'array?' + Array.isArray(a), b: 'array?' + Array.isArray(b) });
      return out;
    }
    if (a.length !== b.length) out.push({ path: p + '.length', a: a.length, b: b.length });
    const n = Math.min(a.length, b.length);
    for (let i = 0; i < n && out.length < limit; i++) diffValues(a[i], b[i], `${p}[${i}]`, out, limit);
    return out;
  }
  const keys = new Set([...Object.keys(a), ...Object.keys(b)]);
  for (const k of keys) {
    if (out.length >= limit) break;
    if (!(k in a)) out.push({ path: `${p}.${k}`, a: '<missing>', b: preview(b[k]) });
    else if (!(k in b)) out.push({ path: `${p}.${k}`, a: preview(a[k]), b: '<missing>' });
    else diffValues(a[k], b[k], p ? `${p}.${k}` : k, out, limit);
  }
  return out;
}

function preview(v) {
  if (typeof v === 'string') return v.length > 120 ? v.slice(0, 120) + '…' : v;
  const s = JSON.stringify(v);
  return s && s.length > 120 ? s.slice(0, 120) + '…' : s;
}

async function getToken() {
  const conn = await mysql.createConnection({
    host: env.DB_HOST || '127.0.0.1',
    port: parseInt(env.DB_PORT || '3306', 10),
    database: env.DB_NAME || 'doo-app',
    user: env.DB_USER || 'root',
    password: env.DB_PASS || '',
  });
  try {
    const [r1] = await conn.query(
      "SELECT auth_token FROM users WHERE role = 'super_admin' AND status != 1 AND auth_token IS NOT NULL AND auth_token <> '' ORDER BY id ASC LIMIT 1",
    );
    if (r1.length && r1[0].auth_token) return String(r1[0].auth_token);
    const [r2] = await conn.query(
      "SELECT ut.token AS auth_token FROM user_tokens ut JOIN users u ON u.id = ut.user_id WHERE u.role = 'super_admin' AND u.status != 1 ORDER BY ut.id DESC LIMIT 1",
    );
    if (r2.length && r2[0].auth_token) return String(r2[0].auth_token);
    return '';
  } finally {
    await conn.end();
  }
}

async function req(base, method, endpoint, token, opts = {}) {
  const headers = { ...(opts.headers || {}) };
  if (token) headers.Authorization = `Bearer ${token}`;
  if (opts.json !== undefined) headers['Content-Type'] = 'application/json';
  const t0 = Date.now();
  const ctl = new AbortController();
  const timer = setTimeout(() => ctl.abort(), opts.timeoutMs || 45000);
  try {
    const res = await fetch(`${base}/${endpoint}`, {
      method,
      headers,
      body: opts.json !== undefined ? JSON.stringify(opts.json) : undefined,
      signal: ctl.signal,
    });
    const text = await res.text();
    let json;
    try {
      json = JSON.parse(text);
    } catch {
      json = undefined;
    }
    return {
      status: res.status,
      ms: Date.now() - t0,
      headers: {
        'x-v3-backend': res.headers.get('x-v3-backend'),
        'x-request-id': res.headers.get('x-request-id'),
        'content-type': res.headers.get('content-type'),
        'retry-after': res.headers.get('retry-after'),
      },
      json,
      text: json === undefined ? text.slice(0, 300) : undefined,
    };
  } catch (e) {
    return { status: 0, ms: Date.now() - t0, error: String(e && e.message ? e.message : e) };
  } finally {
    clearTimeout(timer);
  }
}

const ENDPOINTS = [
  'monitor/overview',
  'monitor/services',
  'monitor/alerts/channels',
  'monitor/alerts/stats?days=7',
  'monitor/alerts?limit=10',
  'monitor/io/status',
  'monitor/io/mode',
  'monitor/dashboard',
  'monitor/hosts/%E4%B8%8A%E6%B5%B7%E6%9C%8D%E5%8A%A1%E5%99%A8/outages?days=7',
  'monitor/hosts/%E4%B8%8A%E6%B5%B7%E6%9C%8D%E5%8A%A1%E5%99%A8/detail',
  'monitor/hosts/%E4%B8%8A%E6%B5%B7%E6%9C%8D%E5%8A%A1%E5%99%A8/logs?lines=30&src=app',
  'monitor/hosts/%E4%B8%8A%E6%B5%B7%E6%9C%8D%E5%8A%A1%E5%99%A8/logs/analysis?hours=24',
  'monitor/hosts/%E7%9B%92%E5%AD%90H68k/outages?days=7',
  'monitor/hosts/%E7%9B%92%E5%AD%90H68k/detail',
  'monitor/devices',
  'monitor/settings/push',
];

function keyOf(p) {
  const [method, ...rest] = p.split(' ');
  let endpoint = rest.join(' ');
  const q = endpoint.indexOf('?');
  if (q > -1) endpoint = endpoint.slice(0, q);
  try {
    endpoint = endpoint
      .split('/')
      .map((seg) => decodeURIComponent(seg))
      .join('/');
  } catch {}
  return `${method} ${endpoint}`;
}

async function compareOne(label, method, endpoint, token, opts = {}) {
  // 串行发请求：io-service 等共享后端单线程，并发打会把第二个请求挤到 6s 超时，测出假差异
  const ra = await req(A, method, endpoint, token, opts);
  const rb = await req(B, method, endpoint, token, opts);
  const result = {
    label,
    endpoint,
    a: { status: ra.status, ms: ra.ms, headers: ra.headers, error: ra.error },
    b: { status: rb.status, ms: rb.ms, headers: rb.headers, error: rb.error },
    pass: true,
    issues: [],
  };
  if (ra.error || rb.error) {
    result.pass = false;
    result.issues.push(`请求失败 A=${ra.error || ra.status} B=${rb.error || rb.status}`);
  }
  if (ra.status !== rb.status) {
    result.pass = false;
    result.issues.push(`HTTP 状态不同 A=${ra.status} B=${rb.status}`);
  }
  for (const h of ['x-v3-backend', 'content-type']) {
    if ((ra.headers || {})[h] !== (rb.headers || {})[h]) {
      result.pass = false;
      result.issues.push(`响应头 ${h} 不同 A=${ra.headers && ra.headers[h]} B=${rb.headers && rb.headers[h]}`);
    }
  }
  if (Boolean(ra.headers && ra.headers['x-request-id']) !== Boolean(rb.headers && rb.headers['x-request-id'])) {
    result.pass = false;
    result.issues.push('X-Request-Id 存在性不同');
  }
  if (ra.json !== undefined || rb.json !== undefined) {
    if (ra.json === undefined || rb.json === undefined) {
      result.pass = false;
      result.issues.push(`A/B 一个返回 JSON 一个不是 A.json=${ra.json !== undefined} B.json=${rb.json !== undefined}`);
    } else {
      if (ra.json.code !== rb.json.code) {
        result.pass = false;
        result.issues.push(`信封 code 不同 A=${ra.json.code} B=${rb.json.code}`);
      }
      if (ra.json.message !== rb.json.message) {
        result.pass = false;
        result.issues.push(`信封 message 不同 A=${JSON.stringify(ra.json.message)} B=${JSON.stringify(rb.json.message)}`);
      }
      const sa = JSON.stringify(shapeOf(ra.json));
      const sb = JSON.stringify(shapeOf(rb.json));
      if (sa !== sb) {
        result.pass = false;
        result.issues.push('JSON 结构不同（键/类型/数组长度）');
        result.shapeDiff = diffValues(JSON.parse(sa), JSON.parse(sb), 'shape', [], 15);
      }
      const dynamic = DYNAMIC_ENDPOINTS.has(keyOf(`${method} ${endpoint}`));
      const na = normalize(ra.json);
      const nb = normalize(rb.json);
      const vdiffs = diffValues(na, nb, '$', [], 40);
      result.valueDiffs = vdiffs;
      result.dynamic = dynamic;
      if (!dynamic && vdiffs.length) {
        result.pass = false;
        result.issues.push(`字段值不同（非动态端点，${vdiffs.length} 处）`);
      }
      result.code = ra.json.code;
      result.message = ra.json.message;
    }
  } else {
    if (ra.text !== rb.text) {
      result.valueDiffs = [{ path: '$text', a: preview(ra.text), b: preview(rb.text) }];
    }
  }
  return result;
}

(async () => {
  const token = await getToken();
  if (!token) {
    console.error('找不到 super_admin auth_token，无法测试鉴权端点');
    process.exit(2);
  }
  const results = [];
  const t0 = Date.now();

  for (const ep of ENDPOINTS) {
    const r = await compareOne(`GET ${ep}`, 'GET', ep, token);
    results.push(r);
    console.log(
      `${r.pass ? 'PASS' : 'FAIL'}  GET /${decodeURIComponent(ep)}  A=${r.a.status}/${r.a.ms}ms B=${r.b.status}/${r.b.ms}ms` +
        (r.issues.length ? `  issues=${r.issues.join(' | ')}` : '') +
        (r.dynamic && r.valueDiffs && r.valueDiffs.length ? `  (dynamic value diffs=${r.valueDiffs.length})` : ''),
    );
  }

  // 负向用例：未登录 / 坏 token / 404 信封 / ingest 未授权（不写库）
  const negatives = [];
  const negCases = [
    { label: 'GET monitor/overview 无 token', method: 'GET', ep: 'monitor/overview', tok: '' },
    { label: 'GET monitor/overview 坏 token', method: 'GET', ep: 'monitor/overview', tok: 'deadbeef' },
    {
      label: 'GET monitor/not-exist（带 token，404 信封）',
      method: 'GET',
      ep: 'monitor/not-exist',
      tok: token,
    },
    { label: 'POST monitor/ingest 无 token', method: 'POST', ep: 'monitor/ingest', tok: '', json: {} },
    { label: 'POST monitor/ingest 错 token', method: 'POST', ep: 'monitor/ingest', tok: '', headers: { 'x-ingest-token': 'wrong' }, json: {} },
  ];
  for (const c of negCases) {
    const r = await compareOne(c.label, c.method, c.ep, c.tok, { json: c.json, headers: c.headers });
    // label 是中文说明，endpoint 用于请求
    negatives.push(r);
    console.log(
      `${r.pass ? 'PASS' : 'FAIL'}  ${c.label}  A=${r.a.status} B=${r.b.status}` +
        (r.issues.length ? `  issues=${r.issues.join(' | ')}` : ''),
    );
  }

  const all = results.concat(negatives);
  const pass = all.filter((r) => r.pass).length;
  const fail = all.length - pass;
  const summary = {
    base_a: A,
    base_b: B,
    total: all.length,
    pass,
    fail,
    duration_ms: Date.now() - t0,
    results,
    negatives,
  };
  fs.writeFileSync(JSON_OUT, JSON.stringify(summary, null, 2));
  console.log('==============================');
  console.log(`MONITOR COMPARE: ${pass} PASS / ${fail} FAIL (total ${all.length})`);
  for (const r of all.filter((x) => !x.pass)) {
    console.log(`-- FAIL ${r.label}: ${r.issues.join(' | ')}`);
    if (r.shapeDiff) console.log('   shapeDiff:', JSON.stringify(r.shapeDiff.slice(0, 8)));
    if (r.valueDiffs && r.valueDiffs.length) console.log('   valueDiffs:', JSON.stringify(r.valueDiffs.slice(0, 8)));
  }
  console.log(`JSON: ${JSON_OUT}`);
  process.exit(fail ? 1 : 0);
})().catch((e) => {
  console.error(e);
  process.exit(2);
});
