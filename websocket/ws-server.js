/**
 * DOO WebSocket 推送服务 (Node.js 版)
 * 替代 PHP Workerman 版，更稳定
 *
 * 鉴权：客户端连接后必须发送
 *   { type: 'auth', userId: <用户ID>, token: <users.auth_token> }
 * 服务端查库校验 users.id + users.auth_token 匹配后才注册该 userId，
 * 禁止裸 userId 认领（旧实现任何人可冒充任意用户）。
 */
const WebSocket = require('ws');
const mysql = require('mysql2/promise');
const http = require('http');

const WS_PORT = parseInt(process.env.WS_PORT || '1884', 10);
const API_PORT = parseInt(process.env.WS_API_PORT || '1885', 10);
const PING_INTERVAL = 8000; // 8秒心跳
const AUTH_TIMEOUT = 15000; // 连接后 15 秒内未鉴权则断开
const MAX_PENDING = 100; // 单用户离线内存缓存上限

const userConnections = new Map();
const pendingMessages = new Map();

// 数据库配置：一律从环境变量读取，不在源码里留任何默认密码。
// 启动示例（Linux）：
//   DB_HOST=localhost DB_USER=root DB_PASS=your_pass DB_NAME=doo-app node ws-server.js
// Windows PowerShell：
//   $env:DB_PASS='your_pass'; node ws-server.js
const DB_PASS = process.env.DB_PASS;
if (!DB_PASS) {
    console.error('[ws-server] 缺少环境变量 DB_PASS，拒绝启动。请先设置后重试。');
    process.exit(1);
}
const dbConfig = {
    host: process.env.DB_HOST || 'localhost',
    user: process.env.DB_USER || 'root',
    password: DB_PASS,
    database: process.env.DB_NAME || 'doo-app',
    charset: 'utf8mb4'
};

/** 安全发送：连接已关闭时静默忽略，避免抛错 */
function safeSend(ws, payload) {
    if (!ws || ws.readyState !== WebSocket.OPEN) return false;
    try {
        ws.send(JSON.stringify(payload));
        return true;
    } catch (e) {
        return false;
    }
}

/** 校验 users.id + users.auth_token 是否匹配；查询失败按鉴权失败处理 */
async function verifyUserToken(userId, token) {
    let conn;
    try {
        conn = await mysql.createConnection(dbConfig);
        const [rows] = await conn.execute(
            'SELECT id FROM users WHERE id = ? AND auth_token = ? LIMIT 1',
            [userId, token]
        );
        return rows.length > 0;
    } catch (e) {
        console.error(`[鉴权] 查询失败: ${e.message}`);
        return false;
    } finally {
        if (conn) {
            try { await conn.end(); } catch (e) {}
        }
    }
}

const wss = new WebSocket.Server({ port: WS_PORT });

wss.on('connection', (ws) => {
    ws.userId = null;
    ws.alive = true;

    // 未鉴权的连接不允许长期占用
    ws.authTimer = setTimeout(() => {
        if (!ws.userId) {
            console.log('[超时] 连接未鉴权，关闭');
            ws.close(4008, 'auth timeout');
        }
    }, AUTH_TIMEOUT);

    ws.on('message', (data) => {
        let msg;
        try {
            msg = JSON.parse(data.toString());
        } catch (e) {
            safeSend(ws, { type: 'error', message: 'invalid message' });
            return;
        }
        handleMessage(ws, msg).catch((e) => {
            console.error(`[处理消息] 失败: ${e.message}`);
        });
    });

    ws.on('close', () => {
        if (ws.authTimer) {
            clearTimeout(ws.authTimer);
            ws.authTimer = null;
        }
        if (ws.userId) {
            // 仅当映射仍指向本连接时才移除，避免顶号时旧连接关闭误删新连接
            if (userConnections.get(ws.userId) === ws) {
                userConnections.delete(ws.userId);
                console.log(`[断开] userId=${ws.userId}`);
            }
        }
    });

    ws.on('error', () => {});
});

// 定时心跳：发送 JSON ping，等客户端回复 pong
const pingTimer = setInterval(() => {
    wss.clients.forEach(ws => {
        if (!ws.alive) {
            console.log(`[超时] 关闭无响应连接`);
            ws.terminate();
            return;
        }
        ws.alive = false;
        safeSend(ws, { type: 'ping' });
    });
}, PING_INTERVAL);

wss.on('close', () => clearInterval(pingTimer));

