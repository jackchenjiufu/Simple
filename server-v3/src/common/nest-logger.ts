/**
 * Nest 内置 Logger 适配器：把 Nest 框架日志（启动/路由映射/模块日志）也统一成 pino JSON 一行一条。
 * 通过 NestFactory.create(AppModule, { logger: nestLogger }) 注入。
 */
import { LoggerService } from '@nestjs/common';
import { logger, sanitizeText } from './logger';

type Level = 'info' | 'warn' | 'error' | 'debug';

function splitParams(params: unknown[]): { context?: string; stack?: string } {
  const strings = params.filter((p): p is string => typeof p === 'string' && p.length > 0);
  // Nest 把 context 放在可选参数最后；error 时栈在 context 之前
  const context = strings.length ? strings[strings.length - 1] : undefined;
  const stack = strings.length > 1 ? strings[0] : undefined;
  return { context, stack };
}

function write(level: Level, message: unknown, params: unknown[]): void {
  const { context, stack } = splitParams(params);
  const fields: Record<string, unknown> = {};
  if (context) fields.context = sanitizeText(context, 64);
  if (stack && stack !== context) fields.stack = sanitizeText(stack, 4000);

  if (typeof message === 'string') {
    logger[level](fields, sanitizeText(message, 4000));
  } else if (message instanceof Error) {
    logger[level]({ ...fields, err: message }, sanitizeText(message.message || 'error', 4000));
  } else {
    logger[level]({ ...fields, detail: message }, 'log');
  }
}

export const nestLogger: LoggerService = {
  log: (message: unknown, ...params: unknown[]) => write('info', message, params),
  warn: (message: unknown, ...params: unknown[]) => write('warn', message, params),
  error: (message: unknown, ...params: unknown[]) => write('error', message, params),
  debug: (message: unknown, ...params: unknown[]) => write('debug', message, params),
  verbose: (message: unknown, ...params: unknown[]) => write('debug', message, params),
  fatal: (message: unknown, ...params: unknown[]) => write('error', message, params),
};
