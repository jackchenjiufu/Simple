import { Injectable, OnApplicationShutdown } from '@nestjs/common';
import { db } from '../config/db';
import { logger } from './logger';

/**
 * 优雅停机：收到 SIGTERM/SIGINT 后关闭 MySQL 连接池，
 * 避免 systemd stop/restart 时连接被硬切断（配合 main.ts 的 enableShutdownHooks）。
 */
@Injectable()
export class ShutdownService implements OnApplicationShutdown {
  async onApplicationShutdown(signal?: string): Promise<void> {
    logger.info({ signal: signal ?? 'unknown' }, '[doo-node-v3] shutting down, closing db pool');
    try {
      await db.end();
    } catch (e) {
      logger.error({ err: e }, '[doo-node-v3] db.end() failed during shutdown');
    }
  }
}
