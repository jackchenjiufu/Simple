# DOO V3 Node 后端（NestJS）

线上运行目录：`/www/server/doo-node-v3`（`dist/` + `node_modules` + `.env`）。
本仓库是 TS 源码（git main），改逻辑只在这里改；`dist/` 被 `.gitignore` 忽略，不进 git。

## 版本说明（Nest 11 线）

- 本分支把 `@nestjs/common|core|platform-express` 从 `^10.4.15` 升到 `^11.2.15`（实装 11.2.15），传递依赖 express 5.2.1 / body-parser 2.4.0 / path-to-regexp 8.4.2 / router 2.3.0 / multer 2.5.0。
- **11.2.15 只是 11 线最新，不是 registry 最新**：npm dist-tags 为 `latest=12.7.6`、`legacy=11.2.15`。Nest 12 已经在前方，是否跟进 12 线另行决定（本分支只保证 11 线内最小跨度升级）。
- 依赖树从 159 包降到 138 包（移除 `@nuxtjs/opencollective`、`node-fetch` 等 Nest 10 附带包）；已用干净目录 `npm ci --omit=dev` 起临时实例验证运行期不 require 这些包（日志无 `MODULE_NOT_FOUND`）。
- Node 要求 ≥20（139 为 22.14.0）。

## 构建

```bash
PATH=/opt/node22/bin:$PATH npm run build     # tsc -p tsconfig.build.json → dist/
```

- TypeScript 锁定 **5.9.3**（`package.json` devDependencies 精确版本，不写 `^`）。版本漂移会让字节级验收失效，升级 TS 要单独走一个分支并重跑一次字节对比。
- 运行环境 Node 22（`/opt/node22/bin`）。
- **不要在本仓库改 `@nestjs/*` 版本**（Nest 11 升级单独在 `phase3/nest11` 分支做）。

## 合并门（merge gate）

合入 `main` 前必须在 139 上跑：

```bash
bash scripts/verify.sh
```

它按顺序做三件事，任一失败即 `VERIFY FAIL`（非 0 退出）：

1. **tsc build**：`npm run build`，`tsc` 报错直接失败。
2. **consistency**：`diff -rq dist /www/server/doo-node-v3/dist`，源码构建产物必须与线上运行目录逐文件一致（0 差异才 PASS）。分支尚未部署时可用 `ALLOW_DIFF=1 bash scripts/verify.sh`，此时差异只告警不判失败（仅供开发期自查，合并前必须以严格模式 0 差异通过）。
3. **smoke**：跑 `smoke_v3.sh`（默认 `/root/doo-v3-backups/smoke_v3.sh`，可用 `SMOKE=` 指定），默认打 `http://127.0.0.1:3100/api/v3`，可用 `BASE_URL=http://127.0.0.1:3101/api/v3` 指向临时实例。

合并流程：

- 分支上先 `ALLOW_DIFF=1 bash scripts/verify.sh` 自查（build 通过 + 冒烟 PASS）。
- 部署时：备份 `dist/` →（若 `package.json` 有变动，先在运行目录 `npm ci --omit=dev` 补装依赖并提前通知璐璐）→ `rsync -a src/dist/ → 运行目录 dist/` → `systemctl restart doo-node-v3` → 严格模式 `bash scripts/verify.sh` 必须 `VERIFY PASS`（0 差异 + SMOKE PASS）→ 运行目录 git 提交同步。
- 运行目录 `git init` 的基线只跟踪 `dist` 变化；`dist.bak-*` 不进 git、不删完整快照。

## 冒烟覆盖

`smoke_v3.sh`：GET site_info / carousels / articles / content / api_version，POST announcements（Nest 默认 201），GET admin_users 未鉴权应 401/403。改完 dist 必跑，全绿才准重启。

## 回归矩阵（87 条目 / 88 combos；口径见下）

`scripts/regression_v3.py`：按 `doo/server/api/docs/v3.json` 的 87 个条目（88 个 method+path）发匿名请求，对比两个实例（默认 A=线上 3100，B=临时 3101）的状态码、信封 `code/message`、JSON 顶层结构和 `X-Request-Id`。

