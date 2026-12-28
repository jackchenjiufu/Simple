import { Controller, Get, Res } from '@nestjs/common';
import { Response } from 'express';
import { db } from '../../config/db';

/** doo-monitor 存活探针（公开、无鉴权）；字段口径与主服务 /api/v3/health 一致，另带 service 标识 */
@Controller()
export class MonitorHealthController {
  @Get('health')
  async health(@Res() res: Response) {
    const t0 = Date.now();
    let dbOk = true;
    try {
      await db.query('SELECT 1');
    } catch {
      dbOk = false;
    }
    const mem = process.memoryUsage();
    const toMB = (n: number) => Math.round(n / 1024 / 1024);
    const data = {
      service: 'doo-monitor',
      status: dbOk ? 'up' : 'degraded',
      db: dbOk ? 'up' : 'down',
      dbLatencyMs: Date.now() - t0,
      uptimeSec: Math.round(process.uptime()),
      rssMB: toMB(mem.rss),
      ts: new Date().toISOString(),
      memory: {
        rssMB: toMB(mem.rss),
        heapUsedMB: toMB(mem.heapUsed),
        heapTotalMB: toMB(mem.heapTotal),
        externalMB: toMB(mem.external),
      },
    };
    if (!dbOk) return res.status(503).json({ code: 503, message: '服务降级', data });
    return res.json({ code: 200, message: 'ok', data });
  }
}
