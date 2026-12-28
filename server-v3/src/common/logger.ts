/**
 * 结构化日志（pino）：一行一个 JSON 写 stdout，由 systemd journal 统一采集。
 * - 级别由环境变量 LOG_LEVEL 控制（默认 info，非法值回退 info）
 * - 只按白名单记录字段，绝不整体记录 request body / headers（抓拍 base64 不会落日志）
 * - 脱敏兜底：pino redact 路径 + formatters.log 递归脱敏（敏感键 -> ***，超长字符串截断）
 */
import * as os from 'os';
import pino from 'pino';

export const REDACTED = '***';
const MAX_STRING = 4000;

const LEVELS = new Set(['fatal', 'error', 'warn', 'info', 'debug', 'trace', 'silent']);

function resolveLevel(): string {
  const raw = (process.env.LOG_LEVEL || '').trim().toLowerCase();
  return raw && LEVELS.has(raw) ? raw : 'info';
}

/** 敏感键名（递归兜底）：authorization / cookie / token / password / passwd / secret / api_key / 密码 等 */
const SENSITIVE_KEY_RE =
  /authorization|cookie|token|passw|pwd|secret|api[_-]?key|apikey|feishu|ai[_-]?key|private[_-]?key|credential|password|密码|session|signature|^sign$|^key$/i;

function truncate(s: string): string {
  return s.length > MAX_STRING ? `${s.slice(0, MAX_STRING)}...[truncated ${s.length} chars]` : s;
}

/**
 * 递归脱敏任意日志对象：
 * - 键名命中敏感模式 -> ***（含嵌套对象/数组）
 * - 超长字符串截断（防 base64 抓拍图把日志打爆）
 * - 处理循环引用与异常对象（保留 message/stack）
 */
export function sanitizeValue(value: unknown, depth = 0, seen = new WeakSet<object>()): unknown {
  if (value === null || value === undefined) return value;
  if (typeof value === 'string') return truncate(value);
  if (typeof value !== 'object') return value;
  if (value instanceof Date) return value;
  if (value instanceof Error) {
    return {
      type: value.name,
      message: truncate(value.message || ''),
      ...(value.stack ? { stack: truncate(value.stack) } : {}),
    };
  }
  if (depth > 6) return '[Object]';
  if (seen.has(value as object)) return '[Circular]';
  seen.add(value as object);
  if (Array.isArray(value)) return value.slice(0, 100).map((v) => sanitizeValue(v, depth + 1, seen));
  const out: Record<string, unknown> = {};
  for (const [k, v] of Object.entries(value as Record<string, unknown>)) {
    out[k] = SENSITIVE_KEY_RE.test(k) ? REDACTED : sanitizeValue(v, depth + 1, seen);
  }
  return out;
}

/** 兜底脱敏路径：本服务不记录 headers/body，这里防未来误加字段 */
export const LOG_REDACT_PATHS: string[] = [
  // 请求/响应头
  'req.headers.authorization',
  'req.headers.cookie',
  'req.headers["x-admin-token"]',
  'req.headers["x-auth-token"]',
  'req.headers["x-api-key"]',
  'res.headers["set-cookie"]',
  'headers.authorization',
  'headers.cookie',
  'headers["set-cookie"]',
  'authorization',
  'cookie',
  'set-cookie',
  // 凭据类字段（顶层 + 一层/两层嵌套）
  'password',
  'passwd',
  'pwd',
  'password_hash',
  'newPassword',
  'oldPassword',
  'token',
  'auth_token',
  'admin_token',
  'access_token',
  'accessToken',
  'refresh_token',
  'refreshToken',
  'secret',
  'api_key',
  'apiKey',
  'glm_api_key',
  'deepseek_api_key',
  'feishu_app_secret',
  '密码',
  '*.authorization',
  '*.cookie',
  '*.password',
  '*.passwd',
  '*.pwd',
  '*.password_hash',
  '*.token',
  '*.auth_token',
  '*.admin_token',
  '*.access_token',
  '*.accessToken',
  '*.refresh_token',
  '*.refreshToken',
  '*.secret',
  '*.api_key',
  '*.apiKey',
  '*.glm_api_key',
  '*.密码',
  '*.*.password',
  '*.*.token',
  '*.*.refreshToken',
  '*.*.auth_token',
  '*.*.admin_token',
  '*.*.secret',
  '*.*.api_key',
  '*.*.apiKey',
  '*.*.密码',
];

export const logger = pino(
  {
    level: resolveLevel(),
    base: {
      app: process.env.LOG_APP || 'doo-node-v3',
      service: process.env.LOG_SERVICE || 'doo-node-v3-api',
      pid: process.pid,
      hostname: os.hostname(),
    },
    timestamp: pino.stdTimeFunctions.isoTime,
    formatters: {
      level: (label: string) => ({ level: label }),
      // 递归脱敏兜底：键名敏感 -> ***；长字符串截断
      log: (object: Record<string, unknown>) => sanitizeValue(object) as Record<string, unknown>,
    },
    redact: { paths: LOG_REDACT_PATHS, censor: REDACTED },
    serializers: { err: pino.stdSerializers.err },
  },
  // sync 写 fd 1：每条日志落盘顺序确定，SIGTERM 退出不丢最后的日志行
  pino.destination({ dest: 1, sync: true, minLength: 0 }),
);

/** 去掉控制字符（防日志注入：换行会把一条 JSON 拆成两行） */
export function sanitizeText(input: unknown, maxLen = 512): string {
  if (input === undefined || input === null) return '';
  const s = String(input).replace(/[\u0000-\u001f\u007f]/g, '');
  return s.length > maxLen ? `${s.slice(0, maxLen)}...` : s;
}

/** 只保留 pathname，丢弃 query（敏感参数不外泄） */
export function sanitizePath(rawUrl?: string): string {
  if (!rawUrl) return '/';
  const q = rawUrl.indexOf('?');
  const pathname = q === -1 ? rawUrl : rawUrl.slice(0, q);
  return sanitizeText(pathname, 512) || '/';
}

const SENSITIVE_QUERY_KEYS =
  /token|passw|pwd|secret|api[_-]?key|apikey|key|cookie|auth|sign|密码|session|credential/i;

/** query 脱敏后返回（敏感参数值替换为 ***），无 query 返回 undefined */
export function sanitizeQuery(rawUrl?: string): string | undefined {
  if (!rawUrl) return undefined;
  const q = rawUrl.indexOf('?');
  if (q === -1) return undefined;
  const qs = rawUrl.slice(q + 1);
  if (!qs) return undefined;
  const masked = qs
    .split('&')
    .filter(Boolean)
    .map((pair) => {
      const eq = pair.indexOf('=');
      if (eq === -1) return pair;
      const rawKey = pair.slice(0, eq);
      let key = rawKey;
      try {
        key = decodeURIComponent(rawKey);
      } catch {
        // 非法转义保留原样
      }
      return SENSITIVE_QUERY_KEYS.test(key) ? `${rawKey}=${REDACTED}` : pair;
    })
    .join('&');
  return sanitizeText(masked, 512) || undefined;
}