口径（2026-12-27 对齐）：源码 13 个 controller 共 **115** 个 method+path（GET 55 / POST 40 / PUT 10 / DELETE 10）；`docs/v3.json` 87 条目 = 88 个 method+path，未回写的 3 条（`POST /logout`、`GET /health`、`GET /metrics`）已补入 → **90 条目 / 91 combos**；监控 24 条（`monitor` 23 + `monitor-health` 1，含与 ops 同路径的 `GET /health`）另计，不入 v3.json 文档。
- GET 不带 body；**POST/PUT/PATCH/DELETE 四种写方法各测三种空 body 变体**：
  - `no-body`：不带 body、不带 Content-Type（Express 5 下 `req.body === undefined` 的元凶）；
  - `ct-empty`：`Content-Type: application/json` 且 body 为空（Content-Length 0，body-parser 2 下仍是 `{}`）；
  - `json-empty`：`Content-Type: application/json` + `{}`。
- 断言：写方法的空 body 变体只要 B 出现「A 没有的 5xx」即 FAIL（`/forgot_password` 设计上 A/B 同为 503，不算回归）。
- 专项断言（`TARGETED`，18 条）：`PUT /content?id=1`（三变体）→ 400、`PUT /content` → 400、`DELETE /overtime`（三变体，含 `?id=0`）→ 401、`PATCH /content|/overtime`（本服务无 PATCH 路由）→ 404、`POST /feedback` 空 body → 400、`POST /register` `ct-empty` → 400、`GET /content`/`/site_info` → 200、`GET /overtime` → 401。
- 附加项：`/health`、`/metrics`（无 token）、未知路径 404、坏 JSON、`admin_users` 未鉴权。

```bash
python3 scripts/regression_v3.py --json-out /tmp/matrix.json   # 默认对比 3100 vs 3101
```

脚本不做写操作：全部是匿名请求，会在鉴权/参数校验层被拒；DELETE 不带 `id>0`，PUT 空 body 不会改动数据。

## 已知约束

- Express 5 / body-parser 2 下，无 body 或 Content-Type 不匹配的请求 `req.body` 是 `undefined`（Express 4 是 `{}`）；`main.ts` 里 `requestLogger` 之后的中间件统一补 `{}`，不要删这段。它注册在 Nest 路由之前（路由在 `listen()`/`init()` 时才挂载），对照组实测：去掉该中间件后 `POST /feedback`、`PUT /content?id=1`、`POST /ai_proxy` 的 no-body 请求会从 400 变 500。
- 两套 `node_modules` 独立（源码仓库 / 运行目录各一份）。分支只要改了 `package.json`，上线前必须先在运行目录补装依赖，否则服务会 crash loop。
- 上线顺序（Nest 11 这类动依赖的变更）：运行目录备份 `dist` → `cp package.json package-lock.json` → `npm ci --omit=dev` → 再 rsync `dist` → restart → 严格 `verify.sh`。回滚要连 `package.json`/`package-lock.json`/`node_modules` 一起回，再换回 `dist.bak-*`。
- `dist/` 跟当前 checkout 的分支走：切分支后必须重新 `npm run build`，否则临时实例/冒烟测到的是旧分支产物。
- `.env` 不进 git、不打印。
- `tsconfig.build.json` 排除 `test/`、`**/*.spec.ts`；`dist` 不进 git。

## 阶段 4 ①：monitor 拆独立服务 `doo-monitor`（main `66f05f1`，2026-12-27 18:34 已上线）

- 上线状态（2026-12-27 18:34 璐璐执行，露娜 19:00 复核）：`doo-node-v3` 与 `doo-monitor` 均 active、NRestarts 0；`doo-monitor` 只监听 `127.0.0.1:3110`（`ss -ltnp` 确认）；3100 `/api/v3/health` 200（db up）；7070 `/doo/server/api/v3/monitor/overview` 未鉴权 401、3100 同路径 404；日志 `probe 13/13 online`、无 `MODULE_NOT_FOUND`。备份 `dist.bak-monitorsplit-20261227-1833`、`7070.conf.bak-monitorsplit-*`；systemd 单元 `/etc/systemd/system/doo-monitor.service`，运行目录 `/www/server/doo-monitor/`。线上 7070.conf 已 include 监控 location 文件，内容与 `deploy/nginx-monitor-location.conf` 一致。

目标：监控模块（探活 60s 定时器 / 告警 / 设备 / 推送设置 / IO / 仪表板）从主服务剥离，独立进程监听 `127.0.0.1:3110`，systemd 管理；主服务 `doo-node-v3` 不再加载 `MonitorModule`（那个 60s tick 与 `setInterval` 随之消失）。对外路径、`{code,message,data}` 信封、字段保持完全一致，nginx 只在 7070 里新增一条 `location ^~ /doo/server/api/v3/monitor/` 反代到 3110。

### 源码结构

