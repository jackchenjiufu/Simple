import 'reflect-metadata';
import { NestFactory } from '@nestjs/core';
import { NestExpressApplication } from '@nestjs/platform-express';
import express from 'express';
import { MonitorAppModule } from './monitor-app.module';
import { loadEnv } from './config/env';
import { AllExceptionsFilter } from './common/all-exceptions.filter';
import { createValidationPipe } from './common/validation';
import { requestLogger } from './common/request-logger.middleware';
import { nestLogger } from './common/nest-logger';
import { logger } from './common/logger';
import { corsOriginCheck } from './common/cors';

loadEnv();

/**
 * 独立监控服务入口（doo-monitor）：
 * 只加载 MonitorModule，监听 127.0.0.1:3110，对外由 7070 nginx 的
 * `^~ /doo/server/api/v3/monitor/` 反代进来。路径/信封/字段与主服务完全一致。
 */
async function bootstrap() {
  const app = await NestFactory.create<NestExpressApplication>(MonitorAppModule, { logger: nestLogger });
  // 访问日志：与主服务同一套结构化日志（pino JSON 到 stdout）
  app.use(requestLogger);
  // Express 5 / body-parser 2：空 body 补 {}，保持与主服务一致的行为
  app.use((req: { body?: unknown }, _res: unknown, next: () => void) => {
    if (req.body === undefined) req.body = {};
    next();
  });
  app.setGlobalPrefix('api/v3');
  app.useGlobalFilters(new AllExceptionsFilter());
  app.useGlobalPipes(createValidationPipe());
  // 仅 monitor/ingest 需要大 body（盒子抓拍图 base64）：在全局 parser 之前单独放宽到 20mb。
  // 该 parser 读完请求流后，后面的全局 parser 会因流已结束而跳过，其余路由仍受 1mb 限制。
  app.use('/api/v3/monitor/ingest', express.json({ limit: '20mb' }));
  app.useBodyParser('json', { limit: '1mb' });
  // 显式保留 urlencoded 1mb（Nest 默认仅 100kb）
  app.useBodyParser('urlencoded', { limit: '1mb', extended: true });
  // CORS 白名单（与主服务同一套逻辑）
  app.enableCors({ origin: corsOriginCheck });
  app.enableShutdownHooks();
  app.use((req: unknown, res: { setHeader: (k: string, v: string) => void }, next: () => void) => {
    res.setHeader('X-V3-Backend', 'node');
    next();
  });
  const port = parseInt(process.env.PORT || '3110', 10);
  await app.listen(port, '127.0.0.1');
  logger.info(
    { host: '127.0.0.1', port, prefix: '/api/v3', service: 'doo-monitor' },
    `[doo-monitor] listening on 127.0.0.1:${port} (prefix /api/v3)`,
  );
}
bootstrap().catch((err) => {
  logger.fatal({ err }, '[doo-monitor] bootstrap failed');
  process.exit(1);
});
