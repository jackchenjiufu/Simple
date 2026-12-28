import { Injectable, Logger, NotFoundException, BadRequestException } from '@nestjs/common';
import { execFile } from 'child_process';
import { mkdirSync, writeFileSync } from 'fs';
import { join } from 'path';
import { randomBytes } from 'crypto';
import { db } from '../../config/db';
import { httpCheck, tcpCheck } from './probe';

/**
 * 主机详情（网口 / 端口 / 日志）的取数方式：
 *  - local：Nest 就跑在这台机器上，直接 execFile
 *  - ssh  ：走 .32 反连到 139 的 3333 隧道（139:3333 -> 127.0.0.1:22 of .32）
 *  - none ：只反连了 HTTP 端口（盒子），拿不到 shell，只能探活
 */
const HOST_REMOTE: Record<string, { kind: 'local' | 'ssh'; port?: number; key?: string }> = {
  上海服务器: { kind: 'local' },
  本地服务器: { kind: 'ssh', port: 3333, key: '/root/.ssh/box_backup_ed25519' },
  // 盒子 H68k 把 22 反连到 139 的 0.0.0.0:2222（box-ssh-tunnel.service），
  // 所以从后端看就是本机 2222，同一把 box_backup 密钥
  盒子H68k: { kind: 'ssh', port: 2222, key: '/root/.ssh/box_backup_ed25519' },
};

/** 盒子 ssh 不通时的兜底：它把面板/取帧/导出器反连到 139，这些入口可以真探活 */
const BOX_TUNNELS: Array<{ port: number; name: string; note: string }> = [
  { port: 18095, name: 'BOX 管理面板', note: '网口 / IP / 电源控制' },
  { port: 18099, name: '摄像头监控', note: '取帧预览' },
  { port: 19101, name: 'node_exporter', note: 'Prometheus 指标源' },
];