- 复用：`src/modules/monitor/`（`MonitorController` / `MonitorService` / `MonitorGuard` / `probe.ts`）、`src/config/{db,env}.ts`、`src/common/{logger,response,all-exceptions.filter,validation,request-logger.middleware,nest-logger,shutdown.service,metrics}.ts`。
- 新增：`src/monitor-main.ts`（独立入口，全局前缀 `api/v3`、异常过滤、body `{}` 兼容、20mb JSON、CORS、`X-V3-Backend: node` 与主服务一致）、`src/monitor-app.module.ts`（只 imports `MonitorModule` + `MonitorHealthController` + `ShutdownService`）、`src/modules/monitor/monitor-health.controller.ts`（`GET /api/v3/health`，字段口径同主服务 health 加 `service:'doo-monitor'`）、`tsconfig.monitor.json`。
- 主服务：`src/app.module.ts` 移除 `MonitorModule` 的 import 与注册。monitor 代码仍在仓库里供两套构建共用；主构建产物里虽有相关 js 文件但不会被实例化（不会起 tick）。
- 构建：`PATH=/opt/node22/bin:$PATH npm run build`（主服务 → `dist/`）与 `npm run build:monitor`（监控服务 → `dist-monitor/`，入口 `dist-monitor/monitor-main.js`）。`dist-monitor/` 已加入 `.gitignore`。
- 运行目录：`/www/server/doo-monitor/`（`dist/` + `package.json` + `package-lock.json` + `node_modules/` + `port.env`）。本分支**未新增任何 npm 依赖**（两套服务依赖相同，直接复用 package.json/lock）。
- 部署件：`deploy/doo-monitor.service`、`deploy/nginx-monitor-location.conf`、`deploy/port.env`。

### unit 写法要点

`EnvironmentFile=/www/server/doo-node-v3/.env` 复用 139 全部配置；systemd 里 **EnvironmentFile 会覆盖 Environment=**，而 `.env` 里有 `PORT=3100`，所以不能靠 `Environment=PORT=3110` 覆盖 —— 用第二个 `EnvironmentFile=/www/server/doo-monitor/port.env`（内容 `PORT=3110`）后读覆盖前读；另加 `Environment=LOG_APP=doo-monitor LOG_SERVICE=doo-monitor-api`（这两个键不在 .env 里，可正常覆盖日志标识；`logger.ts` 支持 `LOG_APP`/`LOG_SERVICE`，未设置时默认仍是 `doo-node-v3` / `doo-node-v3-api`）。

### 切换步骤

以下为 2026-12-27 18:34 的上线记录（已由璐璐执行完毕），保留作复现与回滚参考。

1. 构建并准备运行目录：
   ```bash
   cd /www/server/doo-node-v3-src
   PATH=/opt/node22/bin:$PATH npm run build            # 主服务（已摘除 MonitorModule）
   PATH=/opt/node22/bin:$PATH npm run build:monitor    # 监控服务 → dist-monitor/
   mkdir -p /www/server/doo-monitor
   rsync -a --delete dist-monitor/ /www/server/doo-monitor/dist/
   cp package.json package-lock.json /www/server/doo-monitor/
   printf 'PORT=3110\n' > /www/server/doo-monitor/port.env
   cd /www/server/doo-monitor && PATH=/opt/node22/bin:$PATH npm ci --omit=dev
   ```
2. 安装并启动 systemd（先不动 nginx，3110 只在本机回环）：
   ```bash
   cp /www/server/doo-node-v3-src/deploy/doo-monitor.service /etc/systemd/system/doo-monitor.service
   systemctl daemon-reload
   systemctl enable --now doo-monitor
   systemctl is-active doo-monitor; systemctl show -p NRestarts doo-monitor
   curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:3110/api/v3/health        # 期望 200
   ```
   确认 `ss -ltnp | grep 3110` 只监听 `127.0.0.1:3110`，`journalctl -u doo-monitor -n 20` 无 `MODULE_NOT_FOUND`。
3. 切 nginx（7070 里新增 monitor location，监控流量先进 3110）：
   ```bash
   cp /etc/nginx/conf.d/7070.conf /etc/nginx/conf.d/7070.conf.bak-$(date +%Y%m%d-%H%M%S)-monitor-split
   # 在 7070.conf 的 `include /etc/nginx/v3-switch.conf;` 之后加入 deploy/nginx-monitor-location.conf 内容
   # （或直接在 7070.conf 的 server{} 里 include 新文件；别动 v3-switch.conf 原有 location）
   nginx -t && nginx -s reload
   ```
   验证（带超级管理员 token）：`/doo/server/api/v3/monitor/overview` 200 信封一致；`/doo/server/api/v3/monitor/hosts/上海服务器/outages?days=7` 200；同时主服务其余 v3 接口不变。
