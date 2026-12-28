/**
 * 固定窗口限流器（Redis 优先 + 内存回退）：用于登录/注册防暴力破解。
 *
 * 设计：
 * - Redis（139 本机 127.0.0.1:6379，可用 REDIS_HOST/REDIS_PORT 覆盖，不对外暴露）：
 *   - hit：Lua 原子执行 INCR +（首次）EXPIRE <窗口秒数>，窗口秒数与原来完全一致；
 *   - isBlocked：GET 计数 >= limit 时用 TTL 算剩余等待秒数（异常无 TTL 时补 EXPIRE 一个窗口）；
 *   - reset：DEL。
 *   - key 含 sha256（不把用户名/IP 原文写进 Redis key）：doo:rl:<namespace>:<sha256[:32]>。
 * - 内存回退：Redis 不可用/超时（每条命令 200ms 上限）时立刻回退原进程内 Map 固定窗口计数，
 *   不拦请求、不返回 5xx；warn 日志限流（首次立即记，30s 内不重复刷屏），恢复后记 info。
 *   Redis 故障期间用 1s 熔断跳过 Redis，避免每个请求都等超时。
 * - 不记录用户名/密码/IP 原文到日志（只记 limiter 名称、op、错误原因、retryAfterSec）。
 */
import { createHash } from 'crypto';
import { logger } from './logger';
import { RedisLite } from './redis-lite';

/** 桶上限：超过就触发一次全表 sweep */
const MAX_BUCKETS = 5000;
/** 例行 sweep 最小间隔（毫秒） */
const SWEEP_INTERVAL_MS = 60 * 1000;
/** Redis 命令超时（毫秒）：超时即回退内存，不阻塞请求 */
const REDIS_TIMEOUT_MS = 200;
/** Redis 失败后的短路时间（毫秒）：期间直接用内存计数，不再尝试连接 */
const REDIS_BREAKER_MS = 1000;
/** Redis 回退 warn 的最小间隔（毫秒） */
const REDIS_WARN_INTERVAL_MS = 30 * 1000;

/** 登录按账号：15 分钟内 5 次「用户名或密码错误」→ 429 */
export const LOGIN_ACCOUNT_MAX_FAILS = 5;
export const LOGIN_ACCOUNT_WINDOW_MS = 15 * 60 * 1000;
/** 登录按 IP：15 分钟内 20 次「用户名或密码错误」→ 429（阈值放宽，避免 NAT/办公网内正常用户互相误伤） */
export const LOGIN_IP_MAX_FAILS = 20;
export const LOGIN_IP_WINDOW_MS = 15 * 60 * 1000;
/** 注册按账号：1 小时内 5 次失败（如「用户名已存在」）→ 429 */
export const REGISTER_ACCOUNT_MAX_FAILS = 5;
export const REGISTER_ACCOUNT_WINDOW_MS = 60 * 60 * 1000;
/** 注册按 IP：1 小时内 10 次注册请求（成功或失败都算）→ 429 */
export const REGISTER_IP_MAX_REQUESTS = 10;
export const REGISTER_IP_WINDOW_MS = 60 * 60 * 1000;

/** 429 统一提示文案 */
export const RATE_LIMIT_MESSAGE = '操作过于频繁，请稍后再试';

/** hit：INCR 首次设置过期时间（固定窗口，原子执行） */
const SCRIPT_HIT = [
  "local c = redis.call('INCR', KEYS[1])",
  "if c == 1 then redis.call('EXPIRE', KEYS[1], ARGV[1]) end",
  'return c',
].join('\n');

/** isBlocked：计数达到上限返回剩余 TTL 秒，否则 0；缺 TTL 的异常键补一个窗口避免永久封禁 */
const SCRIPT_BLOCKED = [
  "local c = tonumber(redis.call('GET', KEYS[1]) or '0')",
  'if c < tonumber(ARGV[1]) then return 0 end',
  "local ttl = redis.call('TTL', KEYS[1])",
  'if ttl < 1 then',
  "  redis.call('EXPIRE', KEYS[1], ARGV[2])",
  '  ttl = tonumber(ARGV[2])',
  'end',
  'return ttl',
].join('\n');

const redis = new RedisLite({
  host: (process.env.REDIS_HOST || '127.0.0.1').trim() || '127.0.0.1',
  port: parseInt(process.env.REDIS_PORT || '6379', 10) || 6379,
});

let redisDownUntil = 0;
let redisFailing = false;
let redisLastWarnAt = 0;
let redisFailCount = 0;

function redisUsable(): boolean {
  return Date.now() >= redisDownUntil;
}

function noteRedisFail(limiter: string, op: string, err: unknown): void {
  redisDownUntil = Date.now() + REDIS_BREAKER_MS;
  redisFailCount += 1;
  const message = err instanceof Error ? err.message : String(err);
  const now = Date.now();
  if (!redisFailing || now - redisLastWarnAt >= REDIS_WARN_INTERVAL_MS) {
    redisLastWarnAt = now;
    logger.warn(
      { limiter, op, err: message, fallback: 'memory', failures: redisFailCount },
      '[rate-limit] redis 不可用，回退内存计数',
    );
  }
  redisFailing = true;
}

function noteRedisOk(limiter: string, op: string): void {
  if (!redisFailing) return;
  redisFailing = false;
  redisFailCount = 0;
  logger.info({ limiter, op }, '[rate-limit] redis 已恢复');
}

function redisKey(namespace: string, key: string): string {
  const h = createHash('sha256').update(key).digest('hex').slice(0, 32);
  return `doo:rl:${namespace}:${h}`;
}

interface Bucket {
  count: number;
  resetAt: number;
}

