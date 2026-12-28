# DOO / Simple

一个移动内容平台的全栈仓库，包含：

- **跨端 App**：uni-app（Vue 3）应用，支持 H5 / App（Android，5+ Runtime）/ 微信小程序
- **管理后台**：`admin-vue/`，Vue 3 + Vue Router（Hash）+ Element Plus + Vite
- **后端 V3**：`server-node/`，NestJS 10 + TypeScript + MySQL（mysql2），接口前缀 `/api/v3`
- **监控看板**：`server-monitor/`，零依赖纯 Node.js 服务器状态监控
- 以及若干配套服务与脚本（`io-service/`、`websocket/`、`cloudfunctions/`、`app-landing/`、`build/` 等）

> ⚠️ **PHP 后端 `server/` 与原生版后台 `admin-web/` 不在 git 仓库中**，详见下一节。

---

## 重要：哪些内容不在仓库里

`.gitignore` 忽略了 `server/` 和 `admin-web/`。仓库里只跟踪了 `server/api/admin_auth.php` 和 `server/api/feedback.php` 两个 PHP 文件（而且它们 `require` 的 `../config/Config.php`、`../config/Database.php`、`cors_headers.php` 等同样不在仓库）。

因此，**克隆本仓库后无法运行原来的 PHP 后端，也拿不到原生 HTML/JS 版管理后台**：

- App 的常规业务接口（`utils/config.js` 中 `host` 为占位符 `YOUR_SERVER_IP`，默认 `http://YOUR_SERVER_IP:7070/doo/server/api/`，按 `apiVersion` 切换 v1/v2 路径）以及 `admin-vue`（`/doo/server/api/v2`）请求的都是线上部署的 PHP 接口，源码不在本仓库。
- 新的后端源码在 `server-node/`（NestJS，`/api/v3`）。App 的监控相关页面已经走 `/doo/server/api/v3/monitor`（见 `utils/monitor-api.js`、`utils/alert-push.js`），App 内管理页也可切换 API 版本（v1 / v2 / v3）。
- 根目录的 `v2_index.php`、`v2_admin_v2api.php` 是旧 PHP 后端的遗留文件，引用了 `../config/`、`../middleware/` 等未跟踪目录，仅在原部署目录下有意义。

仓库中没有 CI 配置，也没有测试框架；所有 `node_modules` 都未安装。本文中的命令来自 `package.json` / 脚本 / 源码，**未在仓库环境中实际执行验证**。

---

## 目录结构

```
.
├── App.vue / main.js / manifest.json / pages.json / uni.scss
│                           # uni-app 应用入口与配置（Vue 3）
├── index.html / vite.config.js
│                           # H5 入口与 uni-app Vite 配置（base: /doo/h5/）
├── pages/                  # App 页面：tabbar、auth、user、chat、content、info、
│                           #   monitor（监控/播放/告警）、admin（内嵌管理页）、splash
├── components/             # 公共组件（导航栏、告警面板、考勤/薪资卡片、更新抽屉等）
├── store/                  # Vuex 状态管理
├── utils/                  # 请求封装、API 配置、缓存、监控/告警/管理后台 API、权限等
├── static/                 # 静态资源（图标、tabbar 图、全局样式）
├── cloudfunctions/apiProxy/ # 微信小程序云函数代理（转发 /api 请求，绕开未备案域名限制）
├── admin-vue/              # 管理后台 SPA（Vue 3 + Element Plus + Vite）
├── server-node/            # V3 后端（NestJS 10 + TypeScript + mysql2）
├── server-monitor/         # 零依赖服务器监控看板（node server.js）
├── io-service/             # 汇控 Modbus TCP → HTTP 网关（Python 标准库，无第三方依赖）
├── websocket/              # 独立 WebSocket 推送服务（ws-server.js，端口 1884 / 1885，详见 websocket/README.md）
├── app-landing/            # 静态 App 下载落地页与图标生成工作文件
├── probe-pcb/              # 探针监控板 PCB 设计资料（设计文档、生成脚本、输出）
├── build/                  # APK / wgt 打包与内网同步脚本（依赖本机 HBuilderX 离线 SDK）
├── scripts/                # App 构建入口、SDK 版本补丁、小程序云函数同步等
├── server/                 # ⚠️ 被 .gitignore 忽略，仅跟踪 api/admin_auth.php、api/feedback.php
├── admin-web/              # ⚠️ 被 .gitignore 忽略（仓库外）
├── deploy_*.js / chk_*.js / probe_db.js / diag_perm.js / t_admin.js ...
│                           # 针对线上服务器的一次性部署 / 排查脚本（非运行时依赖）
├── 方案-*.md               # 历史设计方案（PHP 后端时期为主）
└── 项目架构与功能文档.md     # 架构与 API 文档（偏 PHP 后端时期，部分已过期）
```

