import {
  ArgumentsHost,
  Catch,
  ExceptionFilter,
  HttpException,
  HttpStatus,
} from '@nestjs/common';
import { Request, Response } from 'express';
import { logger, sanitizePath, sanitizeQuery } from './logger';

/**
 * 全局异常过滤：把未捕获异常与框架异常统一成 V3 响应信封 { code, message }
 * Nest 默认输出 { statusCode, message, error }，客户端按 code 判断会漏掉。
 */
@Catch()
export class AllExceptionsFilter implements ExceptionFilter {
  catch(exception: unknown, host: ArgumentsHost): void {
    const ctx = host.switchToHttp();
    const res = ctx.getResponse<Response>();
    if (res.headersSent) return;

    let status: number = HttpStatus.INTERNAL_SERVER_ERROR;
    let message = '服务器内部错误';

    if (exception instanceof HttpException) {
      status = exception.getStatus();
      const body = exception.getResponse();
      if (typeof body === 'string') {
        message = body;
      } else if (body && typeof body === 'object') {
        const m = (body as { message?: unknown }).message;
        if (Array.isArray(m)) message = m.map(String).join('; ');
        else if (typeof m === 'string' && m) message = m;
        else message = exception.message;
      } else {
        message = exception.message;
      }
    } else if (
      exception &&
      typeof (exception as { status?: unknown }).status === 'number' &&
      (exception as { status: number }).status >= 400 &&
      (exception as { status: number }).status < 600
    ) {
      // body-parser JSON 解析失败等带 status 的非 HttpException
      status = (exception as { status: number }).status;
      const m = (exception as { message?: unknown }).message;
      message = typeof m === 'string' && m ? m : '请求格式错误';
    }

    if (status >= 500) {
      // 只记录结构化白名单字段（reqId/method/path/status/err/stack），不记 headers/body；
      // path 不带 query，query 单独脱敏，避免 token/password 等敏感参数落日志
      const req = res.req as (Request & { reqId?: string }) | undefined;
      const originalUrl = req?.originalUrl ?? req?.url ?? '';
      const query = sanitizeQuery(originalUrl);
      logger.error(
        {
          reqId: req?.reqId,
          method: req?.method ?? '',
          path: sanitizePath(originalUrl),
          ...(query ? { query } : {}),
          status,
          err: exception,
        },
        'unhandled_exception',
      );
    }

    res.status(status).json({ code: status, message });
  }
}
