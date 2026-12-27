#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
汇控 HK 系列数字量输入输出模块（RJ45 版）· Modbus TCP 网关服务

设备侧：标准 Modbus TCP，默认 192.168.0.7:8234，4 入 4 出（继电器）
本服务：把 Modbus 包成 HTTP，给 DOO App / 面板调用；单连接独占（设备只允许 3 个客户端）

接口
  GET  /health              → {"ok":true}
  GET  /io/status           → {"online":true,"inputs":[0,1,0,0],"outputs":[0,0,1,0],"ts":...}
  POST /io/output           → body {"ch":1,"on":true}   控制某一通道
  POST /io/all              → body {"on":false}         全开/全关

部署
  /opt/io-service/io_service.py，systemd 常驻，监听 0.0.0.0:8097
  环境变量：IO_HOST / IO_PORT / IO_UNIT / IO_CHANNELS / LISTEN_PORT / IO_TIMEOUT / IO_TOKEN
  改网段：先让设备与宿主同网段（设备默认 192.168.0.7，用汇控测试软件改 IP 或给宿主加同段地址）

零第三方依赖：Modbus TCP 帧自己拼，盒子上不用装 pymodbus。
"""
import json
import os
import socket
import struct
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

IO_HOST = os.environ.get("IO_HOST", "192.168.0.7")
IO_PORT = int(os.environ.get("IO_PORT", "8234"))
IO_UNIT = int(os.environ.get("IO_UNIT", "1"))
IO_CHANNELS = int(os.environ.get("IO_CHANNELS", "4"))
LISTEN_PORT = int(os.environ.get("LISTEN_PORT", "8097"))
IO_TIMEOUT = float(os.environ.get("IO_TIMEOUT", "2.0"))
IO_TOKEN = os.environ.get("IO_TOKEN", "")  # 可选：内网免鉴权，留空即不校验


class ModbusError(Exception):
    pass


class ModbusTcp:
    """最小 Modbus TCP 客户端：保持一条长连接，失败自动重连"""

    def __init__(self, host, port, unit=1, timeout=2.0):
        self.host, self.port, self.unit, self.timeout = host, port, unit, timeout
        self.sock = None
        self.tid = 0
        self.lock = threading.Lock()

    # ---------- 传输层 ----------
    def _connect(self):
        s = socket.create_connection((self.host, self.port), timeout=self.timeout)
        s.settimeout(self.timeout)
        s.setsockopt(socket.IPPROTO_TCP, socket.TCP_NODELAY, 1)
        self.sock = s

    def _close(self):
        if self.sock:
            try:
                self.sock.close()
            except OSError:
                pass
        self.sock = None

    def _recv_exact(self, n):
        buf = b""
        while len(buf) < n:
            chunk = self.sock.recv(n - len(buf))
            if not chunk:
                raise ModbusError("连接被对端关闭")
            buf += chunk
        return buf

    def request(self, pdu, retry=True):
        with self.lock:
            self.tid = (self.tid + 1) & 0xFFFF
            frame = struct.pack(">HHHB", self.tid, 0, len(pdu) + 1, self.unit) + pdu
            try:
                if self.sock is None:
                    self._connect()
                self.sock.sendall(frame)
                head = self._recv_exact(7)
                tid, proto, length, unit = struct.unpack(">HHHB", head)
                body = self._recv_exact(length - 1)
                if tid != self.tid:
                    raise ModbusError("事务号不匹配")
                if body and body[0] & 0x80:
                    code = body[1] if len(body) > 1 else 0
                    raise ModbusError("Modbus 异常码 0x%02X" % code)
                return body
            except (OSError, ModbusError) as e:
                self._close()
                if retry:
                    try:
                        self._connect()
                        return self.request(pdu, retry=False)
                    except (OSError, ModbusError) as e2:
                        raise ModbusError("重连后仍失败: %s" % e2)
                raise ModbusError(str(e))

    # ---------- 应用层 ----------
    def read_discrete_inputs(self, start, count):
        body = self.request(struct.pack(">BHH", 0x02, start, count))
        nbytes = body[1]
        bits = int.from_bytes(body[2:2 + nbytes], "little")
        return [(bits >> i) & 1 for i in range(count)]

    def read_coils(self, start, count):
        body = self.request(struct.pack(">BHH", 0x01, start, count))
        nbytes = body[1]
        bits = int.from_bytes(body[2:2 + nbytes], "little")
        return [(bits >> i) & 1 for i in range(count)]

    def write_coil(self, addr, on):
        val = 0xFF00 if on else 0x0000
        self.request(struct.pack(">BHH", 0x05, addr, val))


mb = ModbusTcp(IO_HOST, IO_PORT, IO_UNIT, IO_TIMEOUT)
state = {"online": False, "error": "", "at": 0}


def read_status():
    inputs = mb.read_discrete_inputs(0, IO_CHANNELS)
    outputs = mb.read_coils(0, IO_CHANNELS)
    state.update(online=True, error="", at=time.time())
    return {
        "online": True,
        "inputs": inputs,
        "outputs": outputs,
        "channels": IO_CHANNELS,
        "ts": int(time.time()),
    }


class Handler(BaseHTTPRequestHandler):
    server_version = "io-service/1.0"
    protocol_version = "HTTP/1.1"

    # ---------- 工具 ----------
    def _send(self, code, obj):
        data = json.dumps(obj, ensure_ascii=False).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(data)))
        self.send_header("Access-Control-Allow-Origin", "*")
        self.end_headers()
        try:
            self.wfile.write(data)
        except OSError:
            pass

    def _body(self):
        n = int(self.headers.get("Content-Length") or 0)
        if not n:
            return {}
        try:
            return json.loads(self.rfile.read(n).decode() or "{}")
        except (ValueError, OSError):
            return {}

    def _authed(self):
        if not IO_TOKEN:
            return True
        return (self.headers.get("x-io-token") or "") == IO_TOKEN

    def log_message(self, fmt, *args):
        print("%s %s" % (time.strftime("%H:%M:%S"), fmt % args), flush=True)

    # ---------- 路由 ----------
    def do_GET(self):
        path = self.path.split("?")[0].rstrip("/") or "/"
        if path == "/health":
            return self._send(200, {"ok": True, "device": "%s:%s" % (IO_HOST, IO_PORT)})
        if path == "/io/status":
            if not self._authed():
                return self._send(401, {"code": 401, "message": "token 无效"})
            try:
                return self._send(200, read_status())
            except Exception as e:
                state.update(online=False, error=str(e), at=time.time())
                return self._send(200, {
                    "online": False, "error": str(e), "inputs": [], "outputs": [],
                    "channels": IO_CHANNELS, "ts": int(time.time()),
                })
        return self._send(404, {"code": 404, "message": "not found"})

    def do_POST(self):
        path = self.path.split("?")[0].rstrip("/") or "/"
        if not self._authed():
            return self._send(401, {"code": 401, "message": "token 无效"})
        body = self._body()

        try:
            if path == "/io/output":
                ch = int(body.get("ch", 0))
                on = bool(body.get("on", False))
                if not (1 <= ch <= IO_CHANNELS):
                    return self._send(400, {"code": 400, "message": "ch 超出范围 1..%d" % IO_CHANNELS})
                mb.write_coil(ch - 1, on)
                return self._send(200, {"code": 200, "data": read_status()})

            if path == "/io/all":
                on = bool(body.get("on", False))
                for i in range(IO_CHANNELS):
                    mb.write_coil(i, on)
                return self._send(200, {"code": 200, "data": read_status()})
        except Exception as e:
            state.update(online=False, error=str(e), at=time.time())
            return self._send(200, {"code": 502, "message": "设备通讯失败: %s" % e})

        return self._send(404, {"code": 404, "message": "not found"})


def main():
    srv = ThreadingHTTPServer(("0.0.0.0", LISTEN_PORT), Handler)
    print("io-service 启动：设备 %s:%s unit=%s ch=%s → HTTP :%d"
          % (IO_HOST, IO_PORT, IO_UNIT, IO_CHANNELS, LISTEN_PORT), flush=True)
    # 开机先探一次，日志里能立刻看到设备在不在
    try:
        print("设备探测：%s" % json.dumps(read_status(), ensure_ascii=False), flush=True)
    except Exception as e:
        print("设备探测失败：%s" % e, flush=True)
    srv.serve_forever()


if __name__ == "__main__":
    main()