---

## 快速开始

前置条件：Node.js + npm（App、admin-vue、server-node、server-monitor）；MySQL（server-node 需要）；Python 3（仅 io-service 需要）。

### 1. 跨端 App（uni-app + Vue 3）

源码直接放在仓库根目录（不是 uni CLI 默认的 `src/`），所以 `npm run build:*` 通过 `scripts/build-app.js` 显式设置 `UNI_INPUT_DIR` 为仓库根目录再调用 `npx uni`。

```bash
npm install

# 开发
npm run dev:h5          # uni（H5，base /doo/h5/）
npm run dev:app         # uni -p app
npm run dev:mp-weixin   # uni -p mp-weixin

# 构建
npm run build:h5        # node scripts/build-app.js h5
npm run build:app       # node scripts/build-app.js app
npm run build:mp-weixin # node scripts/build-app.js mp-weixin
```

- 依赖为 `@dcloudio/uni-app` 等 alpha 发布版本、Vue 3.4、Vuex 4、Vite 5。`package.json` 的 `name`/`description` 仍是 `uni-tabbar-template` 模板的残留，`scripts` 和 `dependencies` 才是实际使用的。
- `build:app` 会在构建后自动执行 `scripts/patch-manifest-sdk.js`，把产物里的 `compilerVersion` 对齐手机端 5+ Runtime SDK（默认 `5.15`，可用 `WGT_SDK_VERSION=5.16` 覆盖），避免启动时版本不匹配弹窗。
- 服务器地址集中在 `utils/config.js`（`host` / `port` / `sitePath`，默认 `host` 为占位符 `YOUR_SERVER_IP`、端口 `7070`、站点路径 `/doo`），换环境只需改这里。
- 小程序端请求经 `cloudfunctions/apiProxy` 云函数代理（`utils/request.js` 中的 `MP-WEIXIN` 分支）；`scripts/mp-cloud-sync.sh` 用于把云函数拷入小程序编译产物并修正 appid。

### 2. 管理后台（admin-vue）

Vue 3 + Vue Router（`createWebHashHistory` Hash 路由）+ Element Plus（`unplugin-auto-import` / `unplugin-vue-components` 按需引入）+ axios + Vite。

```bash
cd admin-vue
npm install
npm run dev       # vite，端口 3000
npm run build     # vite build → ../admin-vue-dist（已 gitignore）
npm run preview
```

- `vite.config.js`：`base: '/doo/admin-vue/'`，构建输出到 `../admin-vue-dist`；开发服务器把 `/doo/server/api` 代理到 `VITE_API_TARGET`（默认 `http://YOUR_SERVER_IP:7070`）。
- 接口层在 `src/api/index.js`，`baseURL` 为 `/doo/server/api/v2`（线上 PHP 接口）。
- 路由支持从 App web-view 带 `?admin_token=...` 进入并向后端校验身份；移动端 `?mobile=1` 进入卡片式首页。
- `admin-vue/scripts/` 下有 SFC 语法检查小工具（`check-sfc.cjs`、`validate-vue.cjs`），不是测试框架。

### 3. 后端 V3（server-node）

NestJS 10 + TypeScript 5 + mysql2，全局路由前缀 `/api/v3`，默认监听 `127.0.0.1:$PORT`（`PORT` 默认 `3000`）。响应带 `X-V3-Backend: node` 头，JSON body 上限 20MB，CORS 开放。

```bash
cd server-node
npm install
npm run build        # tsc -p tsconfig.build.json → dist/
npm run start:prod   # node dist/main.js
```

- 配置从 `server-node/.env` 读取（`src/config/env.ts` 自己解析，不依赖 dotenv；已存在的环境变量优先）。常用变量：
  - 数据库：`DB_HOST`（默认 `127.0.0.1`）、`DB_PORT`（`3306`）、`DB_NAME`（`doo-app`）、`DB_USER`（`root`）、`DB_PASS`
  - 服务：`PORT`
  - 管理鉴权：`ADMIN_TOKEN`（全局管理 token）
  - 监控模块按需：`HUB_INGEST_TOKEN`、`IO_SERVICE_URL`（默认 `http://127.0.0.1:19097`）、`IO_SERVICE_TOKEN`、`IO_DEMO`、`DEEPSEEK_API_KEY`、`GRAFANA_URL` / `GRAFANA_USER` / `GRAFANA_PASS` 等
