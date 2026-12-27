#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""本地假设备：模拟汇控 4入4出 Modbus TCP 从站，用于在没有真机时验证 io_service。

    python mock_device.py [port]
默认 15020。支持功能码 01/02/05（线圈、离散输入、写单线圈）。
"""
import socketserver
import struct
import sys
import threading

PORT = int(sys.argv[1]) if len(sys.argv) > 1 else 15020
CH = 4
coils = [0] * CH          # 输出状态（继电器）
inputs = [1, 0, 0, 1]     # 输入状态（模拟：1、4 路触发）
lock = threading.Lock()


class H(socketserver.BaseRequestHandler):
    def handle(self):
        while True:
            head = self.request.recv(7)
            if len(head) < 7:
                return
            tid, proto, length, unit = struct.unpack(">HHHB", head)
            pdu = self.request.recv(length - 1)
            if not pdu:
                return
            fc = pdu[0]
            with lock:
                if fc == 0x01:                      # 读线圈
                    start, count = struct.unpack(">HH", pdu[1:5])
                    bits = sum((coils[i] & 1) << i for i in range(start, min(start + count, CH)))
                    nbytes = (count + 7) // 8
                    body = bytes([fc, nbytes]) + bits.to_bytes(nbytes, "little")
                elif fc == 0x02:                    # 读离散输入
                    start, count = struct.unpack(">HH", pdu[1:5])
                    bits = sum((inputs[i] & 1) << i for i in range(start, min(start + count, CH)))
                    nbytes = (count + 7) // 8
                    body = bytes([fc, nbytes]) + bits.to_bytes(nbytes, "little")
                elif fc == 0x05:                    # 写单线圈
                    addr, val = struct.unpack(">HH", pdu[1:5])
                    if 0 <= addr < CH:
                        coils[addr] = 1 if val == 0xFF00 else 0
                    print("DO%d -> %d   (%s)" % (addr + 1, coils[addr], coils), flush=True)
                    body = pdu[:5]
                else:
                    body = bytes([fc | 0x80, 0x01])
            self.request.sendall(struct.pack(">HHHB", tid, 0, len(body) + 1, unit) + body)


class S(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True


if __name__ == "__main__":
    print("mock 设备监听 :%d  DI=%s DO=%s" % (PORT, inputs, coils), flush=True)
    S(("127.0.0.1", PORT), H).serve_forever()