async function handleMessage(ws, msg) {
    switch (msg.type) {
        case 'auth': {
            const userId = String(msg.userId || '').trim();
            const token = String(msg.token || '').trim();
            if (!userId || !token) {
                safeSend(ws, { type: 'auth_result', success: false, message: '缺少 userId 或 token' });
                try { ws.close(4001, 'auth required'); } catch (e) {}
                return;
            }
            const ok = await verifyUserToken(userId, token);
            if (!ok) {
                safeSend(ws, { type: 'auth_result', success: false, message: '鉴权失败' });
                console.log(`[鉴权失败] userId=${userId}`);
                try { ws.close(4001, 'auth failed'); } catch (e) {}
                return;
            }
            if (ws.authTimer) {
                clearTimeout(ws.authTimer);
                ws.authTimer = null;
            }

            // 同 userId 顶号
            const old = userConnections.get(userId);
            if (old && old !== ws) {
                safeSend(old, { type: 'kick' });
                try { old.close(); } catch (e) {}
            }
            userConnections.set(userId, ws);
            ws.userId = userId;
            ws.alive = true;
            safeSend(ws, { type: 'auth_result', success: true });
            console.log(`[认证] userId=${userId}`);

            // 发送离线缓存消息
            const pending = pendingMessages.get(userId);
            if (pending && pending.length) {
                pending.forEach(payload => safeSend(ws, payload));
                pendingMessages.delete(userId);
                console.log(`[缓存] userId=${userId} ${pending.length}条消息已送达`);
            }

            // 发送最新公告
            try {
                const conn = await mysql.createConnection(dbConfig);
                try {
                    const [rows] = await conn.execute(
                        'SELECT title, content FROM announcements ORDER BY id DESC LIMIT 3'
                    );
                    for (const row of rows) {
                        safeSend(ws, {
                            type: 'announcement',
                            title: row.title,
                            content: row.content ? row.content.substring(0, 80) : ''
                        });
                    }
                } finally {
                    await conn.end();
                }
            } catch (e) {
                console.log(`[公告] 查询失败: ${e.message}`);
            }
            break;
        }

        case 'ping':
            // 客户端主动心跳：回复 pong 并保持连接活性
            ws.alive = true;
            safeSend(ws, { type: 'pong' });
            break;

        case 'pong':
            ws.alive = true;
            break;

        default:
            console.log(`[未知] type=${msg.type}`);
    }
}

// ===== 内部 HTTP 推送 API（仅监听 127.0.0.1） =====
const apiServer = http.createServer((req, res) => {
    res.setHeader('Access-Control-Allow-Origin', '*');
    res.setHeader('Content-Type', 'application/json');

    if (req.method !== 'POST') {
        res.writeHead(405);
        res.end(JSON.stringify({ code: 405, msg: 'Method not allowed' }));
        return;
    }

    let body = '';
    req.on('data', chunk => body += chunk);
    req.on('end', () => {
        try {
            const data = JSON.parse(body);
            const userId = String(data.userId || '');
            const payload = data.data;

            if (!userId || !payload) {
                res.writeHead(400);
                res.end(JSON.stringify({ code: 400, msg: '缺少 userId 或 data' }));
                return;
            }

            const ws = userConnections.get(userId);
            if (ws && ws.readyState === WebSocket.OPEN) {
                ws.send(JSON.stringify(payload));
                console.log(`[推送] 发送给 userId=${userId}`);
                res.end(JSON.stringify({ code: 200, msg: '已发送', delivered: true }));
            } else {
                if (!pendingMessages.has(userId)) pendingMessages.set(userId, []);
                const queue = pendingMessages.get(userId);
                if (queue.length >= MAX_PENDING) queue.shift(); // 超限丢最旧的
                queue.push(payload);
                console.log(`[推送] userId=${userId} 离线，已缓存`);
                res.end(JSON.stringify({ code: 200, msg: '用户离线，已缓存', delivered: false }));
            }
        } catch (e) {
            res.writeHead(400);
            res.end(JSON.stringify({ code: 400, msg: e.message }));
        }
    });
});

apiServer.listen(API_PORT, '127.0.0.1');
console.log(`DOO WebSocket 服务 (Node.js)`);
console.log(`端口: ${WS_PORT}`);
console.log(`心跳: ${PING_INTERVAL}ms`);
console.log(`API: http://127.0.0.1:${API_PORT}`);