- 模块：`auth`、`content`、`comments`、`feedback`、`users`、`social`、`ops`、`recommend`、`admin`、`overtime`、`gapfill`、`monitor`。
- 统一响应信封：`{ "code": 200, "message": "...", "data": ... }`（`src/common/response.ts`）。
- 鉴权：监控模块直接认 DOO 登录态（`Authorization: Bearer <token>`，查 `users.auth_token` / `user_tokens`）；管理接口兼容 `X-Admin-Token`、`Authorization: Bearer`、`admin_token`（+ `admin_uid`）以及环境变量 `ADMIN_TOKEN`。
- 线上由 nginx 把 `/doo/server/api/v3/` 反代到本进程（`io-service/README.md` 记录的线上端口是 `3100`）。

### 4. 服务器监控（server-monitor）

零依赖纯 Node.js（Node ≥ 12），无需 `npm install`：

```bash
cd server-monitor
node server.js              # 默认 http://localhost:8080，端口被占用自动 +1
PORT=9000 node server.js    # 指定端口
```

- `GET /api/stats` 返回 CPU / 内存 / Swap / 磁盘 / 网络 / 进程快照与滚动历史；`GET /` 为看板页面（`public/`）。
- 支持 Linux / macOS / Windows。更详细的字段说明和 systemd / PM2 部署示例见 [`server-monitor/README.md`](server-monitor/README.md)。

### 5. 其它服务

| 目录 | 说明 | 运行方式 |
|------|------|----------|
| `io-service/` | 汇控 4 入 4 出数字量模块的 Modbus TCP → HTTP 网关（Python 3 标准库，无第三方依赖），供 App 监控页「开关控制」调用 | `python3 io_service.py`，环境变量 `IO_HOST` / `IO_PORT` / `LISTEN_PORT`（默认 8097）/ `IO_TOKEN` 等，详见 [`io-service/README.md`](io-service/README.md) |
| `websocket/` | 独立 WebSocket 推送服务（`ws` + `mysql2`），WS 端口 1884、内部 HTTP 推送端口 1885（仅 127.0.0.1）；App 已通过 `utils/ws.js` 接入私聊实时推送，断线时退回轮询 | 见 [`websocket/README.md`](websocket/README.md)：`npm install` 后设置 `DB_PASS`（另支持 `DB_HOST` / `DB_USER` / `DB_NAME`）再 `node ws-server.js` |
| `cloudfunctions/apiProxy/` | 微信小程序云函数代理，转发请求到线上后端 | 在微信开发者工具/云开发中部署（依赖 `wx-server-sdk`） |
| `app-landing/` | 静态 App 下载落地页（`index.html` / `index_v3.html`）及图标生成脚本 | 静态文件，任意 Web 服务器托管 |

---

## 打包与部署脚本（本机专用）

- `build/pack-app.sh`、`build/pack-wgt.sh`：构建 Android APK / wgt 热更新包。依赖 HBuilderX 离线 SDK 与 Android 壳工程，**脚本顶部写死了本机路径**（`E:\poo\doo`、`D:\offline-sdk\Android-SDK@5.15...`、`D:\HBuilderX515\...` 等），换机器必须先改路径变量。
- `build/sync-lan.sh`：通过 ssh 把发布包同步到内网下载目录（同样写死了服务器地址和端口）。
- `scripts/mp-cloud-sync.sh`：同步云函数到小程序编译产物并修正 appid。
- 根目录 `deploy_*.js`、`chk_*.js`、`probe_db.js`、`diag_perm.js`、`t_admin.js`、`read_online2.js` 等：针对具体线上环境的一次性部署 / 排查脚本，硬编码了服务器地址与本机 SSH 密钥路径，运行需要 `ssh2` 等依赖。

---

## 文档

- [`server-monitor/README.md`](server-monitor/README.md)、[`io-service/README.md`](io-service/README.md)、[`websocket/README.md`](websocket/README.md)：对应子服务的说明。
- `项目架构与功能文档.md`、`方案-*.md`：历史架构设计与方案文档，以 PHP 后端时期为主（其中提到的 Capacitor、部分 API 清单等已与当前仓库不符），仅供参考。

## 响应格式

```json
{ "code": 200, "message": "成功", "data": { ... } }
```

## License

ISC（见 `LICENSE`）
