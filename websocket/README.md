# DOO WebSocket 推送服务

独立 Node 服务，负责私聊消息实时推送（App 端由 `utils/ws.js` 接入）。
未接入或连接断开时，App 仍有 5s / 10s 轮询兜底，不影响消息送达。

- WS 端口：`1884`（默认，`WS_PORT` 可改）——客户端连接
- 内部 HTTP 推送端口：`1885`（默认，`WS_API_PORT` 可改）——**仅监听 `127.0.0.1`**，供 PHP `server/api/messages.php` 使用

## 目录

| 文件 | 说明 |
|---|---|
| `ws-server.js` | 服务主程序（`ws` + `mysql2`） |
| `package.json` | 依赖（`ws`、`mysql2`）与启动脚本 |

## 安装与启动

```bash
cd websocket
npm install

# 必填 DB_PASS；其余可选
DB_HOST=localhost DB_USER=root DB_PASS=your_pass DB_NAME=doo-app node ws-server.js
```

Windows PowerShell：

```powershell
cd websocket
npm install
$env:DB_PASS='your_pass'; node ws-server.js
```

可选环境变量：`DB_HOST`（默认 `localhost`）、`DB_USER`（默认 `root`）、`DB_NAME`（默认 `doo-app`）、`WS_PORT`（默认 `1884`）、`WS_API_PORT`（默认 `1885`）。

### systemd 示例

```ini
[Unit]
Description=DOO WebSocket Server
After=network.target mysql.service

[Service]
Type=simple
WorkingDirectory=/path/to/doo/websocket
Environment=DB_HOST=localhost DB_USER=root DB_PASS=your_pass DB_NAME=doo-app
ExecStart=/usr/bin/node ws-server.js
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
```

### PM2 示例

```bash
pm2 start ws-server.js --name doo-ws --update-env
pm2 save
```

## 鉴权

旧实现仅凭 `{ type: 'auth', userId }` 注册，任何人可冒充任意用户；现改为**必须校验 `users.auth_token`**：

1. 客户端连接后发送
   ```json
   { "type": "auth", "userId": 123, "token": "<login.php 返回的 token，即 users.auth_token>" }
   ```
2. 服务端查库 `SELECT id FROM users WHERE id = ? AND auth_token = ? LIMIT 1`；
3. 匹配 → 回 `{ "type": "auth_result", "success": true }`，注册该用户并按需补发离线缓存，随后推送最新 3 条公告；
4. 不匹配/缺字段 → 回 `{ "type": "auth_result", "success": false }` 并关闭连接（close code 4001）；
5. 连接后 15 秒内未通过鉴权会被自动断开（close code 4008）；
6. 同一 `userId` 再次鉴权会向旧连接发 `{ "type": "kick" }` 并关闭旧连接（顶号）。

心跳：服务端每 8s 发 `{ "type": "ping" }`，客户端需回 `{ "type": "pong" }`，否则下一个周期断开；客户端也可主动发 `{ "type": "ping" }`，服务端回 `{ "type": "pong" }`。

## 内部推送 API（仅 127.0.0.1:1885）

`POST http://127.0.0.1:1885/`，Body：

```json
{ "userId": "123", "data": { "type": "message", "conversation_id": 7, "message": { ... } } }
```

- 用户在线：立即 `ws.send(JSON.stringify(data))`，返回 `delivered: true`；
- 用户离线：存入内存队列（每用户最多 100 条，超限丢最旧），下次鉴权成功后补发，返回 `delivered: false`；
- 该端口只监听本机回环，**不要通过 nginx 暴露到公网**；也建议防火墙阻止外网访问 1884/1885（外网走下面 wss 反代）。

`server/api/messages.php` 的 `action=send` 落库后调用该 API 推给接收方（connect 0.5s / 总超时 1.5s，失败静默，不影响发送）。

## nginx wss 反代要点

外网不要直连 1884，由 nginx 提供 wss（需已配置 TLS 证书）：

```nginx
location /doo/ws/ {
    proxy_pass http://127.0.0.1:1884/;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_read_timeout 120s;
}
```

要点：

- 必须带 `Upgrade` / `Connection "upgrade"` 和 `proxy_http_version 1.1`，否则握手失败；
- `proxy_read_timeout` 要大于服务端 8s 心跳间隔（120s 足够）；
- `proxy_pass` 末尾的 `/` 会剥掉 `/doo/ws/` 前缀（ws-server 不校验路径）。

对应 App 端 `utils/config.js` 配置改为：

```js
wsEnabled: true,
wsProtocol: 'wss',
wsPort: '443',
wsPath: '/doo/ws/',
```

（直连调试保持默认：`wsProtocol: 'ws'`、`wsPort: '1884'`、`wsPath: '/'`。）

## App 端接入

- 地址与开关集中在 `utils/config.js`：`wsEnabled`（总开关，置 `false` 即退回纯轮询）、`wsProtocol` / `wsHost` / `wsPort` / `wsPath`、`wsUrl`（getter）。
- `utils/ws.js`：`uni.connectSocket` + 鉴权 + 心跳（15s 主动 ping / 45s 无消息判失效）+ 指数退避重连（1s→30s，鉴权失败或被顶号后停止重连）+ 多页面共享单例。`onMessage(cb)` 返回取消订阅函数。
- `pages/chat/chat.vue`：收到当前会话 `message` 推送即时追加列表并标记已读；保留 5s 轮询，仅在 WS 未连接时执行。
- `pages/chat/conversations.vue`：收到任意 `message` 推送（300ms 合并）刷新会话列表/未读数；保留 10s 轮询，仅在 WS 未连接时执行。
- 登录 / 退出登录（`store/index.js`）：登录时 `ws.reset()`，退出时 `ws.disconnect()`。

## 本地自测

```bash
# 语法检查
node --check ws-server.js

# 启动（需要可连的 MySQL）
npm install
DB_PASS=your_pass node ws-server.js

# 另开终端，用 ws 客户端测试（websocket 目录下已装 ws）
node -e "
const WebSocket = require('ws');
const ws = new WebSocket('ws://127.0.0.1:1884');
ws.on('open', () => ws.send(JSON.stringify({ type: 'auth', userId: '1', token: 'REPLACE_WITH_REAL_TOKEN' })));
ws.on('message', d => console.log('recv', d.toString()));
"

# 模拟服务端推送（接收方需在线，或先缓存再鉴权收取）
curl -s -X POST http://127.0.0.1:1885 \
  -H 'Content-Type: application/json' \
  -d '{"userId":"2","data":{"type":"message","conversation_id":1,"message":{"id":1,"sender_id":1,"receiver_id":2,"content":"hi"}}}'
```

## 已知限制

- 离线队列与在线连接表都在**单进程内存**中：重启丢失，且不支持多实例水平扩展（多实例需要共享 Redis pub/sub）；
- 同一账号多端同时在线时只有最新一端能收推送（旧端被顶下线且不再自动重连，需重进页面/重启 App）；
- 消息仍以数据库为准，App 保留轮询兜底，WS 不可用不影响基本可用性。
