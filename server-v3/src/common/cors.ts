/**
 * CORS 来源校验（审计 7）：
 * - 原生 App / 服务端调用 / curl 不带 Origin：放行（不受浏览器同源策略约束，也不需要 CORS 头）
 * - 浏览器来源：必须命中白名单（CORS_ORIGINS 或默认列表）或 *.simpleboat.cc 子域
 * - 其它来源：拒绝（不回 Access-Control-Allow-Origin），并按 origin 限流 60s 记一条 warn
 * 不反射任意 Origin，credentials 不开启。
 */
import { logger } from './logger';

/** 默认浏览器白名单（可用环境变量 CORS_ORIGINS 逗号分隔覆盖） */
export const DEFAULT_CORS_ORIGINS: string[] = [
  'http://139.196.185.197:1010',
  'http://139.196.185.197:7070',
  'http://simpleboat.cc',
  'https://simpleboat.cc',
  'http://www.simpleboat.cc',
  'https://www.simpleboat.cc',
  'http://localhost:8080',
  'http://127.0.0.1:8080',
  'http://localhost:5173',
  'http://127.0.0.1:5173',
];

const WILDCARD_SUFFIX = '.simpleboat.cc';
const WARN_INTERVAL_MS = 60_000;
const MAX_TRACKED_ORIGINS = 1000;
const lastWarnAt = new Map<string, number>();

function normalize(origin: string): string {
  return origin.trim().replace(/\/+$/, '');
}

/** 读取白名单：env CORS_ORIGINS（逗号分隔）优先，未配置/为空则用默认列表 */
export function getCorsOrigins(): string[] {
  const raw = (process.env.CORS_ORIGINS || '').trim();
  if (!raw) return DEFAULT_CORS_ORIGINS.slice();
  const list = raw
    .split(',')
    .map(normalize)
    .filter(Boolean);
  return list.length ? list : DEFAULT_CORS_ORIGINS.slice();
}

function isAllowedOrigin(origin: string, origins: string[]): boolean {
  const normalized = normalize(origin);
  if (!normalized) return false;
  if (origins.includes(normalized)) return true;
  try {
    const url = new URL(normalized);
    if (url.protocol !== 'http:' && url.protocol !== 'https:') return false;
    const host = url.hostname.toLowerCase();
    // 仅放行 *.simpleboat.cc 子域（不含根域，根域走白名单精确匹配）
    return host.length > WILDCARD_SUFFIX.length && host.endsWith(WILDCARD_SUFFIX);
  } catch {
    return false;
  }
}

function warnRejectedOrigin(origin: string): void {
  const now = Date.now();
  const last = lastWarnAt.get(origin) ?? 0;
  if (now - last < WARN_INTERVAL_MS) return;
  if (lastWarnAt.size >= MAX_TRACKED_ORIGINS) lastWarnAt.clear();
  lastWarnAt.set(origin, now);
  logger.warn({ origin }, `[cors] 拒绝来源 origin=${origin}`);
}

/** 传给 enableCors({ origin: corsOriginCheck }) 的校验函数 */
export function corsOriginCheck(
  origin: string | undefined,
  callback: (err: Error | null, allow?: boolean) => void,
): void {
  // 无 Origin：原生 App（uni-app）/ 服务端 / curl，直接放行
  if (!origin) {
    callback(null, true);
    return;
  }
  if (isAllowedOrigin(origin, getCorsOrigins())) {
    callback(null, true);
    return;
  }
  warnRejectedOrigin(origin);
  callback(null, false);
}
