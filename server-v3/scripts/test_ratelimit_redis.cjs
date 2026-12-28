#!/usr/bin/env node
/**
 * 限流迁 Redis 验收脚本（只读/无副作用：登录用不存在的测试用户名；注册用非法邮箱在写库前被拒）。
 *
 * 用法：
 *   node scripts/test_ratelimit_redis.cjs --base http://127.0.0.1:3101/api/v3 \
 *     --redis-port 6379 --scenario normal
 *   node scripts/test_ratelimit_redis.cjs --base http://127.0.0.1:3101/api/v3 \
 *     --redis-port 6390 --scenario fallback [--assert-redis-down]
 *
 * normal   ：Redis 可用。验证 5 次登录失败后第 6 次 429 + Retry-After；Redis key 存在 + TTL 约等于窗口；
 *            20 次同 IP（变化 XFF 伪造）第 21 次 429；注册 IP 桶 10 次 400（非法邮箱不写库）第 11 次 429。
 * fallback ：Redis 已 kill 或不可用。验证 5 次失败仍 401（无 5xx），第 6 次由内存计数 429 + Retry-After；
 *            注册 IP 桶 10 次 400 后第 11 次 429；全程无 5xx。
 */
const crypto = require('crypto');
const fs = require('fs');
const { execFileSync } = require('child_process');
const { createRequire } = require('module');
const net = require('net');

function loadExistingUsernames(count) {
  const env = {};
  try {
    for (const raw of fs.readFileSync('/www/server/doo-node-v3/.env', 'utf8').split(/\r?\n/)) {
      const line = raw.trim();
      if (!line || line.startsWith('#') || !line.includes('=')) continue;
      const i = line.indexOf('=');
      env[line.slice(0, i).trim()] = line.slice(i + 1).trim();
    }
    const mysql = createRequire('/www/server/doo-node-v3-src/package.json')('mysql2/promise');
    return mysql
      .createConnection({
        host: env.DB_HOST || '127.0.0.1',
        port: parseInt(env.DB_PORT || '3306', 10),
        database: env.DB_NAME || 'doo-app',
        user: env.DB_USER || 'root',
        password: env.DB_PASS || '',
      })
      .then(async (conn) => {
        try {
          const [rows] = await conn.query(
            "SELECT username FROM users WHERE username IS NOT NULL AND username <> '' ORDER BY id ASC LIMIT 50",
          );
          const out = [];
          const seen = new Set();
          for (const r of rows) {
            const u = String(r.username);
            if (seen.has(u)) continue;
            seen.add(u);
            out.push(u);
            if (out.length >= count) break;
          }
          return out;
        } finally {
          await conn.end();
        }
      });
  } catch (e) {
    return Promise.reject(e);
  }
}

function arg(name, def) {
  const i = process.argv.indexOf(`--${name}`);
  if (i === -1) return def;
  const v = process.argv[i + 1];
  return v && !v.startsWith('--') ? v : true;
}

const BASE = String(arg('base', 'http://127.0.0.1:3101/api/v3')).replace(/\/+$/, '');
const REDIS_PORT = parseInt(String(arg('redis-port', '6379')), 10);
const SCENARIO = String(arg('scenario', 'normal'));
const ASSERT_DOWN = Boolean(arg('assert-redis-down', false));

let pass = 0;
let fail = 0;
function check(cond, label, detail = '') {
  if (cond) {
    pass += 1;
    console.log(`PASS  ${label}${detail ? '  ' + detail : ''}`);
  } else {
    fail += 1;
    console.log(`FAIL  ${label}${detail ? '  ' + detail : ''}`);
  }
}

async function post(path, body, headers = {}) {
  const ctl = new AbortController();
  const timer = setTimeout(() => ctl.abort(), 10000);
  const t0 = Date.now();
  try {
    const res = await fetch(`${BASE}/${path}`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', ...headers },
      body: JSON.stringify(body),
      signal: ctl.signal,
    });
    const text = await res.text();
    let json;
    try {
      json = JSON.parse(text);
    } catch {}
    return {
      status: res.status,
      ms: Date.now() - t0,
      retryAfter: res.headers.get('retry-after'),
      json,
      text: json === undefined ? text.slice(0, 200) : undefined,
    };
  } catch (e) {
    return { status: 0, ms: Date.now() - t0, error: String(e && e.message ? e.message : e) };
  } finally {
    clearTimeout(timer);
  }
}

