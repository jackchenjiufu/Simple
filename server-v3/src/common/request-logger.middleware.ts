/**
 * HTTP 访问日志中间件：每个请求一行 JSON（在响应结束时写）。
 * - reqId：优先取请求头 X-Request-ID（校验长度/字符集），否则 crypto.randomUUID()
 * - 响应头 X-Request-Id 回传 reqId，便于与上游/前端日志对齐
 * - 只记录 reqId/method/path/query(脱敏)/status/durationMs/ip，不记录 headers/body
 * - 慢请求（durationMs >= SLOW_REQUEST_MS，默认 1000）升级为 warn + msg=slow_request + slow:true
 * - 同时喂给进程内指标（src/common/metrics.ts），供 GET /api/v3/metrics 暴露
 */
import { randomUUID } from 'crypto';
import { NextFunction, Request, Response } from 'express';
import { logger, sanitizePath, sanitizeQuery, sanitizeText } from './logger';
import { decInFlight, incInFlight, observeRequest, slowRequestThresholdMs } from './metrics';

export const REQ_ID_HEADER = 'x-request-id';
/** 只接受 1~64 位字母数字与 . _ : - ，防止日志注入/超长头 */
const REQ_ID_RE = /^[A-Za-z0-9._:-]{1,64}$/;

export function resolveReqId(header: string | string[] | undefined): string {
  const raw = Array.isArray(header) ? header[0] : header;
  if (typeof raw === 'string') {
    const v = raw.trim();
    if (REQ_ID_RE.test(v)) return v;
  }
  return randomUUID();
}

function resolveIp(req: Request): string {
  const firstOf = (v: string | string[] | undefined): string => {
    const raw = Array.isArray(v) ? v[0] : v;
    return typeof raw === 'string' ? raw.trim() : '';
  };
  // 与 rate-limit.clientIp 同口径：x-real-ip（nginx $remote_addr，不可伪造）优先，
  // 否则取 x-forwarded-for 最后一段（代理追加），再回退 Express/套接字地址。
  const real = firstOf(req.headers['x-real-ip']);
  let ip = real;
  if (!ip) {
    const xff = req.headers['x-forwarded-for'];
    const raw = Array.isArray(xff) ? xff[0] : typeof xff === 'string' ? xff : undefined;
    if (raw) {
      const parts = raw.split(',').map((s) => s.trim()).filter((s) => s.length > 0);
      ip = parts[parts.length - 1] || '';
    }
  }
  if (!ip) ip = req.ip || req.socket?.remoteAddress || '';
  return sanitizeText(ip, 64) || '-';
}

export function requestLogger(req: Request, res: Response, next: NextFunction): void {
  const startedAt = process.hrtime.bigint();
  const reqId = resolveReqId(req.headers[REQ_ID_HEADER]);
  const reqWithId = req as Request & { reqId?: string };
  reqWithId.reqId = reqId;
  res.setHeader('X-Request-Id', reqId);
  incInFlight();

  const method = req.method;
  const originalUrl = req.originalUrl || req.url || '';
  const path = sanitizePath(originalUrl);
  const query = sanitizeQuery(originalUrl);
  const ip = resolveIp(req);

  let logged = false;
  const write = (aborted: boolean): void => {
    if (logged) return;
    logged = true;
    const durationMs = Math.round(Number(process.hrtime.bigint() - startedAt) / 1e3) / 1e3;
    const status = res.statusCode;
    const thresholdMs = slowRequestThresholdMs();
    const slow = !aborted && durationMs >= thresholdMs;
    observeRequest(method, status, durationMs, slow);
    decInFlight();
    const entry = {
      reqId,
      method,
      path,
      ...(query ? { query } : {}),
      status,
      durationMs,
      ip,
      ...(slow ? { slow: true, slowThresholdMs: thresholdMs } : {}),
      ...(aborted ? { aborted: true } : {}),
    };
    if (status >= 500) logger.error(entry, 'http_request');
    else if (slow) logger.warn(entry, 'slow_request');
    else if (status >= 400) logger.warn(entry, 'http_request');
    else logger.info(entry, 'http_request');
  };

  res.on('finish', () => write(false));
  res.on('close', () => {
    if (!res.writableEnded) write(true);
  });
  next();
}
