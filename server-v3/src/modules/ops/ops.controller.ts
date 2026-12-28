import { Controller, Post, Get, Body, Query, Req, Res, Headers } from '@nestjs/common';
import { Request, Response } from 'express';
import { OpsService } from './ops.service';
import { HttpFail } from '../auth/auth.service';
import { metricsAuthorized, renderMetrics } from '../../common/metrics';

@Controller()
export class OpsController {
  constructor(private readonly ops: OpsService) {}

  @Post('announcements')
  async announcements(@Body() body: Record<string, unknown>, @Query('action') action: string | undefined, @Res() res: Response) {
    const a = body?.action ? String(body.action) : (action || '');
    return respond(res, await this.ops.announcements(a));
  }

  @Get('api_version')
  async apiVersion(@Res() res: Response) {
    return respond(res, await this.ops.apiVersion());
  }

  @Get('health')
  async health(@Res() res: Response) {
    const data = await this.ops.health();
    if (data.db !== 'up') return res.status(503).json({ code: 503, message: '服务降级', data });
    return res.json({ code: 200, message: 'ok', data });
  }

  /** GET /metrics —— Prometheus 文本指标；未配置 METRICS_TOKEN 或 token 不符一律 404（不暴露存在性） */
  @Get('metrics')
  metrics(
    @Headers('x-metrics-token') headerToken: string | undefined,
    @Query('token') queryToken: string | undefined,
    @Res() res: Response,
  ) {
    const provided = (headerToken || queryToken || '').trim();
    if (!metricsAuthorized(provided)) {
      return res.status(404).json({ code: 404, message: 'Not Found' });
    }
    res.setHeader('Content-Type', 'text/plain; version=0.0.4; charset=utf-8');
    return res.status(200).send(renderMetrics());
  }

  @Get('public_roles')
  async publicRoles(@Res() res: Response) {
    return respond(res, await this.ops.publicRoles());
  }

  @Post('check_update')
  async checkUpdatePost(@Body() body: Record<string, unknown>, @Query() query: Record<string, string | undefined>, @Req() req: Request, @Res() res: Response) {
    const host = (req.headers['host'] as string) || '';
    const ua = (req.headers['user-agent'] as string) || '';
    return respond(res, await this.ops.checkUpdate(body, query, host, ua));
  }

  @Get('check_update')
  async checkUpdateGet(@Query() query: Record<string, string | undefined>, @Req() req: Request, @Res() res: Response) {
    const host = (req.headers['host'] as string) || '';
    const ua = (req.headers['user-agent'] as string) || '';
    return respond(res, await this.ops.checkUpdate({}, query, host, ua));
  }
}

function respond(res: Response, result: unknown) {
  if (result instanceof HttpFail) {
    return res.status(result.httpStatus).json({ code: result.code, message: result.message });
  }
  return res.json(result);
}