async function login(username, password, headers) {
  return post('login', { username, password }, headers);
}

function redisCli(args) {
  return execFileSync('redis-cli', ['-h', '127.0.0.1', '-p', String(REDIS_PORT), ...args], {
    timeout: 3000,
  })
    .toString()
    .trim();
}

function redisKey(namespace, key) {
  const h = crypto.createHash('sha256').update(key).digest('hex').slice(0, 32);
  return `doo:rl:${namespace}:${h}`;
}

function probeTcp(port, timeoutMs = 300) {
  return new Promise((resolve) => {
    const s = net.connect({ host: '127.0.0.1', port });
    let done = false;
    const finish = (ok) => {
      if (done) return;
      done = true;
      s.destroy();
      resolve(ok);
    };
    const t = setTimeout(() => finish(false), timeoutMs);
    s.once('connect', () => {
      clearTimeout(t);
      finish(true);
    });
    s.once('error', () => {
      clearTimeout(t);
      finish(false);
    });
  });
}

function checkEnvelope(r, status, code, label) {
  const ok =
    r.status === status &&
    r.json &&
    r.json.code === code &&
    typeof r.json.message === 'string';
  const extra = `status=${r.status} code=${r.json && r.json.code} msg=${JSON.stringify(
    r.json && r.json.message,
  )} ${r.ms}ms`;
  check(ok, label, extra);
  if (r.status >= 500 || r.status === 0) {
    check(false, `${label} 不能 5xx/超时`, extra);
  }
}

function check429(r, label) {
  const ok =
    r.status === 429 &&
    r.json &&
    r.json.code === 429 &&
    r.json.message === '操作过于频繁，请稍后再试' &&
    r.retryAfter !== null &&
    /^\d+$/.test(r.retryAfter) &&
    Number(r.retryAfter) >= 1;
  check(ok, label, `status=${r.status} code=${r.json && r.json.code} Retry-After=${r.retryAfter}`);
}

async function testAccountBucket(suffix) {
  const username = `rl_acct_${suffix}`;
  const ip = `203.0.113.${Math.floor(Math.random() * 200) + 1}`;
  for (let i = 0; i < 5; i++) {
    const r = await login(username, 'wrong-password', {
      'x-real-ip': ip,
      'x-forwarded-for': `1.2.3.${i + 1}, 10.0.0.1`, // 伪造变化 XFF，账号桶仍应统一计
    });
    checkEnvelope(r, 401, 401, `账号桶 登录失败#${i + 1} → 401 信封`);
  }
  const blocked = await login(username, 'wrong-password', {
    'x-real-ip': ip,
    'x-forwarded-for': '1.2.3.99, 10.0.0.99',
  });
  check429(blocked, '账号桶 第 6 次 → 429 + Retry-After');
  return { username, key: redisKey('login_account', username.trim().toLowerCase()) };
}

async function testLoginIpBucket(suffix) {
  const ip = `198.51.100.${Math.floor(Math.random() * 200) + 1}`;
  for (let i = 0; i < 20; i++) {
    const r = await login(`rl_ip_${suffix}_${i}`, 'wrong-password', {
      'x-real-ip': ip,
      'x-forwarded-for': `9.9.9.${i + 1}`, // XFF 变，X-Real-IP 不变 → 同一 IP 桶
    });
    checkEnvelope(r, 401, 401, `IP 桶 登录失败#${i + 1} → 401`);
  }
  const blocked = await login(`rl_ip_${suffix}_21`, 'wrong-password', {
    'x-real-ip': ip,
    'x-forwarded-for': '8.8.8.8, 9.9.9.99',
  });
  check429(blocked, 'IP 桶 第 21 次（伪造 XFF）→ 429 + Retry-After');
}

