/**
 * 零依赖最小 Redis 客户端（只给限流用）：
 * - 仅支持 RESP 基础类型解析与单连接 FIFO 命令队列（INCR/EXPIRE/GET/TTL/DEL/EVAL/PING）。
 * - 每条命令自带超时（调用方按 200ms 传）；连接失败 / 超时 / 协议错误一律 reject，
 *   由调用方回退内存计数，绝不抛未处理异常。
 * - 连接只指向 REDIS_HOST（默认 127.0.0.1），不对外暴露。
 */
import * as net from 'net';

export type RespValue = string | number | null | RespValue[];

export interface RedisLiteOptions {
  host?: string;
  port?: number;
}

interface Pending {
  resolve: (v: RespValue) => void;
  reject: (e: Error) => void;
  timer: NodeJS.Timeout;
}

interface Parsed {
  value: RespValue;
  error?: string;
  next: number;
}

function parseAt(buf: Buffer, offset: number): Parsed | null {
  if (offset >= buf.length) return null;
  const lineEnd = buf.indexOf('\r\n', offset);
  if (lineEnd === -1) return null;
  const prefix = String.fromCharCode(buf[offset]);
  const line = buf.toString('utf8', offset + 1, lineEnd);
  if (prefix === '+') return { value: line, next: lineEnd + 2 };
  if (prefix === '-') return { value: null, error: line, next: lineEnd + 2 };
  if (prefix === ':') return { value: Number(line), next: lineEnd + 2 };
  if (prefix === '$') {
    const len = Number(line);
    if (!Number.isFinite(len)) throw new Error('bad RESP bulk length');
    if (len < 0) return { value: null, next: lineEnd + 2 };
    const start = lineEnd + 2;
    if (buf.length < start + len + 2) return null;
    return { value: buf.toString('utf8', start, start + len), next: start + len + 2 };
  }
  if (prefix === '*') {
    const n = Number(line);
    if (!Number.isFinite(n)) throw new Error('bad RESP array length');
    if (n < 0) return { value: null, next: lineEnd + 2 };
    let cur = lineEnd + 2;
    const arr: RespValue[] = [];
    for (let i = 0; i < n; i++) {
      const r = parseAt(buf, cur);
      if (!r) return null;
      if (r.error) return r;
      arr.push(r.value);
      cur = r.next;
    }
    return { value: arr, next: cur };
  }
  throw new Error(`bad RESP prefix: ${prefix}`);
}

function encode(args: Array<string | number>): Buffer {
  const parts: string[] = [`*${args.length}\r\n`];
  for (const a of args) {
    const s = String(a);
    parts.push(`$${Buffer.byteLength(s)}\r\n${s}\r\n`);
  }
  return Buffer.from(parts.join(''));
}

export class RedisLite {
  private readonly host: string;
  private readonly port: number;
  private socket: net.Socket | null = null;
  private connecting: Promise<net.Socket> | null = null;
  private buffer: Buffer = Buffer.alloc(0);
  private pending: Pending[] = [];

  constructor(opts: RedisLiteOptions = {}) {
    this.host = (opts.host || '127.0.0.1').trim();
    this.port = Number(opts.port) || 6379;
  }

  command(args: Array<string | number>, timeoutMs = 200): Promise<RespValue> {
    const deadline = Date.now() + timeoutMs;
    return this.connect(Math.max(1, deadline - Date.now())).then(
      (sock) =>
        new Promise<RespValue>((resolve, reject) => {
          const remain = Math.max(1, deadline - Date.now());
          const timer = setTimeout(() => {
            this.fail(new Error('redis command timeout'));
          }, remain);
          this.pending.push({ resolve, reject, timer });
          try {
            sock.write(encode(args));
          } catch (e) {
            this.fail(e instanceof Error ? e : new Error(String(e)));
          }
        }),
    );
  }

  close(): void {
    this.fail(new Error('redis client closed'));
  }

  private connect(timeoutMs: number): Promise<net.Socket> {
    if (this.socket && !this.socket.destroyed && this.socket.writable) {
      return Promise.resolve(this.socket);
    }
    if (this.connecting) return this.connecting;
    const p = new Promise<net.Socket>((resolve, reject) => {
      const sock = net.connect({ host: this.host, port: this.port });
      sock.setNoDelay(true);
      let settled = false;
      const timer = setTimeout(() => {
        if (settled) return;
        settled = true;
        this.connecting = null;
        sock.destroy();
        reject(new Error('redis connect timeout'));
      }, Math.max(1, timeoutMs));
      sock.once('connect', () => {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        this.connecting = null;
        this.socket = sock;
        this.buffer = Buffer.alloc(0);
        sock.on('data', (chunk: Buffer) => this.onData(chunk));
        sock.on('error', (e: Error) => {
          if (this.socket === sock) this.fail(e);
        });
        sock.on('close', () => {
          if (this.socket === sock) this.fail(new Error('redis connection closed'));
        });
        resolve(sock);
      });
      sock.once('error', (e: Error) => {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        this.connecting = null;
        reject(e);
      });
    });
    this.connecting = p;
    return p;
  }

  private onData(chunk: Buffer): void {
    this.buffer = Buffer.concat([this.buffer, chunk]);
    try {
      for (;;) {
        const res = parseAt(this.buffer, 0);
        if (!res) return;
        this.buffer = this.buffer.subarray(res.next);
        const p = this.pending.shift();
        if (!p) continue;
        clearTimeout(p.timer);
        if (res.error) p.reject(new Error(`redis error: ${res.error}`));
        else p.resolve(res.value);
      }
    } catch (e) {
      this.fail(e instanceof Error ? e : new Error(String(e)));
    }
  }

  private fail(err: Error): void {
    const sock = this.socket;
    this.socket = null;
    this.connecting = null;
    if (sock && !sock.destroyed) sock.destroy();
    this.buffer = Buffer.alloc(0);
    const pend = this.pending;
    this.pending = [];
    for (const p of pend) {
      clearTimeout(p.timer);
      p.reject(err);
    }
  }
}
