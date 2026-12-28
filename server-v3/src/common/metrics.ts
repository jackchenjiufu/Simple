/**
 * 进程内轻量指标（零依赖，Prometheus 文本格式）：
 * - 只按 method + status 计数，不加 path/route 标签，避免扫描器 404 让标签基数失控
 * - requestLogger 在请求结束时调用 observeRequest；GET /api/v3/metrics 渲染（需 METRICS_TOKEN 才开放）
 */
import { timingSafeEqual } from 'crypto';

const METHODS = new Set(['GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'HEAD', 'OPTIONS']);
/** 延迟直方图桶（秒），与常见 Prometheus 默认桶对齐 */
const BUCKETS = [0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10];
export const DEFAULT_SLOW_REQUEST_MS = 1000;

const counters = new Map<string, number>();
const slowCounters = new Map<string, number>();
const histBuckets = new Map<string, number[]>();
const histCounts = new Map<string, number>();
const histSums = new Map<string, number>();
let inFlight = 0;

export function normalizeMethod(method: string): string {
  const m = (method || '').toUpperCase();
  return METHODS.has(m) ? m : 'OTHER';
}

function bump(map: Map<string, number>, key: string): void {
  map.set(key, (map.get(key) || 0) + 1);
}

export function incInFlight(): void {
  inFlight += 1;
}

export function decInFlight(): void {
  inFlight = Math.max(0, inFlight - 1);
}

export function observeRequest(methodRaw: string, status: number, durationMs: number, slow: boolean): void {
  const method = normalizeMethod(methodRaw);
  const statusLabel = String(Math.max(0, Math.trunc(status)));
  bump(counters, `${method}|${statusLabel}`);
  if (slow) bump(slowCounters, method);
  const sec = Math.max(0, durationMs) / 1000;
  let buckets = histBuckets.get(method);
  if (!buckets) {
    buckets = new Array<number>(BUCKETS.length).fill(0);
    histBuckets.set(method, buckets);
  }
  for (let i = 0; i < BUCKETS.length; i++) {
    if (sec <= BUCKETS[i]) buckets[i] += 1;
  }
  bump(histCounts, method);
  histSums.set(method, (histSums.get(method) || 0) + sec);
}

function escLabel(v: string): string {
  return v.replace(/\\/g, '\\\\').replace(/"/g, '\\"').replace(/\n/g, '\\n');
}

export function renderMetrics(): string {
  const out: string[] = [];

  out.push('# HELP doo_http_requests_total Total HTTP requests by method and status.');
  out.push('# TYPE doo_http_requests_total counter');
  for (const key of Array.from(counters.keys()).sort()) {
    const sep = key.indexOf('|');
    const method = key.slice(0, sep);
    const status = key.slice(sep + 1);
    out.push(`doo_http_requests_total{method="${escLabel(method)}",status="${escLabel(status)}"} ${counters.get(key)}`);
  }

  out.push('# HELP doo_http_request_duration_seconds HTTP request latency in seconds.');
  out.push('# TYPE doo_http_request_duration_seconds histogram');
  for (const method of Array.from(histBuckets.keys()).sort()) {
    const buckets = histBuckets.get(method) || [];
    const m = escLabel(method);
    for (let i = 0; i < BUCKETS.length; i++) {
      out.push(`doo_http_request_duration_seconds_bucket{method="${m}",le="${BUCKETS[i]}"} ${buckets[i] || 0}`);
    }
    out.push(`doo_http_request_duration_seconds_bucket{method="${m}",le="+Inf"} ${histCounts.get(method) || 0}`);
    out.push(`doo_http_request_duration_seconds_sum{method="${m}"} ${(histSums.get(method) || 0).toFixed(6)}`);
    out.push(`doo_http_request_duration_seconds_count{method="${m}"} ${histCounts.get(method) || 0}`);
  }

  out.push('# HELP doo_http_slow_requests_total HTTP requests exceeding slow threshold.');
  out.push('# TYPE doo_http_slow_requests_total counter');
  for (const method of Array.from(slowCounters.keys()).sort()) {
    out.push(`doo_http_slow_requests_total{method="${escLabel(method)}"} ${slowCounters.get(method)}`);
  }

  out.push('# HELP doo_http_requests_in_flight Current in-flight HTTP requests.');
  out.push('# TYPE doo_http_requests_in_flight gauge');
  out.push(`doo_http_requests_in_flight ${inFlight}`);

  out.push('# HELP doo_process_resident_memory_bytes Resident memory size in bytes.');
  out.push('# TYPE doo_process_resident_memory_bytes gauge');
  out.push(`doo_process_resident_memory_bytes ${process.memoryUsage().rss}`);

  out.push('# HELP doo_process_uptime_seconds Process uptime in seconds.');
  out.push('# TYPE doo_process_uptime_seconds gauge');
  out.push(`doo_process_uptime_seconds ${Math.round(process.uptime())}`);

  return `${out.join('\n')}\n`;
}

/** /metrics 访问控制：须在 .env/.env 环境配置 METRICS_TOKEN；X-Metrics-Token 头或 ?token= 匹配才放行 */
export function metricsAuthorized(provided: string | undefined): boolean {
  const expected = (process.env.METRICS_TOKEN || '').trim();
  if (!expected || !provided) return false;
  const a = Buffer.from(provided);
  const b = Buffer.from(expected);
  if (a.length !== b.length) return false;
  try {
    return timingSafeEqual(a, b);
  } catch {
    return false;
  }
}

/** 慢请求阈值（毫秒）：SLOW_REQUEST_MS 环境变量，默认 1000，非法值回退默认 */
export function slowRequestThresholdMs(): number {
  const raw = Number(process.env.SLOW_REQUEST_MS);
  return Number.isFinite(raw) && raw > 0 ? raw : DEFAULT_SLOW_REQUEST_MS;
}
