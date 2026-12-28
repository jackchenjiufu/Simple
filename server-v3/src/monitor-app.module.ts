import { Module } from '@nestjs/common';
import { MonitorModule } from './modules/monitor/monitor.module';
import { MonitorHealthController } from './modules/monitor/monitor-health.controller';
import { ShutdownService } from './common/shutdown.service';

/**
 * doo-monitor 独立服务的根模块：
 * 只挂 MonitorModule（控制器 / 守卫 / 探活定时器都在里面）+ 一个 /health 探针。
 */
@Module({
  imports: [MonitorModule],
  controllers: [MonitorHealthController],
  providers: [ShutdownService],
})
export class MonitorAppModule {}