async function testRegisterIpBucket(suffix, labelPrefix) {
  // 注册接口的 DTO 会先拦非法邮箱（服务内 hit 不执行），所以这里用「已存在的用户名 + 合法邮箱」：
  // service 会先计 IP 桶再查库返回 400「用户名已存在」（不写库）；每次换不同用户名避免账号桶(5 次)先触发。
  const usernames = await loadExistingUsernames(10);
  if (usernames.length < 10) throw new Error('DB 里可用用户名不足 10 个，无法安全测试注册 IP 桶');
  const ip = `192.0.2.${Math.floor(Math.random() * 200) + 1}`;
  for (let i = 0; i < 10; i++) {
    const r = await post(
      'register',
      { username: usernames[i], password: 'Test123456', email: 'probe@example.com' },
      { 'x-real-ip': ip },
    );
    checkEnvelope(r, 400, 400, `${labelPrefix} 已存在用户名#${i + 1} → 400（未写库）`);
  }
  const blocked = await post(
    'register',
    { username: usernames[0], password: 'Test123456', email: 'probe@example.com' },
    { 'x-real-ip': ip },
  );
  check429(blocked, `${labelPrefix} 第 11 次 → 429 + Retry-After`);
  return redisKey('register_ip', ip);
}

(async () => {
  console.log(`== 限流 Redis 验收 scenario=${SCENARIO} base=${BASE} redis_port=${REDIS_PORT} ==`);
  const suffix = `${Date.now().toString(36)}${Math.floor(Math.random() * 1000)}`;

  if (ASSERT_DOWN) {
    const up = await probeTcp(REDIS_PORT);
    check(!up, `Redis 127.0.0.1:${REDIS_PORT} 已停止（预期连不上）`, `reachable=${up}`);
  }

  if (SCENARIO === 'normal') {
    const acct = await testAccountBucket(suffix);
    const exists = redisCli(['EXISTS', acct.key]);
    const ttl = Number(redisCli(['TTL', acct.key]));
    check(exists === '1', 'Redis 账号桶 key 存在', `${acct.key.slice(0, 24)}… exists=${exists}`);
    check(ttl > 1 && ttl <= 900, 'Redis 账号桶 key TTL 在窗口内（≈900s）', `ttl=${ttl}`);
    await testLoginIpBucket(suffix);
    const regKey = await testRegisterIpBucket(suffix, '注册 IP 桶');
    const regExists = redisCli(['EXISTS', regKey]);
    const regTtl = Number(redisCli(['TTL', regKey]));
    check(regExists === '1', 'Redis 注册 IP 桶 key 存在', `exists=${regExists}`);
    check(regTtl > 1 && regTtl <= 3600, 'Redis 注册 IP 桶 key TTL 在窗口内（≈3600s）', `ttl=${regTtl}`);
  } else if (SCENARIO === 'fallback') {
    const username = `rl_fb_${suffix}`;
    const ip = `203.0.113.${Math.floor(Math.random() * 200) + 1}`;
    for (let i = 0; i < 5; i++) {
      const r = await login(username, 'wrong-password', {
        'x-real-ip': ip,
        'x-forwarded-for': `1.2.3.${i + 1}`,
      });
      checkEnvelope(r, 401, 401, `回退 登录失败#${i + 1} → 401（不 5xx）`);
    }
    const blocked = await login(username, 'wrong-password', { 'x-real-ip': ip });
    check429(blocked, '回退 第 6 次 → 内存计数 429 + Retry-After');
    await testRegisterIpBucket(suffix, '回退 注册 IP 桶');
  } else {
    console.error(`未知 scenario: ${SCENARIO}`);
    process.exit(2);
  }

  console.log('==============================');
  console.log(`RATE LIMIT REDIS: ${pass} PASS / ${fail} FAIL`);
  process.exit(fail ? 1 : 0);
})().catch((e) => {
  console.error(e);
  process.exit(2);
});