4. 部署主服务新 dist（摘掉 MonitorModule，停掉 3100 里的探活定时器）：
   ```bash
   cp -a /www/server/doo-node-v3/dist /www/server/doo-node-v3/dist.bak-$(date +%Y%m%d-%H%M%S)-pre-monitor-split
   rsync -a --delete /www/server/doo-node-v3-src/dist/ /www/server/doo-node-v3/dist/
   systemctl restart doo-node-v3
   systemctl is-active doo-node-v3; systemctl show -p NRestarts doo-node-v3
   bash /root/doo-v3-backups/smoke_v3.sh http://127.0.0.1:3100/api/v3
   ```
   验证：`curl http://127.0.0.1:3100/api/v3/monitor/overview` → 404 信封（主服务已无 monitor 路由）；7070 走 nginx 的 `/doo/server/api/v3/monitor/*` 仍 200；`journalctl -u doo-node-v3 -n 50 | grep -c 'probe .*online'` 不再新增，`journalctl -u doo-monitor -n 50` 看到 `[doo-monitor] listening` 与 probe 日志。
5. 收尾：把运行目录 git 基线同步（如有）；观察 `hub_health_samples` 不再每 60 秒双份写入（切 nginx 与重启主服务的短窗口可能各多写一轮，属正常）。

### 回滚步骤

**A. 只回切网关（主服务尚未换新 dist、仍带 MonitorModule 时）**：
```bash
# 从 7070.conf 去掉/注释掉 monitor location（或还原 7070.conf.bak-*-monitor-split）
nginx -t && nginx -s reload
systemctl disable --now doo-monitor
```
验证：7070 的 `/doo/server/api/v3/monitor/*` 回到 3100（200），`ss -ltnp | grep 3110` 无监听。

**B. 主服务已换新 dist（MonitorModule 已摘除）时，必须连主服务一起回滚**：
```bash
# 1) nginx location 去掉/注释（监控切回 3100）
nginx -t && nginx -s reload
# 2) 停掉独立监控
systemctl disable --now doo-monitor
# 3) 还原主服务 dist（带 MonitorModule 的备份）并重启
ls -d /www/server/doo-node-v3/dist.bak-*-pre-monitor-split | tail -1
rsync -a --delete /www/server/doo-node-v3/dist.bak-<时间戳>-pre-monitor-split/ /www/server/doo-node-v3/dist/
systemctl restart doo-node-v3
```
验证：`systemctl is-active doo-node-v3` → active；`curl 127.0.0.1:3100/api/v3/health` 200；7070 的 monitor 接口 200 且 3100 日志恢复 probe；smoke 通过。注意：回滚后 3100 会重新跑 60s 探活。

## 阶段 4 ②：登录/注册限流迁 Redis（main `ca01593`，2026-12-27 19:00 已上线）

- 上线状态（2026-12-27 19:00 璐璐执行，露娜 19:00 复核）：main=`ca01593`（ff 接 `66f05f1`，原 `013e513` 留分支 `phase4/ratelimit-redis.bak-20261227`）。`rm -rf dist` 后 `npm run build`（`dist/common/redis-lite.js` 在，71 个 js 与 `src/dist` 逐文件 0 差异）→ rsync 到运行目录 → restart。备份 `dist.bak-ratelimit-redis-20261227-1858`。
- 验收：`doo-node-v3`/`doo-monitor` 均 active、NRestarts 0；本地和 7070 `/health` 200（db up）；7070 `/monitor/overview` 未鉴权 401、3100 侧 404；`smoke_v3.sh` 7/7 PASS；同一 IP 连续 5 次登录失败 401 → 第 6 次 429 + `Retry-After: 900`；`redis-cli --scan` 见 `doo:rl:login_ip:<hash>` 等 13 个 key（value=5，TTL 随窗口递减）；journal 30 分钟内 5xx 0 条、`MODULE_NOT_FOUND` 0 条。
- Redis 监听保持原样：`/etc/redis/redis.conf` 仍是 `bind 127.0.0.1 ::1` + `protected-mode yes`（只在本机回环，未改配置）。