/** 日志里的密钥类字段脱敏，避免把 token 甩到手机屏幕上 */
function redact(line: string): string {
  return line
    .replace(/((?<![a-z])token|password|passwd|secret|api[_-]?key|authorization)(\s*[:=]\s*)([^\s,;"']+)/gi, '$1$2***')
    .replace(/(Bearer\s+)[A-Za-z0-9._~+/=-]{12,}/gi, '$1***');
}

/** 虚拟网卡不展示：屏掉 lo / docker / veth / 网桥 */
const SKIP_DEV = /^(lo|docker|veth|br-|virbr|tap|tun|vnet)/i;


/** 告警图片落盘目录（nginx 直接对外，路径与 DOO 的 uploads 同源） */
const UPLOAD_DIR =
  process.env.HUB_UPLOAD_DIR || '/www/wwwroot/139.196.185.197_7070/doo/server/uploads/hub';
/** 对外可访问的图片路径前缀 */
const UPLOAD_WEB = process.env.HUB_UPLOAD_WEB || '/doo/server/uploads/hub';
const MAX_IMAGE_BYTES = 4 * 1024 * 1024;

const KINDS = new Set(['human', 'pending', 'other', 'unknown']);

/** 通道名归一：'NVR-鹅厂前' / '道路（192.168.2.190）' / '192.168.2.190' -> 短名 */
export function normalizeChannel(raw: unknown, camera: unknown): string {
  const pick = String(raw || camera || 'unknown').trim();
  const byIp: Record<string, string> = {
    '192.168.2.190': '道路',
    '192.168.2.7': '鹅厂前',
    '192.168.2.3': '鹅厂后',
  };
  if (byIp[pick]) return byIp[pick];
  const s = pick.replace(/^NVR-/, '').replace(/[（(].*?[）)]/g, '');
  return s.trim() || 'unknown';
}

/** base64 图片落盘，返回对外路径；失败返回 null（不影响告警入库） */
function saveImage(b64: string): string | null {
  try {
    const m = /^data:image\/[a-z]+;base64,/i.exec(b64);
    const raw = m ? b64.slice(m[0].length) : b64;
    const buf = Buffer.from(raw, 'base64');
    if (!buf.length || buf.length > MAX_IMAGE_BYTES) return null;
    const d = new Date();
    const ym = `${d.getFullYear()}/${String(d.getMonth() + 1).padStart(2, '0')}`;
    const dir = join(UPLOAD_DIR, ym);
    mkdirSync(dir, { recursive: true });
    const name = `${Date.now()}-${randomBytes(4).toString('hex')}.jpg`;
    writeFileSync(join(dir, name), buf);
    return `${UPLOAD_WEB}/${ym}/${name}`;
  } catch {
    return null;
  }
}

export interface PushSettings {
  enabled: boolean;
  human: boolean;
  pending: boolean;
  quiet_start: string;
  quiet_end: string;
}

const PUSH_DEFAULTS: PushSettings = {
  enabled: true,
  human: true,
  pending: true,
  quiet_start: '',
  quiet_end: '',
};

@Injectable()
export class MonitorService {
  private readonly logger = new Logger('monitor');
  private running = false;
  private timer: NodeJS.Timeout | null = null;

  constructor() {
    // 每 60 秒探活一次；启动 8 秒后先跑一轮，避免开机空窗
    setTimeout(() => void this.tick(), 8000);
    this.timer = setInterval(() => void this.tick(), 60_000);
    if (typeof this.timer.unref === 'function') this.timer.unref();
  }

  private async tick(): Promise<void> {
    try {
      const r = await this.probeAll();
      if (r.total) this.logger.log(`probe ${r.online}/${r.total} online`);
    } catch (e) {
      this.logger.error(`probe failed: ${(e as Error)?.message || e}`);
    }
  }

  // ---------------- 服务探活 ----------------

  async serviceList(includeDisabled = false): Promise<Array<Record<string, unknown>>> {
    const [rows] = await db.query(
      `SELECT s.id, s.skey, s.name, s.grp, s.kind, s.target, s.check_url, s.enabled, s.sort,
              h.ok, h.latency_ms, h.ts AS checked_at
       FROM hub_services s
       LEFT JOIN hub_health_samples h
         ON h.id = (SELECT id FROM hub_health_samples WHERE service_id = s.id ORDER BY id DESC LIMIT 1)
       ${includeDisabled ? '' : 'WHERE s.enabled = 1'}
       ORDER BY s.grp ASC, s.sort ASC, s.id ASC`,
    );
    return rows as Array<Record<string, unknown>>;
  }

  // ---------------- 服务管理（增删改） ----------------

  private async serviceRow(id: number): Promise<Record<string, unknown> | null> {
    const [rows] = await db.query('SELECT * FROM hub_services WHERE id = ? LIMIT 1', [id]);
    return (rows as Array<Record<string, unknown>>)[0] || null;
  }

  /** 校验并归并服务字段：更新时只改 body 里出现的字段，再整行校验，避免改一半留下非法数据 */
  private normalizeServiceFields(
    body: Record<string, unknown>,
    existing?: Record<string, unknown>,
  ): {
    skey: string;
    name: string;
    grp: string;
    kind: string;
    target: string;
    check_url: string;
    sort: number;
    enabled: number;
  } {
    const has = (k: string): boolean =>
      Object.prototype.hasOwnProperty.call(body, k) && body[k] !== undefined && body[k] !== null;
    const str = (k: string, dflt: string): string =>
      has(k) ? String(body[k] ?? '').trim() : dflt;

    const skey = str('skey', existing ? String(existing.skey || '') : '');
    const name = str('name', existing ? String(existing.name || '') : '');
    const grpRaw = str('grp', existing ? String(existing.grp || 'other') : 'other');
    const grp = grpRaw || 'other';
    const kind = str('kind', existing ? String(existing.kind || 'http') : 'http').toLowerCase();
    const target = str('target', existing ? String(existing.target ?? '') : '');
    const checkUrl = str('check_url', existing ? String(existing.check_url ?? '') : '');
    const sortRaw = has('sort') ? Number(body.sort) : existing ? Number(existing.sort ?? 100) : 100;
    const enabledRaw = has('enabled')
      ? Number(body.enabled)
      : existing
        ? Number(existing.enabled ?? 1)
        : 1;

    if (!skey) throw new BadRequestException('skey 不能为空');
    if (!/^[A-Za-z0-9][A-Za-z0-9_-]{0,47}$/.test(skey)) {
      throw new BadRequestException('skey 只能用字母、数字、下划线和短横线，最长 48 位');
    }
    if (!name) throw new BadRequestException('名称不能为空');
    if (name.length > 64) throw new BadRequestException('名称最多 64 个字');
    if (grp.length > 32) throw new BadRequestException('分组最多 32 个字');
    if (kind !== 'http' && kind !== 'tcp') throw new BadRequestException('kind 只允许 http 或 tcp');
    if (!target) throw new BadRequestException('target 不能为空');
    if (target.length > 128) throw new BadRequestException('target 最多 128 个字');
    if (kind === 'http') {
      if (!/^https?:\/\//i.test(target)) {
        throw new BadRequestException('HTTP 探活的 target 必须以 http:// 或 https:// 开头');
      }
      if (checkUrl && !/^https?:\/\//i.test(checkUrl)) {
        throw new BadRequestException('check_url 必须以 http:// 或 https:// 开头');
      }
      if (checkUrl.length > 255) throw new BadRequestException('check_url 最多 255 个字');
    } else {
      const m = /^(.+):(\d+)$/.exec(target);
      const port = m ? Number(m[2]) : 0;
      if (!m || !Number.isInteger(port) || port < 1 || port > 65535) {
        throw new BadRequestException('TCP 探活的 target 需要是 host:port 格式（端口 1-65535）');
      }
      if (checkUrl.length > 255) throw new BadRequestException('check_url 最多 255 个字');
    }
    if (!Number.isInteger(sortRaw)) throw new BadRequestException('sort 必须是整数');
    if (enabledRaw !== 0 && enabledRaw !== 1) throw new BadRequestException('enabled 只允许 0 或 1');

    return {
      skey,
      name,
      grp,
      kind,
      target,
      check_url: checkUrl,
      sort: sortRaw,
      enabled: enabledRaw,
    };
  }

  async serviceCreate(body: Record<string, unknown>): Promise<Record<string, unknown>> {
    const f = this.normalizeServiceFields(body || {});
    const [dup] = await db.query('SELECT id FROM hub_services WHERE skey = ? LIMIT 1', [f.skey]);
    if ((dup as Array<Record<string, unknown>>).length) {
      throw new BadRequestException(`skey 已存在：${f.skey}`);
    }
    const [r] = await db.query(
      'INSERT INTO hub_services (skey, name, grp, kind, target, check_url, sort, enabled) VALUES (?,?,?,?,?,?,?,?)',
      [
        f.skey,
        f.name,
        f.grp,
        f.kind,
        f.target,
        f.kind === 'http' ? f.check_url : f.check_url || null,
        f.sort,
        f.enabled,
      ],
    );
    const id = Number((r as { insertId?: number }).insertId || 0);
    return (await this.serviceRow(id)) || { id, ...f };
  }

  async serviceUpdate(id: number, body: Record<string, unknown>): Promise<Record<string, unknown>> {
    const cur = await this.serviceRow(id);
    if (!cur) throw new NotFoundException('服务不存在');
    const f = this.normalizeServiceFields(body || {}, cur);
    if (f.skey !== String(cur.skey || '')) {
      const [dup] = await db.query('SELECT id FROM hub_services WHERE skey = ? AND id <> ? LIMIT 1', [
        f.skey,
        id,
      ]);
      if ((dup as Array<Record<string, unknown>>).length) {
        throw new BadRequestException(`skey 已存在：${f.skey}`);
      }
    }
    await db.query(
      'UPDATE hub_services SET skey=?, name=?, grp=?, kind=?, target=?, check_url=?, sort=?, enabled=? WHERE id=?',
      [
        f.skey,
        f.name,
        f.grp,
        f.kind,
        f.target,
        f.kind === 'http' ? f.check_url : f.check_url || null,
        f.sort,
        f.enabled,
        id,
      ],
    );
    return (await this.serviceRow(id)) || {};
  }

  async serviceDelete(id: number): Promise<Record<string, unknown>> {
    const cur = await this.serviceRow(id);
    if (!cur) throw new NotFoundException('服务不存在');
    const conn = await db.getConnection();
    try {
      await conn.beginTransaction();
      await conn.query('DELETE FROM hub_health_samples WHERE service_id = ?', [id]);
      await conn.query('DELETE FROM hub_services WHERE id = ?', [id]);
      await conn.commit();
    } catch (e) {
      await conn.rollback();
      throw e;
    } finally {
      conn.release();
    }
    return { id, skey: cur.skey, deleted: 1 };
  }

  async probeService(id: number): Promise<Record<string, unknown>> {
    const row = await this.serviceRow(id);
    if (!row) throw new NotFoundException('服务不存在');
    const r = await this.probeOne(row);
    return {
      id: Number(row.id),
      skey: row.skey,
      ok: r.ok,
      latency: r.ms,
      latency_ms: r.ms,
      http_status: r.status,
      checked_at: new Date().toISOString(),
    };
  }

  private async probeOne(s: Record<string, unknown>): Promise<{ ok: number; ms: number; status: number }> {
    const t0 = Date.now();
    let ok = 0;
    let status = 0;
    try {
      if (String(s.kind) === 'tcp') {
        const [host, port] = String(s.target || '').split(':');
        ok = (await tcpCheck(host, Number(port))) ? 1 : 0;
      } else {
        const r = await httpCheck(String(s.check_url || s.target || ''));
        ok = r.ok;
        status = r.status;
      }
    } catch {
      ok = 0;
    }
    const ms = Date.now() - t0;
    await db.query(
      'INSERT INTO hub_health_samples (service_id, ts, ok, latency_ms, http_status) VALUES (?, NOW(), ?, ?, ?)',
      [s.id, ok, ms, status],
    );
    return { ok, ms, status };
  }

  async probeAll(): Promise<{ total: number; online: number }> {
    if (this.running) return { total: 0, online: 0 };
    this.running = true;
    try {
      const [rows] = await db.query('SELECT * FROM hub_services WHERE enabled = 1');
      const list = rows as Array<Record<string, unknown>>;
      let online = 0;
      for (const s of list) {
        const r = await this.probeOne(s);
        if (r.ok) online += 1;
      }
      await db.query('DELETE FROM hub_health_samples WHERE ts < DATE_SUB(NOW(), INTERVAL 7 DAY)');
      return { total: list.length, online };
    } finally {
      this.running = false;
    }
  }

  async history(serviceId: number, hours = 24): Promise<Array<Record<string, unknown>>> {
    const [rows] = await db.query(
      `SELECT ts, ok, latency_ms FROM hub_health_samples
       WHERE service_id = ? AND ts > DATE_SUB(NOW(), INTERVAL ? HOUR) ORDER BY ts ASC`,
      [serviceId, hours],
    );
    return rows as Array<Record<string, unknown>>;
  }

  /** 总览：服务健康 + 今日告警口径（与告警页同源） */
  async overview(): Promise<Record<string, unknown>> {
    const list = await this.serviceList();
    const online = list.filter((s) => Number(s.ok) === 1).length;
    const groups = list.reduce<Array<{ grp: string; total: number; online: number }>>((acc, s) => {
      const grp = String(s.grp || 'other');
      let g = acc.find((x) => x.grp === grp);
      if (!g) {
        g = { grp, total: 0, online: 0 };
        acc.push(g);
      }
      g.total += 1;
      if (Number(s.ok) === 1) g.online += 1;
      return acc;
    }, []);

    const [rows] = await db.query(
      `SELECT COUNT(*) AS total,
              CAST(COALESCE(SUM(kind='human'),0) AS SIGNED) AS human,
              CAST(COALESCE(SUM(kind='pending'),0) AS SIGNED) AS pending,
              CAST(COALESCE(SUM(pushed=1),0) AS SIGNED) AS pushed
       FROM hub_alert_events WHERE DATE(ts) = CURDATE()`,
    );
    const t = ((rows as Array<Record<string, unknown>>)[0] || {}) as Record<string, unknown>;
    const total = Number(t.total) || 0;
    const human = Number(t.human) || 0;
    const pending = Number(t.pending) || 0;

    return {
      services: { total: list.length, online, groups, list },
      alerts: {
        today_total: total,
        today_human: human,
        today_pending: pending,
        today_pushed: Number(t.pushed) || 0,
        today_filtered: Math.max(total - human - pending, 0),
      },
      ts: new Date().toISOString(),
    };
  }

  // ---------------- 告警 ----------------

  /**
   * 告警列表。
   * status: pending=待裁决 / human=真人 / filtered=非真人（other、unknown 等）
   * today:  true 时只取今天
   * 说明：App 的「待裁决」必须能全量拉到，否则列表只取最新 N 条时，
   *        较早的待裁决永远看不到、也裁决不掉，角标数量就永远清零不了。
   */
  async alertList(
    limit = 50,
    since?: string,
    status?: string,
    today = false,
  ): Promise<Array<Record<string, unknown>>> {
    const n = Math.min(Math.max(Number(limit) || 50, 1), 500);
    const where: string[] = [];
    const args: unknown[] = [];
    if (since) {
      where.push('ts > ?');
      args.push(since);
    }
    if (today) where.push('DATE(ts) = CURDATE()');
    const st = String(status || '').trim();
    if (st === 'pending') where.push(`kind = 'pending'`);
    else if (st === 'human') where.push(`kind = 'human'`);
    else if (st === 'filtered') where.push(`kind NOT IN ('pending','human')`);
    const sql =
      'SELECT * FROM hub_alert_events' +
      (where.length ? ' WHERE ' + where.join(' AND ') : '') +
      ' ORDER BY ts DESC LIMIT ?';
    args.push(n);
    const [rows] = await db.query(sql, args);
    return rows as Array<Record<string, unknown>>;
  }

  async alertDetail(id: number): Promise<Record<string, unknown>> {
    const [rows] = await db.query('SELECT * FROM hub_alert_events WHERE id = ? LIMIT 1', [id]);
    const row = (rows as Array<Record<string, unknown>>)[0];
    if (!row) throw new NotFoundException('告警不存在');
    return row;
  }

  async ingest(body: Record<string, unknown>): Promise<Record<string, unknown>> {
    const ts = body.ts ? new Date(String(body.ts)) : new Date();
    const imagePath =
      body.image_path ||
      (typeof body.image_b64 === 'string' && body.image_b64 ? saveImage(body.image_b64) : null);
    const kindRaw = String(body.kind || 'unknown').toLowerCase();
    const kind = KINDS.has(kindRaw) ? kindRaw : 'unknown';
    const channel = normalizeChannel(body.channel, body.camera);
    const verdict = kind === 'pending' ? 'pending' : '';
    const [r] = await db.query(
      `INSERT INTO hub_alert_events (ts, channel, camera, kind, verdict, score, image_path, pushed, meta)
       VALUES (?,?,?,?,?,?,?,?,?)`,
      [
        ts,
        channel,
        String(body.camera || '').slice(0, 48),
        kind,
        verdict,
        body.score != null ? Number(body.score) : null,
        imagePath,
        body.pushed ? 1 : 0,
        body.meta ? JSON.stringify(body.meta) : null,
      ],
    );
    const ins = r as { insertId: number };
    return { id: ins.insertId, image_path: imagePath, channel, kind, verdict };
  }

  /** 人工裁决：human=确认是真人；reject=确认不是；reset=退回待裁决 */
  async setVerdict(id: number, action: string): Promise<Record<string, unknown>> {
    const row = await this.alertDetail(id);
    let kind = String(row.kind || 'unknown');
    let verdict = '';
    if (action === 'human') {
      kind = 'human';
      verdict = 'confirmed';
    } else if (action === 'reject') {
      kind = 'other';
      verdict = 'rejected';
    } else if (action === 'reset') {
      kind = 'pending';
      verdict = 'pending';
    } else {
      throw new BadRequestException('不支持的裁决动作');
    }
    await db.query('UPDATE hub_alert_events SET kind = ?, verdict = ? WHERE id = ?', [kind, verdict, id]);
    return { id, kind, verdict };
  }

  /** 通道清单：含「有配置但今天没数据」的通道，供 App 做筛选 chips */
  async channels(): Promise<Array<Record<string, unknown>>> {
    const [rows] = await db.query(
      `SELECT c.name AS name,
              CAST(COALESCE(t.cnt,0) AS SIGNED) AS today,
              CAST(COALESCE(a.cnt,0) AS SIGNED) AS total
       FROM hub_alert_channels c
       LEFT JOIN (SELECT channel, COUNT(*) AS cnt FROM hub_alert_events
                  WHERE DATE(ts) = CURDATE() GROUP BY channel) t ON t.channel = c.name
       LEFT JOIN (SELECT channel, COUNT(*) AS cnt FROM hub_alert_events
                  GROUP BY channel) a ON a.channel = c.name
       WHERE c.enabled = 1
       ORDER BY c.sort ASC`,
    );
    return (rows as Array<Record<string, unknown>>).map((r) => ({
      name: r.name,
      today: Number(r.today) || 0,
      total: Number(r.total) || 0,
    }));
  }

  async stats(days = 7): Promise<Record<string, unknown>> {
    const [dailyRows] = await db.query(
      `SELECT DATE(ts) AS d, COUNT(*) AS total,
              CAST(COALESCE(SUM(kind='human'),0) AS SIGNED) AS human,
              CAST(COALESCE(SUM(pushed=1),0) AS SIGNED) AS pushed
       FROM hub_alert_events
       WHERE ts > DATE_SUB(CURDATE(), INTERVAL ? DAY)
       GROUP BY DATE(ts) ORDER BY d ASC`,
      [days],
    );
    const [todayRows] = await db.query(
      `SELECT COUNT(*) AS total,
              CAST(COALESCE(SUM(kind='human'),0) AS SIGNED) AS human,
              CAST(COALESCE(SUM(kind='pending'),0) AS SIGNED) AS pending,
              CAST(COALESCE(SUM(pushed=1),0) AS SIGNED) AS pushed
       FROM hub_alert_events WHERE DATE(ts) = CURDATE()`,
    );
    const t = ((todayRows as Array<Record<string, unknown>>)[0] || {}) as Record<string, unknown>;
    const total = Number(t.total) || 0;
    const human = Number(t.human) || 0;
    const pending = Number(t.pending) || 0;
    return {
      today: {
        total,
        human,
        pending,
        pushed: Number(t.pushed) || 0,
        /** 已过滤 = 命中 - 真人 - 待裁决（与列表分组同一口径） */
        filtered: Math.max(total - human - pending, 0),
      },
      daily: dailyRows as Array<Record<string, unknown>>,
    };
  }

  // ---------------- Grafana 仪表板 ----------------

  /**
   * Grafana 存活在 .32（192.168.1.32:3000），139 用 nginx 反代到 127.0.0.1:3002。
   * 账号密码只放后端 .env，App 一律走 /api/v3/monitor/dashboard，不接触 Grafana 凭证。
   */
  private gCache: Record<string, unknown> | null = null;
  private gCacheAt = 0;

  private gUrl(path: string, params: Record<string, string>): string {
    const base = (process.env.GRAFANA_URL || 'http://127.0.0.1:3002').replace(/\/+$/, '');
    const ds = process.env.GRAFANA_DS_UID || 'PBFA97CFB590B2093';
    const qs = new URLSearchParams(params).toString();
    return `${base}/api/datasources/proxy/uid/${ds}/api/v1/${path}?${qs}`;
  }

  private async gFetch(path: string, params: Record<string, string>): Promise<any> {
    const user = process.env.GRAFANA_USER || 'admin';
    const pass = process.env.GRAFANA_PASS || '';
    const ctl = new AbortController();
    const timer = setTimeout(() => ctl.abort(), 9000);
    try {
      const res = await fetch(this.gUrl(path, params), {
        headers: {
          Authorization: `Basic ${Buffer.from(`${user}:${pass}`).toString('base64')}`,
          Accept: 'application/json',
        },
        signal: ctl.signal,
      });
      if (!res.ok) throw new Error(`grafana ${res.status}`);
      return await res.json();
    } finally {
      clearTimeout(timer);
    }
  }

  /** 瞬时查询：返回原始序列，保留 metric 标签（磁盘要按 mountpoint 分、温度要按 sensor 去重） */
  private async gInstant(expr: string): Promise<Array<{ metric: Record<string, string>; value: number }>> {
    try {
      const d = await this.gFetch('query', { query: expr });
      return (d?.data?.result || [])
        .map((r: any) => ({ metric: r.metric || {}, value: Number(r.value?.[1]) }))
        .filter((r: any) => Number.isFinite(r.value));
    } catch (e) {
      this.logger.warn(`[grafana] instant failed: ${(e as Error).message} expr=${expr.slice(0, 60)}`);
      return [];
    }
  }

  /** 区间查询：返回 host -> [[秒级时间戳, 值], ...] */
  private async gRange(
    expr: string,
    from: number,
    to: number,
    step: number,
  ): Promise<Record<string, Array<[number, number]>>> {
    try {
      const d = await this.gFetch('query_range', {
        query: expr,
        start: String(from),
        end: String(to),
        step: String(step),
      });
      const out: Record<string, Array<[number, number]>> = {};
      for (const r of d?.data?.result || []) {
        const host = r.metric?.host || r.metric?.instance || '未知';
        out[host] = (r.values || [])
          .map((v: any) => [Math.round(Number(v[0])), Number(v[1])] as [number, number])
          .filter((v: [number, number]) => Number.isFinite(v[1]));
      }
      return out;
    } catch (e) {
      this.logger.warn(`[grafana] range failed: ${(e as Error).message}`);
      return {};
    }
  }

  /** App「仪表板」页签的数据源：与 Grafana simple-overview 面板同一套 PromQL 口径 */
  async dashboard(): Promise<Record<string, unknown>> {
    const now = Date.now();
    if (this.gCache && now - this.gCacheAt < 20 * 1000) return this.gCache;

    const cpuExpr = '100 - (avg by (host) (rate(node_cpu_seconds_total{mode="idle"}[5m])) * 100)';
    const memExpr =
      'max by (host) ((1 - node_memory_MemAvailable_bytes / node_memory_MemTotal_bytes) * 100)';
    const swapExpr =
      'max by (host) ((1 - node_memory_SwapFree_bytes / node_memory_SwapTotal_bytes) * 100)';
    const loadExpr = 'max by (host) (node_load1)';
    const diskExpr =
      'max by (host, mountpoint) ((1 - node_filesystem_avail_bytes{fstype=~"ext4|xfs",mountpoint=~"/|/mnt/data"} / node_filesystem_size_bytes{fstype=~"ext4|xfs",mountpoint=~"/|/mnt/data"}) * 100)';
    const upExpr = 'up{job="node"}';
    const bootExpr = 'max by (host) (time() - node_boot_time_seconds)';
    const tempExpr =
      'max by (host) ((node_hwmon_temp_celsius{chip=~"platform_coretemp.*"}) or (node_thermal_zone_temp{type=~"soc.*|cpu.*"}))';
    const rxExpr =
      'sum by (host) (rate(node_network_receive_bytes_total{device!~"lo|docker.*|veth.*|br-.*|vnet.*|virbr.*|tap.*"}[5m])) * 8 / 1000000';
    const txExpr =
      'sum by (host) (rate(node_network_transmit_bytes_total{device!~"lo|docker.*|veth.*|br-.*|vnet.*|virbr.*|tap.*"}[5m])) * 8 / 1000000';

    const to = Math.floor(now / 1000);
    const from = to - 24 * 3600;

    // 镜像站 + 视频站（Jellyfin）：这两个指标不带 host 标签，是全局单值
    const mirrorSpeedExpr = 'mirror_live_speed_bytes_per_second';
    const mirror24hExpr = 'sum(increase(mirror_download_bytes_total{kind="file"}[24h]))';
    const mirrorActiveExpr = 'mirror_active_connections';
    const mirrorEstExpr = 'mirror_established_connections';
    const mirrorInflightExpr = 'mirror_inflight_connections';
    const mirrorLastExpr = 'mirror_last_download_timestamp_seconds';
    const mirrorSyncExpr = 'mirror_sync_running';
    const mirrorProgExpr = 'mirror_sync_progress_ratio * 100';
    const jfPlayingExpr = 'jellyfin_sessions_playing';
    const jfTotalExpr = 'jellyfin_sessions_total';
    const jfBitrateExpr = 'sum(jellyfin_session_bitrate_bps)';
    const jfTxExpr = 'rate(jellyfin_network_tx_bytes_total[5m]) * 8';
    const jfUpExpr = 'jellyfin_sessions_collector_up';
    const jfSessExpr =
      'jellyfin_session_bitrate_bps * on(user, device, item) group_left(client, ip, method) jellyfin_session_info or (jellyfin_session_info * 0)';

    const [
      cpu, mem, swap, load, disk, up, boot, temp, rx, tx, cpuR, memR,
      mSpeed, m24, mActive, mEst, mInflight, mLast, mSync, mProg,
      jfPlaying, jfTotal, jfBit, jfTx, jfUp, jfSess,
    ] = await Promise.all([
      this.gInstant(cpuExpr),
      this.gInstant(memExpr),
      this.gInstant(swapExpr),
      this.gInstant(loadExpr),
      this.gInstant(diskExpr),
      this.gInstant(upExpr),
      this.gInstant(bootExpr),
      this.gInstant(tempExpr),
      this.gInstant(rxExpr),
      this.gInstant(txExpr),
      this.gRange(cpuExpr, from, to, 3600),
      this.gRange(memExpr, from, to, 3600),
      this.gInstant(mirrorSpeedExpr),
      this.gInstant(mirror24hExpr),
      this.gInstant(mirrorActiveExpr),
      this.gInstant(mirrorEstExpr),
      this.gInstant(mirrorInflightExpr),
      this.gInstant(mirrorLastExpr),
      this.gInstant(mirrorSyncExpr),
      this.gInstant(mirrorProgExpr),
      this.gInstant(jfPlayingExpr),
      this.gInstant(jfTotalExpr),
      this.gInstant(jfBitrateExpr),
      this.gInstant(jfTxExpr),
      this.gInstant(jfUpExpr),
      this.gInstant(jfSessExpr),
    ]);

    /** 单值指标压成 host -> 数值（同一 host 多条序列取最大） */
    const flat = (rows: Array<{ metric: Record<string, string>; value: number }>) => {
      const out: Record<string, number> = {};
      rows.forEach((r) => {
        const h = r.metric.host || r.metric.instance || '未知';
        out[h] = Math.max(out[h] === undefined ? -Infinity : out[h], r.value);
      });
      return out;
    };

    const cpuM = flat(cpu);
    const memM = flat(mem);
    const swapM = flat(swap);
    const loadM = flat(load);
    const upM = flat(up);
    const bootM = flat(boot);
    const tempM = flat(temp);
    const rxM = flat(rx);
    const txM = flat(tx);

    /** 磁盘按 host 汇总成 [{mp, pct}] */
    const disks: Record<string, Array<{ mp: string; pct: number }>> = {};
    disk.forEach((r) => {
      const h = r.metric.host || '未知';
      (disks[h] = disks[h] || []).push({ mp: r.metric.mountpoint || '/', pct: r.value });
    });

    const hosts = Object.keys(upM).length
      ? Object.keys(upM)
      : Array.from(new Set([...Object.keys(cpuM), ...Object.keys(memM)]));

    const r1 = (v: number | undefined) => (v === undefined ? null : Math.round(v * 10) / 10);
    const list = hosts
      .map((h) => {
        const ds = (disks[h] || []).sort((a, b) => b.pct - a.pct);
        return {
          host: h,
          up: upM[h] === 1 ? 1 : 0,
          cpu: r1(cpuM[h]),
          mem: r1(memM[h]),
          swap: r1(swapM[h]),
          load: r1(loadM[h]),
          disk_max: r1(ds.length ? ds[0].pct : undefined),
          disk: ds.map((d) => ({ mp: d.mp, pct: Math.round(d.pct * 10) / 10 })),
          uptime_days: bootM[h] === undefined ? null : Math.round((bootM[h] / 86400) * 10) / 10,
          temp: r1(tempM[h]),
          net_rx: r1(rxM[h]),
          net_tx: r1(txM[h]),
        };
      })
      .sort((a, b) => {
        const order = ['上海服务器', '本地服务器', '盒子H68k'];
        const ia = order.indexOf(a.host);
        const ib = order.indexOf(b.host);
        return (ia < 0 ? 99 : ia) - (ib < 0 ? 99 : ib);
      });

    // 每台主机探测自己的内网 IP（SSH 看默认路由源地址）；10 分钟缓存，探测不到留空
    const listWithIp = await Promise.all(
      list.map(async (h) => ({ ...h, ip: await this.detectHostIp(h.host) })),
    );

    const trendHosts = Array.from(new Set([...Object.keys(cpuR), ...Object.keys(memR)])).map((h) => ({
      host: h,
      cpu: (cpuR[h] || []).map((p) => [p[0], Math.round(p[1] * 10) / 10]),
      mem: (memR[h] || []).map((p) => [p[0], Math.round(p[1] * 10) / 10]),
    }));
    trendHosts.sort((a, b) => {
      const order = ['上海服务器', '本地服务器', '盒子H68k'];
      const ia = order.indexOf(a.host);
      const ib = order.indexOf(b.host);
      return (ia < 0 ? 99 : ia) - (ib < 0 ? 99 : ib);
    });

    /** 全局单值指标：取最大（正常只有一条序列） */
    const maxOf = (rows: Array<{ metric: Record<string, string>; value: number }>): number | null => {
      let m: number | null = null;
      rows.forEach((r) => {
        if (m === null || r.value > m) m = r.value;
      });
      return m;
    };

    const out = {
      ts: new Date(now).toISOString(),
      source: 'grafana',
      hosts: listWithIp,
      mirror: {
        speed_bps: maxOf(mSpeed),
        bytes_24h: maxOf(m24),
        active: maxOf(mActive),
        established: maxOf(mEst),
        inflight: maxOf(mInflight),
        last_ts: maxOf(mLast),
        sync_running: maxOf(mSync),
        sync_progress: maxOf(mProg),
      },
      jellyfin: {
        collector_up: maxOf(jfUp),
        playing: maxOf(jfPlaying),
        sessions: maxOf(jfTotal),
        bitrate_bps: maxOf(jfBit),
        tx_mbps: maxOf(jfTx),
        list: jfSess.slice(0, 6).map((r) => ({
          user: r.metric.user || '',
          device: r.metric.device || '',
          client: r.metric.client || '',
          item: r.metric.item || '',
          method: r.metric.method || '',
          bitrate: Math.round(r.value),
        })),
      },
      trend: { from, to, step: 3600, hosts: trendHosts },
    };
    this.gCache = out as unknown as Record<string, unknown>;
    this.gCacheAt = now;
    return this.gCache as Record<string, unknown>;
  }

  // ---------------- 主机内网 IP 探测（仪表板用） ----------------

  private ipCache = new Map<string, { t: number; ip: string }>();

  /**
   * 探测一台主机自己的（内网）IP：走 SSH / 本机 exec，看默认路由的源地址
   * （`ip -4 route get 1.1.1.1` → "via … dev eth0 src 172.17.219.195"）。
   * 结果缓存 10 分钟；探测失败返回空串。
   */
  private async detectHostIp(name: string): Promise<string> {
    const hit = this.ipCache.get(name);
    if (hit && Date.now() - hit.t < 10 * 60 * 1000) return hit.ip;
    let ip = '';
    try {
      const raw = await this.onHost(
        name,
        "ip -4 route get 1.1.1.1 2>/dev/null | sed -n 's/.*src \\([0-9.]*\\).*/\\1/p' | head -1",
      );
      const m = /^(\d{1,3}(?:\.\d{1,3}){3})$/.exec(raw.trim());
      if (m) ip = m[1];
    } catch {
      ip = '';
    }
    if (ip) this.ipCache.set(name, { t: Date.now(), ip });
    return ip;
  }

  // ---------------- 主机详情：网口 / 端口 / 日志 ----------------

  /** 执行本地命令，失败返回空串（不抛，页面照常渲染） */
  private exec(cmd: string, args: string[], timeoutMs = 9000): Promise<string> {
    return new Promise((resolve) => {
      execFile(
        cmd,
        args,
        { timeout: timeoutMs, maxBuffer: 2 * 1024 * 1024, encoding: 'utf8' },
        (err, stdout) => resolve(stdout ? String(stdout) : ''),
      );
    });
  }

  /** 在目标主机上跑一条只读命令；拿不到 shell 的主机返回空串 */
  private async onHost(host: string, remote: string): Promise<string> {
    const r = HOST_REMOTE[host];
    if (!r) return '';
    if (r.kind === 'local') return this.exec('/bin/bash', ['-lc', remote]);
    return this.exec('/usr/bin/ssh', [
      '-p',
      String(r.port || 22),
      '-i',
      String(r.key || ''),
      '-o',
      'BatchMode=yes',
      '-o',
      'StrictHostKeyChecking=no',
      '-o',
      'ConnectTimeout=5',
      'root@127.0.0.1',
      remote,
    ]);
  }

  /** 网口：Prometheus 里 node_network_* 按 device 展开 */
  private async hostNet(host: string): Promise<Array<Record<string, unknown>>> {
    const sel = `{host="${host}"}`;
    const [info, up, speed, rx, tx, erx, etx, drx, dtx] = await Promise.all([
      this.gInstant(`node_network_info${sel}`),
      this.gInstant(`node_network_up${sel}`),
      this.gInstant(`node_network_speed_bytes${sel}`),
      this.gInstant(`rate(node_network_receive_bytes_total${sel}[2m])`),
      this.gInstant(`rate(node_network_transmit_bytes_total${sel}[2m])`),
      this.gInstant(`rate(node_network_receive_errs_total${sel}[5m])`),
      this.gInstant(`rate(node_network_transmit_errs_total${sel}[5m])`),
      this.gInstant(`rate(node_network_receive_drop_total${sel}[5m])`),
      this.gInstant(`rate(node_network_transmit_drop_total${sel}[5m])`),
    ]);

    /** 同一 device 只保留一条；值取最大，避免重复序列 */
    const byDev = (rows: Array<{ metric: Record<string, string>; value: number }>) => {
      const m: Record<string, number> = {};
      rows.forEach((r) => {
        const d = String(r.metric.device || '');
        if (!d) return;
        m[d] = Math.max(m[d] === undefined ? -Infinity : m[d], r.value);
      });
      return m;
    };

    const upM = byDev(up);
    const spM = byDev(speed);
    const rxM = byDev(rx);
    const txM = byDev(tx);
    const erxM = byDev(erx);
    const etxM = byDev(etx);
    const drxM = byDev(drx);
    const dtxM = byDev(dtx);

    const out: Array<Record<string, unknown>> = [];
    const seen = new Set<string>();
    info.forEach((r) => {
      const dev = String(r.metric.device || '');
      if (!dev || seen.has(dev) || SKIP_DEV.test(dev)) return;
      seen.add(dev);
      const ms = (v: number | undefined) => (v === undefined || !Number.isFinite(v) ? null : Math.round(v));
      out.push({
        dev,
        mac: String(r.metric.address || ''),
        state: String(r.metric.operstate || (upM[dev] === 1 ? 'up' : 'down')),
        up: upM[dev] === 1 || String(r.metric.operstate) === 'up',
        duplex: String(r.metric.duplex || ''),
        speed_mbps: spM[dev] && spM[dev] > 0 ? Math.round((spM[dev] * 8) / 1000000) : null,
        rx_bps: ms(rxM[dev]),
        tx_bps: ms(txM[dev]),
        speed_rx: ms(rxM[dev]),
        err_in: ms(erxM[dev]),
        err_out: ms(etxM[dev]),
        drop_in: ms(drxM[dev]),
        drop_out: ms(dtxM[dev]),
      });
    });

    // 网口按 状态（up 在前）+ 名字 排，主口自然排在前面
    out.sort((a, b) => Number(b.up) - Number(a.up) || String(a.dev).localeCompare(String(b.dev)));
    return out;
  }

  /** 端口：真实 ss 监听表；没有 shell 的主机退化为隧道探活 */
  private portsCache = new Map<string, { t: number; v: Record<string, unknown> }>();

  /**
   * 端口列表：ss（ssh 到目标机）或盒子隧道探活，每次都要真连一次。
   * 缓存 20s —— 详情页来回刷新不重复 ssh；主机失联时也复用失败结果，不用每次都等 ConnectTimeout+timeout。
   */
  private async hostPorts(host: string): Promise<Record<string, unknown>> {
    const hit = this.portsCache.get(host);
    if (hit && Date.now() - hit.t < 20 * 1000) return hit.v;
    const v = await this.computeHostPorts(host);
    if (this.portsCache.size > 50) this.portsCache.clear();
    this.portsCache.set(host, { t: Date.now(), v });
    return v;
  }

  private async computeHostPorts(host: string): Promise<Record<string, unknown>> {
    const raw = await this.onHost(host, 'ss -lntup 2>/dev/null || ss -lntu 2>/dev/null');

    if (!raw.trim()) {
      if (host === '盒子H68k') {
        const items = await Promise.all(
          BOX_TUNNELS.map(async (t) => ({
            port: t.port,
            proto: 'tcp',
            proc: t.name,
            note: t.note,
            ok: await tcpCheck('127.0.0.1', t.port, 1500),
          })),
        );
        return { available: true, source: 'tunnel', items, hint: '盒子未开放 shell，这里是反连到 139 的入口' };
      }
      return { available: false, source: '', items: [], hint: '该主机未开放远程命令' };
    }

    const items: Array<Record<string, unknown>> = [];
    const seen = new Set<string>();
    raw
      .split('\n')
      .slice(1)
      .forEach((line) => {
        const p = line.trim().split(/\s+/);
        if (p.length < 5) return;
        const proto = p[0];
        const local = p[4] || '';
        const port = Number(String(local).split(':').pop());
        if (!Number.isFinite(port)) return;
        if (port === 22 && host !== '上海服务器') return; // 隧道端口不展示
        const key = `${proto}:${port}`;
        if (seen.has(key)) return;
        seen.add(key);
        const procMatch = /users:\(\("([^"]+)"/.exec(line);
        items.push({
          port,
          proto,
          addr: local,
          proc: procMatch ? procMatch[1] : '',
        });
      });

    items.sort((a, b) => Number(a.port) - Number(b.port));
    return { available: true, source: 'ss', items: items.slice(0, 60) };
  }

  /** 一次拿齐：网口 + 端口（日志单独走 /logs，方便单独刷新） */
  // ---------- 数字量 IO 开关控制（汇控 4入4出，盒子上跑 io-service 转 HTTP） ----------

  private ioBase(): string {
    return (process.env.IO_SERVICE_URL || 'http://127.0.0.1:19097').replace(/\/+$/, '');
  }

  /** 调盒子上的 io-service；失败统一转成 400 带人话原因，App 上直接能显示 */
  private async ioCall(path: string, init?: { method?: string; body?: unknown }): Promise<Record<string, unknown>> {
    const ctl = new AbortController();
    const timer = setTimeout(() => ctl.abort(), 6000);
    const headers: Record<string, string> = { Accept: 'application/json' };
    if (process.env.IO_SERVICE_TOKEN) headers['x-io-token'] = process.env.IO_SERVICE_TOKEN;
    if (init?.body !== undefined) headers['Content-Type'] = 'application/json';
    try {
      const res = await fetch(this.ioBase() + path, {
        method: init?.method || 'GET',
        headers,
        body: init?.body !== undefined ? JSON.stringify(init.body) : undefined,
        signal: ctl.signal,
      });
      const text = await res.text();
      let json: any = null;
      try {
        json = JSON.parse(text);
      } catch {
        json = null;
      }
      if (!res.ok) throw new BadRequestException(json?.message || `io-service ${res.status}`);
      return (json ?? {}) as Record<string, unknown>;
    } catch (e: any) {
      if (e instanceof BadRequestException) throw e;
      if (e?.name === 'AbortError') throw new BadRequestException('IO 服务超时（盒子侧未响应）');
      throw new BadRequestException(`IO 服务不可达：${e?.message || e}`);
    } finally {
      clearTimeout(timer);
    }
  }

  /** 盒子侧业务错误也是 HTTP 200（body 里带 code=502），这里统一翻成 400 让 App 能 catch */
  private ioGuard(r: Record<string, unknown>): Record<string, unknown> {
    const code = Number((r as any)?.code);
    if (Number.isFinite(code) && code !== 200) {
      throw new BadRequestException((r as any)?.message || `IO 下发失败（${code}）`);
    }
    return (r as any)?.data ?? r;
  }

  /** 4 路输入 + 4 路输出当前状态 */
  async ioStatus(): Promise<Record<string, unknown>> {
    if (this.ioDemoOn()) return this.ioDemoStatus();
    return this.ioCall('/io/status');
  }

  // ---------- 演示模式 ----------
  // 真实模块未到货时用内存假设备撑起 App，,按下开关立刻有反馈。
  // 只认 IO_DEMO=1（.env 里显式开启）；设备接好后改成 0 并重启，即走真实 io-service。
  private ioDemoOn(): boolean {
    return String(process.env.IO_DEMO || '').trim() === '1';
  }
  private ioDemoBoot = Date.now();
  private ioDemoOut: number[] = [0, 0, 0, 0];

  /** 输入按时间抖动，3 秒轮询能看到变化（不接真设备也能看出「在刷新」） */
  private ioDemoInputs(): number[] {
    const t = Math.floor((Date.now() - this.ioDemoBoot) / 1000);
    return [
      Math.floor(t / 20) % 2, // 输入1 门磁：20 秒一开一合
      t % 30 < 10 ? 1 : 0, // 输入2 人体感应：每 30 秒触发 10 秒
      t % 45 < 8 ? 1 : 0, // 输入3 告警回路：每 45 秒触发 8 秒
      t % 15 < 5 ? 1 : 0, // 输入4 常闭回路：每 15 秒抖 5 秒
    ];
  }

  private ioDemoStatus(): Record<string, unknown> {
    return {
      online: true,
      demo: true,
      device: '演示模式（真实模块未接入）',
      ts: new Date().toISOString(),
      inputs: this.ioDemoInputs(),
      outputs: [...this.ioDemoOut],
      channels: { inputs: 4, outputs: 4 },
    };
  }

  /** 控制单路输出，ch 从 1 开始 */
  async ioOutput(ch: number, on: boolean): Promise<Record<string, unknown>> {
    const n = Number(ch);
    if (!Number.isInteger(n) || n < 1) throw new BadRequestException('ch 必须是 1 起的整数');
    if (this.ioDemoOn()) {
      if (n > 4) throw new BadRequestException('通道不存在：只有 4 路输出');
      this.ioDemoOut[n - 1] = on ? 1 : 0;
      return { ok: true, demo: true, ch: n, on: !!on, outputs: [...this.ioDemoOut], ts: new Date().toISOString() };
    }
    return this.ioGuard(await this.ioCall('/io/output', { method: 'POST', body: { ch: n, on: !!on } }));
  }

  /** 全部输出 开 / 关 */
  async ioAll(on: boolean): Promise<Record<string, unknown>> {
    if (this.ioDemoOn()) {
      this.ioDemoOut = [0, 0, 0, 0].map(() => (on ? 1 : 0));
      return { ok: true, demo: true, on: !!on, outputs: [...this.ioDemoOut], ts: new Date().toISOString() };
    }
    return this.ioGuard(await this.ioCall('/io/all', { method: 'POST', body: { on: !!on } }));
  }

  // ---------- 通道工作模式（点动 / 联动 / 自锁，写设备保持寄存器 0x96+N） ----------
  private ioDemoModes: number[] = [0, 0, 0, 0];
  private static readonly IO_MODE_NAMES: Record<number, string> = {
    0: '普通',
    1: '联动',
    2: '点动',
    3: '自锁',
    4: '自动复位',
  };

  /** 4 路当前工作模式 */
  async ioMode(): Promise<Record<string, unknown>> {
    if (this.ioDemoOn()) {
      return {
        ok: true,
        demo: true,
        channels: 4,
        modes: [...this.ioDemoModes],
        mode_names: this.ioDemoModes.map((m) => MonitorService.IO_MODE_NAMES[m] || '普通'),
        ts: new Date().toISOString(),
      };
    }
    return this.ioCall('/io/mode');
  }

  /** 设置某一路工作模式：0 普通 / 1 联动 / 2 点动 / 3 自锁 / 4 自动复位 */
  async ioSetMode(ch: number, mode: number, period?: number): Promise<Record<string, unknown>> {
    const n = Number(ch);
    const m = Number(mode);
    if (!Number.isInteger(n) || n < 1) throw new BadRequestException('ch 必须是 1 起的整数');
    if (![0, 1, 2, 3, 4].includes(m)) throw new BadRequestException('mode 只允许 0/1/2/3/4');
    if (this.ioDemoOn()) {
      if (n > 4) throw new BadRequestException('通道不存在：只有 4 路输出');
      this.ioDemoModes[n - 1] = m;
      return { ok: true, demo: true, ch: n, mode: m, modes: [...this.ioDemoModes], ts: new Date().toISOString() };
    }
    // 自锁（开关循环）需要周期，默认 5 秒；其它模式不带该参数
    const body: Record<string, unknown> = { ch: n, mode: m };
    if (m === 3) {
      const p = Number(period);
      body.period = Number.isFinite(p) && p > 0 ? Math.min(Math.max(p, 0.1), 600) : 5;
    }
    return this.ioGuard(await this.ioCall('/io/setmode', { method: 'POST', body }));
  }

  async hostDetail(host: string): Promise<Record<string, unknown>> {
    const name = String(host || '').trim();
    if (!name) throw new BadRequestException('缺少主机名');
    const [net, ports] = await Promise.all([this.hostNet(name), this.hostPorts(name)]);
    return {
      host: name,
      ts: new Date().toISOString(),
      shell: !!HOST_REMOTE[name],
      net,
      ports,
    };
  }

  /** 日志：journalctl 取最近 N 行；src=all/err/app */
  async hostLogs(host: string, lines = 120, src = 'all'): Promise<Record<string, unknown>> {
    const name = String(host || '').trim();
    if (!name) throw new BadRequestException('缺少主机名');
    const n = Math.min(Math.max(Number(lines) || 120, 20), 400);

    if (!HOST_REMOTE[name]) {
      return {
        host: name,
        available: false,
        source: '',
        items: [],
        hint: '这台主机还没接入 shell（没有 SSH 通道）',
      };
    }

    const appUnits =
      name === '上海服务器'
        ? '-u doo-node-v3 -u nginx'
        : name === '盒子H68k'
          ? '-u camctl -u camctl-person3 -u camctl-person2 -u camctl-ocr -u boxpanel -u box-ssh-tunnel'
          : '-u nginx -u docker -u feishu-relay';
    // 带 --since 限制时间窗：139 的 journal 曾经 3.7G，不带 --since 的 -p err / -u 是全库扫描（7~9 秒）
    const since = '--since "7 days ago"';
    const args =
      src === 'err'
        ? `journalctl -p err ${since} -n ${n} --no-pager -o short-iso`
        : src === 'app'
          ? `journalctl ${appUnits} ${since} -n ${n} --no-pager -o short-iso`
          : `journalctl -n ${n} --no-pager -o short-iso`;

    const raw = await this.onHost(name, args);
    if (!raw.trim()) {
      return { host: name, available: false, source: '', items: [], hint: '读取日志失败（命令无输出）' };
    }

    const items = raw
      .split('\n')
      .filter((l) => l.trim() && !/^-- /i.test(l.trim()))
      .map((line) => {
        // 2026-10-17T23:08:05+08:00 simpleos systemd[1]: msg（时区也可能是不带冒号的 +0800）
        const m = /^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:[+-]\d{2}:?\d{2})?)\s+(\S+)\s+(.*)$/.exec(line);
        const t = m ? m[1] : '';
        const body = m ? m[3] : line;
        const low = body.toLowerCase();
        const level = /error|failed|fatal|exception|panic|traceback|refused/.test(low)
          ? 'err'
          : /\bwarn|deprecated|timeout|retry\b/.test(low)
            ? 'warn'
            : 'info';
        return { t, level, msg: redact(body).slice(0, 400) };
      });

    return { host: name, available: true, source: src, items };
  }

  // ---------------- 断联记录（Prometheus up 序列 + 内核链路事件） ----------------

  /**
   * 断联记录：Prometheus 60s 一个 up 采样点，连续为 0 的点拼成一次断联。
   * 同一时间段所有节点都掉 → 整站断网（宽带/路由器）；只有这一台掉 → 单机失联。
   * 5 分钟以内的只算「短闪断」；秒级抖动看 journalctl 的 Link Down/Up（netLinks）。
   */
  async hostOutages(host: string, days = 7): Promise<Record<string, unknown>> {
    const name = String(host || '').trim();
    const span = Math.min(Math.max(Number(days) || 7, 1), 30);
    // 7 天区间的结果变化很慢，但每次要打 Prometheus 区间查询 + 内核链路日志；缓存 5 分钟，
    // 同一台主机反复点开详情就不用再等（span 不同不共用缓存）。
    const ck = `${name}|${span}`;
    const hit = this.outCache.get(ck);
    if (hit && Date.now() - hit.t < 5 * 60 * 1000) return hit.v;
    const v = await this.computeHostOutages(name, span);
    this.outCache.set(ck, { t: Date.now(), v });
    return v;
  }

  private outCache = new Map<string, { t: number; v: Record<string, unknown> }>();

  private async computeHostOutages(name: string, span: number): Promise<Record<string, unknown>> {
    const to = Math.floor(Date.now() / 1000);
    const from = to - span * 86400;
    const step = span <= 7 ? 60 : 300;
    const pick = (expr: string) => this.gRange(expr, from, to, step);
    // 内核链路日志（netLinks 走 ssh/execFile）跟 Prometheus 查询并行，别串行等
    const linksP = this.netLinks(name, span).catch(
      () => [] as Array<{ dev: string; at: string; sec: number }>,
    );
    const [selfMap, all] = await Promise.all([
      pick(`up{instance="${name}"}`),
      pick('up{job="node"}'),
    ]);
    const self: Array<[number, number]> = selfMap[name] || [];
    if (!self.length) {
      return {
        host: name,
        days: span,
        available: false,
        summary: '这台主机没有探活数据，判断不了有没有断过',
        outages: [],
        blips: [],
        links: [],
      };
    }

    /** 所有节点按时间点的通断，用来区分「整站断网」和「只有这一台断」 */
    const byTs: Record<number, { total: number; down: number }> = {};
    Object.keys(all).forEach((h) => {
      all[h].forEach(([ts, v]) => {
        if (!byTs[ts]) byTs[ts] = { total: 0, down: 0 };
        byTs[ts].total += 1;
        if (v < 1) byTs[ts].down += 1;
      });
    });

    /** 连续为 0 的点合成一次断联 */
    const wins: Array<[number, number]> = [];
    let cur: [number, number] | null = null;
    for (const [ts, v] of self) {
      if (v < 1) {
        if (!cur) cur = [ts, ts];
        else cur[1] = ts;
      } else if (cur) {
        wins.push(cur);
        cur = null;
      }
    }
    if (cur) wins.push(cur);

    const fmt = (sec: number) =>
      new Intl.DateTimeFormat('zh-CN', {
        timeZone: 'Asia/Shanghai',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
      })
        .format(new Date(sec * 1000))
        .replace('/', '-');
    const durText = (min: number) => {
      if (min < 1) return '不到 1 分钟';
      if (min < 60) return `${Math.round(min)} 分钟`;
      const h = Math.floor(min / 60);
      const m = Math.round(min % 60);
      return m ? `${h} 小时 ${m} 分` : `${h} 小时`;
    };

    const rows: Array<{
      from: string;
      to: string;
      minutes: number;
      level: 'site' | 'host';
      text: string;
    }> = [];
    let totalMin = 0;
    wins.forEach(([a, b]) => {
      const min = Math.max(Math.round((b - a + step) / 60), 1);
      let site = false;
      for (let ts = a; ts <= b; ts += step) {
        const cell = byTs[ts];
        if (cell && cell.total >= 2 && cell.down >= cell.total) site = true;
      }
      rows.push({
        from: fmt(a),
        to: fmt(b),
        minutes: min,
        level: site ? 'site' : 'host',
        text: site
          ? `整站断网（每台机器同时失联，多半是宽带或路由器）：${durText(min)}`
          : `只有这台机器失联：${durText(min)}`,
      });
    });

    /** 5 分钟以内只算「短闪断」，别和大段断网混在一起吓人 */
    const outages = rows.filter((r) => r.minutes >= 5);
    outages.forEach((r) => {
      totalMin += r.minutes;
    });
    const blips = rows
      .filter((r) => r.minutes < 5)
      .map((r) => ({ at: r.from, minutes: r.minutes, level: r.level }));
    outages.reverse();
    blips.reverse();

    /** 网口闪断：Prometheus 60 秒一个点，秒级抖动看不到，补一份内核链路事件（已在开头并行发起） */
    const links = await linksP;

    const head = outages.length
      ? `近 ${span} 天断联 ${outages.length} 次，累计 ${durText(totalMin)}`
      : `近 ${span} 天没有长时间断联`;
    const blipText = blips.length ? `；另有 ${blips.length} 次短闪断（不到 5 分钟）` : '';
    const linkText = links.length ? `；网口链路闪断 ${links.length} 次` : '';
    return {
      host: name,
      days: span,
      available: true,
      summary: head + blipText + linkText,
      outages,
      blips,
      links,
    };
  }

  /** 内核网口 Down/Up 事件，拼成「哪块网口、什么时候、断了多久」 */
  private async netLinks(
    host: string,
    days: number,
  ): Promise<Array<{ dev: string; at: string; sec: number }>> {
    if (!HOST_REMOTE[host]) return [];
    const raw = await this.onHost(
      host,
      `journalctl -k --since "${days} days ago" --no-pager -o short-iso 2>/dev/null | grep -E "Link is (Down|Up)" | tail -60`,
    );
    const out: Array<{ dev: string; at: string; sec: number }> = [];
    const pend: Record<string, number> = {};
    const fmt = (iso: string) => {
      const m = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})/.exec(iso || '');
      return m ? `${m[2]}-${m[3]} ${m[4]}:${m[5]}` : '';
    };
    raw.split('\n').forEach((line) => {
      const t = /^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})/.exec(line);
      const k = /(\S+?):\s+Link is (Down|Up)/.exec(line);
      if (!t || !k) return;
      const dev = String(k[1].split(':').pop());
      const at = Math.floor(new Date(t[1]).getTime() / 1000);
      if (k[2] === 'Down') {
        pend[dev] = at;
      } else if (pend[dev]) {
        out.push({ dev, at: fmt(t[1]), sec: Math.max(at - pend[dev], 1) });
        delete pend[dev];
      }
    });
    Object.keys(pend).forEach((dev) =>
      out.push({ dev, at: fmt(new Date(pend[dev] * 1000).toISOString()), sec: 0 }),
    );
    return out.reverse().slice(0, 20);
  }

  // ---------------- 日志自动分析 ----------------

  private anaCache = new Map<string, { t: number; v: Record<string, unknown> }>();

  /** 抹掉数字 / 十六进制 / IP / 多余空白，把同类日志归成一条签名 */
  private normLogMsg(msg: string): string {
    return String(msg || '')
      .replace(/\b(?:[0-9a-f]{2}[:-]){5}[0-9a-f]{2}\b/gi, '<mac>')
      .replace(/\b\d{1,3}(?:\.\d{1,3}){3}\b/g, '<ip>')
      .replace(/\b0x[0-9a-f]+\b/gi, '<hex>')
      .replace(/\b[0-9a-f]{8,}\b/gi, '<hex>')
      .replace(/\b\d+(?:\.\d+)?\b/g, '#')
      .replace(/\s+/g, ' ')
      .trim();
  }

  /** 过长的签名截短，用在 summary 里读起来不费劲；内核防火墙日志截到 IN= 之前 */
  private shortSig(sig: string, n = 44): string {
    let s = String(sig || '');
    const k = s.indexOf(' IN=');
    if (k > 0) s = s.slice(0, k);
    s = s.replace(/:\s*$/, '');
    return s.length > n ? s.slice(0, n) + '…' : s;
  }

  /**
   * 日志自动分析：取近 N 小时 journalctl 的 warning 及以上级别日志（最多 500 行），
   * 按「来源 + 归一化消息」聚合 → 一句结论 + Top 5 问题 + DeepSeek 的一句话解读。
   * 结果缓存 5 分钟（AI 调用慢，同一台主机反复打开不重复打）。
   */
  async logsAnalysis(host: string, hours = 24): Promise<Record<string, unknown>> {
    const name = String(host || '').trim();
    if (!name) throw new BadRequestException('缺少主机名');
    const h = Math.min(Math.max(Number(hours) || 24, 1), 168);
    const ck = `${name}|${h}`;
    const hit = this.anaCache.get(ck);
    if (hit && Date.now() - hit.t < 5 * 60 * 1000) return hit.v;

    if (!HOST_REMOTE[name]) {
      return {
        host: name,
        hours: h,
        available: false,
        summary: '这台主机还没接入 shell，没法分析日志',
        total: 0,
        err: 0,
        warn: 0,
        top: [],
        ai: '',
      };
    }

    const raw = await this.onHost(
      name,
      `journalctl -p warning --since "${h} hours ago" --no-pager -o short-iso -n 500 2>/dev/null`,
    );
    const lines = raw.split('\n').filter((l) => l.trim() && !/^-- /i.test(l.trim()));

    type Agg = { sig: string; count: number; err: number; sample: string; last: string };
    const map = new Map<string, Agg>();
    let err = 0;
    let warn = 0;
    lines.forEach((line) => {
      const m = /^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:[+-]\d{2}:?\d{2})?)\s+(\S+)\s+(.*)$/.exec(line);
      const t = m ? m[1] : '';
      const body = m ? m[3] : line;
      // sshd[843981]: error: ... → 来源=sshd，消息=error: ...
      const sm = /^([^\s:[\]]+)(?:\[\d+\])?:\s*(.*)$/.exec(body);
      const src = sm ? sm[1] : '';
      const msg = sm ? sm[2] : body;
      const isErr = /error|fail|fatal|panic|crit|traceback|exception|refused|killed|oom|segfault/i.test(msg);
      if (isErr) err += 1;
      else warn += 1;
      const sig = ((src ? src + ': ' : '') + this.normLogMsg(msg)).slice(0, 120);
      const hhmm = t ? t.slice(11, 16) : '';
      const e = map.get(sig);
      if (e) {
        e.count += 1;
        if (isErr) e.err += 1;
        if (hhmm) e.last = hhmm;
      } else {
        map.set(sig, {
          sig,
          count: 1,
          err: isErr ? 1 : 0,
          sample: redact(msg).slice(0, 200),
          last: hhmm,
        });
      }
    });

    const top = Array.from(map.values())
      .sort((a, b) => b.count - a.count)
      .slice(0, 5);
    const total = lines.length;
    let summary: string;
    if (!total) {
      summary = `近 ${h} 小时没有 warning / error 级别的日志，没发现异常`;
    } else {
      summary = `近 ${h} 小时共 ${total} 条告警（错误 ${err} · 警告 ${warn}）；最多的是 ${this.shortSig(top[0].sig)}（${top[0].count} 次）`;
      if (top[0].last) summary += `，最近 ${top[0].last}`;
      if (total >= 500) summary += '（最多取最近 500 条）';
    }

    let ai = '';
    if (total > 0 && process.env.DEEPSEEK_API_KEY) {
      try {
        ai = await this.aiLogInsight(name, h, top, total, err, warn);
      } catch {
        ai = '';
      }
    }

    const out: Record<string, unknown> = {
      host: name,
      hours: h,
      available: true,
      total,
      err,
      warn,
      top,
      summary,
      ai,
      generated_at: new Date().toISOString(),
    };
    this.anaCache.set(ck, { t: Date.now(), v: out });
    return out;
  }

  /** 让 DeepSeek 看一眼聚合结果给一句人话解读（失败/没配 Key 返回空串，不影响规则结论） */
  private async aiLogInsight(
    host: string,
    hours: number,
    top: Array<{ sig: string; count: number; sample: string }>,
    total: number,
    err: number,
    warn: number,
  ): Promise<string> {
    const key = process.env.DEEPSEEK_API_KEY || '';
    if (!key) return '';
    const base = (process.env.DEEPSEEK_BASE_URL || 'https://api.deepseek.com/v1').replace(/\/+$/, '');
    const model = process.env.AI_MODEL || 'deepseek-chat';
    const digest = top.map((t) => `- [${t.count} 次] ${t.sig}（样例：${t.sample}）`).join('\n');
    const prompt =
      `你是服务器运维助手。主机「${host}」最近 ${hours} 小时的 journalctl 告警聚合如下` +
      `（warning/error 共 ${total} 条，其中错误 ${err}、警告 ${warn}）：\n${digest}\n` +
      `请用简体中文给出一句不超过 70 字的分析：说明了什么问题、是否需要处理。不要复述原始日志、不要分点。`;

    const ctl = new AbortController();
    const timer = setTimeout(() => ctl.abort(), 20000);
    try {
      const res = await fetch(base + '/chat/completions', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Authorization: 'Bearer ' + key },
        body: JSON.stringify({
          model,
          messages: [{ role: 'user', content: prompt }],
          // deepseek-v4-flash 是推理模型：token 先给 reasoning_content 用，预算太小 content 会是空串
          max_tokens: 800,
          temperature: 0.2,
        }),
        signal: ctl.signal,
      });
      if (!res.ok) return '';
      const j = (await res.json()) as { choices?: Array<{ message?: { content?: string } }> };
      return String(j?.choices?.[0]?.message?.content || '').trim().slice(0, 300);
    } finally {
      clearTimeout(timer);
    }
  }

  // ---------------- 设备 ----------------

  /** 每次带 token 的调用都刷新一次设备心跳；同名设备复用，不重复插行 */
  async touchDevice(userId: number, name: string, ip: string): Promise<number | null> {
    const devName = (name || '').trim();
    if (!devName) return null;
    const [rows] = await db.query(
      'SELECT id FROM hub_devices WHERE user_id = ? AND name = ? AND revoked = 0 ORDER BY id DESC LIMIT 1',
      [userId, devName],
    );
    const hit = (rows as Array<Record<string, unknown>>)[0];
    if (hit) {
      const id = Number(hit.id);
      await db.query('UPDATE hub_devices SET last_seen_at = NOW(), last_ip = ? WHERE id = ?', [ip, id]);
      return id;
    }
    const [r] = await db.query(
      'INSERT INTO hub_devices (user_id, name, platform, last_seen_at, last_ip) VALUES (?,?,?,NOW(),?)',
      [userId, devName, 'app', ip],
    );
    return Number((r as { insertId: number }).insertId);
  }

  async devices(): Promise<Array<Record<string, unknown>>> {
    const [rows] = await db.query(
      'SELECT id, user_id, name, platform, created_at, last_seen_at, last_ip, revoked FROM hub_devices ORDER BY last_seen_at DESC',
    );
    return rows as Array<Record<string, unknown>>;
  }

  // ---------------- 推送设置 ----------------

  async getPush(userId: number): Promise<PushSettings> {
    const [rows] = await db.query('SELECT push_json FROM hub_user_settings WHERE user_id = ?', [userId]);
    const row = (rows as Array<Record<string, unknown>>)[0];
    if (!row || !row.push_json) return { ...PUSH_DEFAULTS };
    try {
      const raw = row.push_json;
      const obj = typeof raw === 'string' ? JSON.parse(raw) : raw;
      return { ...PUSH_DEFAULTS, ...(obj as Partial<PushSettings>) };
    } catch {
      return { ...PUSH_DEFAULTS };
    }
  }

  async setPush(userId: number, patch: Record<string, unknown>): Promise<PushSettings> {
    const cur = await this.getPush(userId);
    const next: PushSettings = {
      enabled: patch.enabled != null ? !!patch.enabled : cur.enabled,
      human: patch.human != null ? !!patch.human : cur.human,
      pending: patch.pending != null ? !!patch.pending : cur.pending,
      quiet_start:
        patch.quiet_start != null ? String(patch.quiet_start).slice(0, 5) : cur.quiet_start,
      quiet_end: patch.quiet_end != null ? String(patch.quiet_end).slice(0, 5) : cur.quiet_end,
    };
    await db.query(
      `INSERT INTO hub_user_settings (user_id, push_json) VALUES (?, ?)
       ON DUPLICATE KEY UPDATE push_json = VALUES(push_json)`,
      [userId, JSON.stringify(next)],
    );
    return next;
  }
}
