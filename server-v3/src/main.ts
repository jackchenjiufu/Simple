import 'reflect-metadata';
import { NestFactory } from '@nestjs/core';
import { NestExpressApplication } from '@nestjs/platform-express';
import { AppModule } from './app.module';
import { loadEnv } from './config/env';
import { AllExceptionsFilter } from './common/all-exceptions.filter';
import { createValidationPipe } from './common/validation';
import { requestLogger } from './common/request-logger.middleware';
import { nestLogger } from './common/nest-logger';
import { logger } from './common/logger';
import { corsOriginCheck } from './common/cors';

loadEnv();

async function bootstrap() {
  const app = await NestFactory.create<NestExpressApplication>(AppModule, { logger: nestLogger });
  // 访问日志：每请求一行 JSON（早于路由注册，404/异常请求也能记录；reqId 由响应头 X-Request-Id 回传）
  app.use(requestLogger);
  // Express 5 / body-parser 2：请求未带 body 或 Content-Type 不匹配时 req.body 是 undefined（Express 4 是 {}）。
  // 这里补回 {} 保持既有行为，避免下游 body.xxx 取字段时 TypeError 变 500（如 POST /feedback 空 body）。
  app.use((req: { body?: unknown }, _res: unknown, next: () => void) => {
    if (req.body === undefined) req.body = {};
    next();
  });
  app.setGlobalPrefix('api/v3');
  // 全局异常过滤：与现有响应统一为 { code, message } 信封
  app.useGlobalFilters(new AllExceptionsFilter());
  // 全局参数校验：仅对 DTO 参数生效，失败经异常过滤统一为 { code, message }
  app.useGlobalPipes(createValidationPipe());
  // 全局 body 上限 1mb（审计 7，取证最大请求 612B）；monitor/ingest 的大 body 由 doo-monitor 单独放宽
  app.useBodyParser('json', { limit: '1mb' });
  // 显式保留 urlencoded 1mb（Nest 默认仅 100kb，避免表单接口被误伤）
  app.useBodyParser('urlencoded', { limit: '1mb', extended: true });
  // CORS 白名单（默认自有站点 + *.simpleboat.cc 子域；无 Origin 的原生 App/服务端调用不受影响）
  app.enableCors({ origin: corsOriginCheck });
  // 优雅停机：SIGTERM/SIGINT 时触发 OnApplicationShutdown（关闭数据库连接池）
  app.enableShutdownHooks();
  // 标识由 V3 Node 后端应答（用于架构切换的验证/审计）
  app.use((req: unknown, res: { setHeader: (k: string, v: string) => void }, next: () => void) => {
    res.setHeader('X-V3-Backend', 'node');
    next();
  });
  const port = parseInt(process.env.PORT || '3000', 10);
  await app.listen(port, '127.0.0.1');
  logger.info({ host: '127.0.0.1', port, prefix: '/api/v3' }, `[doo-node-v3] listening on 127.0.0.1:${port} (prefix /api/v3)`);
}
bootstrap().catch((err) => {
  logger.fatal({ err }, '[doo-node-v3] bootstrap failed');
  process.exit(1);
});