/** 固定窗口计数器：Redis 计数优先，失败/超时回退进程内内存计数 */
export class FixedWindowLimiter {
  private readonly buckets = new Map<string, Bucket>();
  private lastSweep = Date.now();
  private readonly windowSec: number;

  constructor(
    private readonly limit: number,
    private readonly windowMs: number,
    private readonly maxBuckets: number = MAX_BUCKETS,
    private readonly namespace: string = 'default',
  ) {
    this.windowSec = Math.max(1, Math.ceil(windowMs / 1000));
  }

  /** 已超限时返回剩余等待秒数（整数，>=1）；未超限返回 0 */
  async isBlocked(key: string, now: number = Date.now()): Promise<number> {
    if (!key) return 0;
    if (redisUsable()) {
      try {
        const r = await redis.command(
          ['EVAL', SCRIPT_BLOCKED, 1, redisKey(this.namespace, key), this.limit, this.windowSec],
          REDIS_TIMEOUT_MS,
        );
        noteRedisOk(this.namespace, 'isBlocked');
        const wait = Number(r) || 0;
        if (wait <= 0) return 0;
        return Math.max(1, Math.min(Math.ceil(wait), this.windowSec));
      } catch (e) {
        noteRedisFail(this.namespace, 'isBlocked', e);
      }
    }
    return this.isBlockedMemory(key, now);
  }

  /** 记一次（失败或请求），窗口过期则从 1 重新开始 */
  async hit(key: string, now: number = Date.now()): Promise<void> {
    if (!key) return;
    if (redisUsable()) {
      try {
        await redis.command(
          ['EVAL', SCRIPT_HIT, 1, redisKey(this.namespace, key), this.windowSec],
          REDIS_TIMEOUT_MS,
        );
        noteRedisOk(this.namespace, 'hit');
        return;
      } catch (e) {
        noteRedisFail(this.namespace, 'hit', e);
      }
    }
    this.hitMemory(key, now);
  }

  /** 清除某个 key 的计数（如登录成功清该账号失败数） */
  async reset(key: string): Promise<void> {
    if (!key) return;
    this.resetMemory(key);
    if (!redisUsable()) return;
    try {
      await redis.command(['DEL', redisKey(this.namespace, key)], REDIS_TIMEOUT_MS);
      noteRedisOk(this.namespace, 'reset');
    } catch (e) {
      noteRedisFail(this.namespace, 'reset', e);
    }
  }

  /** 当前内存桶数量（仅诊断/测试用） */
  size(): number {
    return this.buckets.size;
  }

  // ---------------- 内存回退 ----------------

  private isBlockedMemory(key: string, now: number): number {
    const b = this.buckets.get(key);
    if (!b) return 0;
    if (b.resetAt <= now) {
      this.buckets.delete(key);
      return 0;
    }
    if (b.count < this.limit) return 0;
    return Math.max(1, Math.ceil((b.resetAt - now) / 1000));
  }

  private hitMemory(key: string, now: number): void {
    this.maybeSweep(now);
    const b = this.buckets.get(key);
    if (!b || b.resetAt <= now) {
      this.buckets.set(key, { count: 1, resetAt: now + this.windowMs });
      return;
    }
    b.count += 1;
  }

  private resetMemory(key: string): void {
    this.buckets.delete(key);
  }

  /** 过期清理：map 过大或距上次 sweep 超过 60s 时清理所有过期桶 */
  private maybeSweep(now: number): void {
    if (this.buckets.size < this.maxBuckets && now - this.lastSweep < SWEEP_INTERVAL_MS) return;
    this.lastSweep = now;
    for (const [k, b] of this.buckets) {
      if (b.resetAt <= now) this.buckets.delete(k);
    }
  }
}

/**
 * 取客户端 IP：优先 x-real-ip（nginx 用 $remote_addr 设置，客户端不可伪造）；
 * 没有 x-real-ip 时取 x-forwarded-for 的最后一段（由最近的代理追加，同样不可伪造）；
 * 都没有返回 'unknown'。
 */
export function clientIp(headers: Record<string, string | string[] | undefined> | undefined): string {
  const pick = (v: string | string[] | undefined): string => {
    const raw = Array.isArray(v) ? v[0] : v;
    return typeof raw === 'string' ? raw.trim() : '';
  };
  const real = pick(headers?.['x-real-ip']);
  if (real) return real;
  const xff = pick(headers?.['x-forwarded-for']);
  if (xff) {
    const parts = xff.split(',').map((s) => s.trim()).filter((s) => s.length > 0);
    const last = parts[parts.length - 1];
    if (last) return last;
  }
  return 'unknown';
}

/** 四个限流桶（进程级单例） */
export const loginAccountLimiter = new FixedWindowLimiter(
  LOGIN_ACCOUNT_MAX_FAILS,
  LOGIN_ACCOUNT_WINDOW_MS,
  MAX_BUCKETS,
  'login_account',
);
export const loginIpLimiter = new FixedWindowLimiter(
  LOGIN_IP_MAX_FAILS,
  LOGIN_IP_WINDOW_MS,
  MAX_BUCKETS,
  'login_ip',
);
export const registerAccountLimiter = new FixedWindowLimiter(
  REGISTER_ACCOUNT_MAX_FAILS,
  REGISTER_ACCOUNT_WINDOW_MS,
  MAX_BUCKETS,
  'register_account',
);
export const registerIpLimiter = new FixedWindowLimiter(
  REGISTER_IP_MAX_REQUESTS,
  REGISTER_IP_WINDOW_MS,
  MAX_BUCKETS,
  'register_ip',
);

/** 账号维度限流 key：username trim 后小写（大小写不同的同一账号共用一个桶） */
export function accountKey(username: string): string {
  return username.trim().toLowerCase();
}