目标：`src/common/rate-limit.ts` 的四个固定窗口限流桶（登录账号/登录 IP/注册账号/注册 IP）从进程内 Map 改为 Redis 计数（139 本机 Redis 6.0.16，`127.0.0.1:6379`），窗口秒数不变（登录账号/IP 900s、注册账号/IP 3600s），Redis 不可用/超时 200ms 时回退内存计数，不拦请求、不返回 5xx。

### 实现要点

- **未新增 npm 依赖**：`package.json` 不变。新增 `src/common/redis-lite.ts` 零依赖最小 RESP 客户端（单连接 FIFO 队列、命令 200ms 超时、协议解析、断连清理，仅支持限流用到的 INCR/EXPIRE/GET/TTL/DEL/EVAL），与仓库既有零依赖风格（env 加载器、metrics、原内存限流）一致；若要换用 `ioredis`/`redis` 客户端需另行请示加依赖并在运行目录 `npm ci`。
- **Redis 命令**：`hit` 用 Lua 原子执行 `INCR` + 首次 `EXPIRE <windowSec>`（固定窗口，窗口秒数照旧）；`isBlocked` 在计数 `>= limit` 时用 `TTL` 返回剩余等待秒数（异常键缺 TTL 时补一个窗口，防永久封禁）；`reset` 用 `DEL`。key = `doo:rl:<namespace>:<sha256(key) 前 32 位>`，不把用户名/IP 原文写入 Redis。
- **内存回退**：连接失败/超时/协议错误一律 reject → 回退原 `Map` 固定窗口计数；warn 日志（`[rate-limit] redis 不可用，回退内存计数`，字段 limiter/op/err/fallback:'memory'）首次立即记、30s 内不重复刷屏；Redis 恢复后记一条 info。失败后 1s 熔断，期间直接用内存计数，避免每个请求等超时。
- **调用方**：`src/modules/auth/auth.service.ts` 里 4 个限流器的 `isBlocked/hit/reset` 改为 `await`；对外行为（429、`Retry-After` 头、`{code:429,message:'操作过于频繁，请稍后再试'}` 信封、账号桶/IP 桶口径）不变。
- **Redis 暴露面**：不改 `/etc/redis/redis.conf`；当前 `bind 127.0.0.1 ::1` + `protected-mode yes`，只在本机回环监听，未暴露到公网/内网网卡。默认连接 `REDIS_HOST=127.0.0.1`、`REDIS_PORT=6379`，可用环境变量覆盖（测试用隔离端口）。

### 验证方式

```bash
# 临时实例（不重启线上 3100）
PATH=/opt/node22/bin:$PATH npm run build
# 见 scripts/test_ratelimit_redis.cjs --base ... --redis-port 6379 --scenario normal|fallback
/opt/node22/bin/node scripts/test_ratelimit_redis.cjs --base http://127.0.0.1:3101/api/v3 --redis-port 6379 --scenario normal
```

- `normal`：连续 5 次登录失败 401，第 6 次 429 + `Retry-After` 头 + 信封 code=429；Redis key 存在且 TTL≈窗口；20 次同 IP 不同用户名（伪造变化 XFF 仍按同 IP 桶）第 21 次 429；注册 IP 桶用 10 个已存在用户名+合法邮箱各请求一次（服务内先计 IP 桶再返回 400 用户名已存在，不写库），第 11 次 429。
- `fallback`：指向隔离的临时 Redis（如 `127.0.0.1:6390`），kill 掉该 Redis 后连续 5 次失败仍 401（无 5xx），第 6 次由内存计数返回 429 + `Retry-After`，日志出现回退 warn；另验证 Redis 端口只 accept 不回包时 200ms 超时回退（日志 `err:"redis command timeout"`），同样不 5xx、内存计数生效。

## 阶段 4 小结（2026-12-27 19:00 完成）

- ① monitor 拆独立进程 `doo-monitor`（`127.0.0.1:3110`，systemd 单元，7070 加一条 include 反代）—— main `66f05f1`。
- ② 登录/注册限流从进程内 Map 迁到 Redis（`redis-lite.ts` 零依赖 RESP 客户端，200ms 超时回退内存计数，不返回 5xx）—— main `ca01593`。
- 两项均未新增 npm 依赖（`package.json` 未动）；完整备份 `dist.bak-monitorsplit-20261227-1833`、`dist.bak-ratelimit-redis-20261227-1858`。
- 后续不在本仓库动手，等指示：CORS 收窄 / body 20m→5m 依据 nginx `v3-forensics.log` 取证（跑 1–2 周）；139 密码登录与 ufw 待陈先生决定。
