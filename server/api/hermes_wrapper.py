#!/usr/bin/env python3
"""Hermes HTTP wrapper - PHP 通过 curl 调用的聊天代理"""
import json, subprocess, sys, http.server, urllib.parse

class Handler(http.server.BaseHTTPRequestHandler):
    def do_POST(self):
        length = int(self.headers.get('Content-Length', 0))
        body = self.rfile.read(length) if length else b'{}'
        try:
            data = json.loads(body)
            msg = (data.get('messages') or [{}])[0].get('content', '') or data.get('message', '')
        except Exception:
            msg = ''

        if not msg:
            self.send_json({'code': 400, 'message': '请输入问题'})
            return

        try:
            safe = msg.replace("'", "'\\''")
            result = subprocess.run(
                ['hermes', '-z', msg, '--cli'],
                capture_output=True, text=True, timeout=60
            )
            reply = result.stdout.strip()
            if reply:
                self.send_json({'code': 200, 'data': {'reply': reply}})
            else:
                self.send_json({'code': 500, 'message': 'Hermes 无响应'})
        except Exception as e:
            self.send_json({'code': 500, 'message': str(e)})

    def do_GET(self):
        self.send_json({'status': 'running'})

    def send_json(self, data):
        data = json.dumps(data, ensure_ascii=False).encode()
        self.send_response(200)
        self.send_header('Content-Type', 'application/json; charset=utf-8')
        self.send_header('Content-Length', str(len(data)))
        self.end_headers()
        self.wfile.write(data)

if __name__ == '__main__':
    port = int(sys.argv[1]) if len(sys.argv) > 1 else 3003
    server = http.server.HTTPServer(('127.0.0.1', port), Handler)
    print(f'Hermes wrapper listening on {port}')
    server.serve_forever()
