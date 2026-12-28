# DOO / Simple

一个移动内容平台的全栈仓库，包含：

- **跨端 App**：uni-app（Vue 3）应用，支持 H5 / App（Android，5+ Runtime）/ 微信小程序
- **管理后台（Vue SPA）**：`admin-vue/`，Vue 3 + Vue Router（Hash）+ Element Plus + Vite
- **PHP API**：`server/`，PHP 7.2+ + MySQL（PDO），接口路径 `/doo/server/api/`（v1）与 `/api/v2/`
- **原生版管理后台**：`admin-web/`，原生 HTML/JS/CSS
- **后端 V3**：`server-node/`，NestJS 10 + TypeScript + MySQL（mysql2），接口前缀 `/api/v3`
- **监控看板**：`server-monitor/`，零依赖纯 Node.js 服务器状态监控
- 以及若干配套服务与脚本（`io-service/`、`websocket/`、`cloudfunctions/`、`app-landing/`、`build/` 等）

---

## 仓库内容与安全说明

- PHP 后端 `server/`（约 170 个文件：`api/` 下 116 个 PHP 文件（含入口与公共辅助）+ `api/v2/` 9 个 v2 文件，以及 `config/`、`middleware/`、`services/`、`repositories/`、`sql/`、`database/`、`image_service/` 等）与原生后台 `admin-web/`（7 个 HTML/JS/CSS/PHP 文件，从 git 历史恢复）**已脱敏入仓**（提交 `4311b29`）。
- 敏感文件不入仓：`server/config/.env`（保留 `.env.example`）、`server/sql/doo-app.sql`、`server/uploads/` 与 `server/downloads/` 下的运行数据、日志与缓存等都在 `.gitignore` 中。部署时复制 `server/config/.env.example` 为 `server/config/.env` 并填写真实值；仓库文档与脚本中不含真实 IP / 密码 / 密钥，缺省使用 `YOUR_SERVER_IP` 等占位符。
- App 的常规业务接口（`utils/config.js` 中 `host` 为占位符 `YOUR_SERVER_IP`，默认 `http://YOUR_SERVER_IP:7070/doo/server/api/`，按 `apiVersion` 切换 v1/v2 路径）以及 `admin-vue`（`/doo/server/api/v2`）请求上述 PHP 接口；`server-node/`（NestJS，`/api/v3`）承接 V3 接口（App 的监控相关页面走 `/doo/server/api/v3/monitor`，见 `utils/monitor-api.js`、`utils/alert-push.js`）。App 内管理页与 admin-vue「接口版本」页可切换 API 版本（v1 / v2 / v3；admin-vue 另展示 v4 Go 引擎的迁移进度，Go 源码不在本仓库）。
- **API 版本机制**：`server/api/index.php` 统一路由，按 URL 前缀（如 `/api/v2/login.php`）解析版本并返回 `X-API-Version` 响应头；v2 请求优先加载 `server/api/v2/` 下的同名文件（多数是转发到 v1 实现的薄包装），否则回退到 v1 根目录文件。当前版本存于 `api_settings` 表：`api_version.php` 公开读取，`admin_api_version.php` 管理切换（v1 / v2 / v3）。App 启动时拉取并写入本地 storage 的 `apiVersion`，`utils/config.js` 的 `baseUrl` 据此切换路径。注意：nginx 下 `.htaccess` 不生效，v2 接口需要对应的物理文件。
- 根目录的 `v2_index.php`、`v2_admin_v2api.php` 是历史遗留副本；现行入口为 `server/api/index.php`、`server/api/admin_v2api.php`。
- **Redis 缓存与限流**：`server/config/Cache.php` 封装 Redis（需 phpredis 扩展；不可用时静默降级走数据库）；`RateLimiter` 优先走 Redis，失败回退 MySQL `rate_limits` 表；轮播/文章/公告/推荐/统计监控等接口有缓存，写接口做失效。
- **Token 缓存与 Redis Session**：`server/config/TokenAuth.php` 把 `users.auth_token` 校验结果缓存到 Redis（`doo:token:<token>`，TTL 取 `api.token_expiry` 默认 3600s），未命中或 Redis 故障自动回退查库；登录换 token / `logout.php` / 改密 / 重置密码 / 删用户时失效对应缓存。`server/config/Session.php` 提供 `Session::start()`：Redis 可用时 PHP session 存 `doo:session:<PHPSESSID>`（`REDIS_SESSION` / `REDIS_SESSION_TTL` 可调，默认跟随 `session.gc_maxlifetime`），Redis 不可用时自动回退默认文件 session。后台「清空全部缓存」不会删除 token/session key。
- **GLM 图片自动打标**：`server/api/tag_glm.php`（`.env` 中 `GLM_API_KEY`、`AI_UPLOAD_AUTOTAG` 等），上传后可自动写入 `content.category/tags`，admin-vue 内容管理有「批量 AI 打标」入口。
- **WebSocket 私聊推送**：`websocket/ws-server.js` 已改为校验 `users.auth_token`（详见 `websocket/README.md`）；App 通过 `utils/ws.js` 接入，断线时保留轮询兜底。

### CI 与测试

- `.github/workflows/ci.yml` 定义了 3 个 job：`server-node`（`npm install` + `npm run build` + `npm test`）、`admin-vue`（`npm ci` + `npm run build`）、`app-h5`（`npm install` + `npm run build:h5`），在 push 到 `main` 与 pull request 时运行。
- `server-node` 自带 `node:test` 单测（`test/env.test.js`、`test/level.test.js`、`test/response.test.js`；`npm test` 会先经 `pretest` 构建）。其余包暂无自动化测试。
- 以上定义来自 `ci.yml` 与各 `package.json`；仓库本地未安装 `node_modules`，本文中的命令**未在本机环境全部实际执行验证**。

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
├── utils/                  # 请求封装、API 配置、缓存、监控/告警/管理后台 API、权限、ws 等
├── static/                 # 静态资源（图标、tabbar 图、全局样式）
├── cloudfunctions/apiProxy/ # 微信小程序云函数代理（转发 /api 请求，绕开未备案域名限制）
├── admin-vue/              # 管理后台 SPA（Vue 3 + Element Plus + Vite）
├── admin-web/              # 原生 HTML/JS/CSS 旧版管理后台（静态文件，已入仓）
├── server/                 # PHP API（api/、api/v2/、config/、middleware/、services/、
│                           #   repositories/、sql/、database/、image_service/、uploads/、downloads/）
├── server-node/            # V3 后端（NestJS 10 + TypeScript + mysql2）
├── server-monitor/         # 零依赖服务器监控看板（node server.js）
├── io-service/             # 汇控 Modbus TCP → HTTP 网关（Python 标准库，无第三方依赖）
├── websocket/              # 独立 WebSocket 推送服务（ws-server.js，端口 1884 / 1885，详见 websocket/README.md）
├── app-landing/            # 静态 App 下载落地页与图标生成工作文件
├── build/                  # APK / wgt 打包与内网同步脚本（HBuilderX 离线 SDK，通过环境变量配置）
├── scripts/                # App 构建入口、SDK 版本补丁、云函数同步、图片指纹/默认图生成等
├── .github/workflows/ci.yml
│                           # GitHub Actions CI（server-node / admin-vue / App H5）
├── deploy_*.js             # 针对具体线上环境的一次性部署脚本（非运行时依赖）
├── 方案-*.md               # 历史设计方案（PHP 后端时期为主，部分附现状说明）
└── 项目架构与功能文档.md     # 架构与功能文档（已按仓库现状更新）
```

---

## 快速开始

前置条件：Node.js + npm（App、admin-vue、server-node、server-monitor）；MySQL（PHP API、server-node、websocket 需要）；PHP 7.2+（server/ 需要）；Python 3（io-service 与 build/ 打包脚本需要）。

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
- 服务器地址集中在 `utils/config.js`（`host` / `port` / `sitePath`，默认 `host` 为占位符 `YOUR_SERVER_IP`、端口 `7070`、站点路径 `/doo`），换环境只需改这里；API 版本由后端下发（见「仓库内容与安全说明」）。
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
- 接口层在 `src/api/index.js`，`baseURL` 为 `/doo/server/api/v2`（PHP 接口，源码见 `server/`）。
- 路由支持从 App web-view 带 `?admin_token=...` 进入并向后端校验身份；移动端 `?mobile=1` 进入卡片式首页。
- 页面覆盖仪表盘、用户/内容/轮播/公告/文章/反馈/评论/举报管理、统计、日志、AI 日志、接口版本与迁移、缓存管理、数据库管理、推荐管理、行为分析、权限、加班、IoT/摄像头监控、系统设置等（`src/views/`）。
- `admin-vue/scripts/` 下有 SFC 语法检查小工具（`check-sfc.cjs`、`validate-vue.cjs`、`validate-sfc.js`），不是测试框架。

### 3. PHP API（server/）

```bash
# 前置：PHP 7.2+、MySQL 5.7+、PDO_MySQL；Redis 可选（未装 phpredis 时自动降级）
cp server/config/.env.example server/config/.env    # 填写 DB / Redis / SMTP / Token / GLM 等配置
# 数据库：完整结构导出 server/sql/doo-app.sql 未入仓（.gitignore），需从备份导入；
# server/sql/、server/database/ 下有增量建表/迁移脚本可参考
```

- 入口 `server/api/index.php`（`server/api/.htaccess` 将 `/api/*` 重写到它）：RESTful 路由（`auth` / `users` / `content` / `carousels`）+ 传统 `*.php` 文件路由；支持 v1/v2 路径版本（见上）。
- 配置在 `server/config/.env`（参考 `.env.example`）：`DB_*`、`REDIS_*`、`SMTP_*`、`ADMIN_TOKEN` / `DEPLOY_TOKEN` / `UPLOAD_TOKEN`、`CORS_ORIGIN`、`TRUSTED_PROXIES`、`GLM_API_KEY`、`AI_UPLOAD_AUTOTAG` 等。
- Apache 依赖 `.htaccess`；nginx 需自行配置等价 rewrite（并注意 v2 接口需物理文件，见上文）。
- `admin-web/` 为旧版原生管理后台静态文件，无需构建，随 Web 服务器直接托管即可（接口同样走 `/doo/server/api/`）。
- 本文命令未在本地实际运行验证。

### 4. 后端 V3（server-node）

NestJS 10 + TypeScript 5 + mysql2，全局路由前缀 `/api/v3`，默认监听 `127.0.0.1:$PORT`（`PORT` 默认 `3000`）。响应带 `X-V3-Backend: node` 头，JSON body 上限 20MB，CORS 开放。

```bash
cd server-node
npm install
npm run build        # tsc -p tsconfig.build.json → dist/
npm run start:prod   # node dist/main.js
npm test             # 先 pretest 构建，再跑 node:test 单测（test/*.test.js）
```

- 配置从 `server-node/.env` 读取（`src/config/env.ts` 自己解析，不依赖 dotenv；已存在的环境变量优先）。常用变量：
  - 数据库：`DB_HOST`（默认 `127.0.0.1`）、`DB_PORT`（`3306`）、`DB_NAME`（`doo-app`）、`DB_USER`（`root`）、`DB_PASS`
  - 服务：`PORT`
  - 管理鉴权：`ADMIN_TOKEN`（全局管理 token）
  - 监控模块按需：`HUB_INGEST_TOKEN`、`HUB_UPLOAD_DIR`、`HUB_UPLOAD_WEB`、`IO_SERVICE_URL`（默认 `http://127.0.0.1:19097`）、`IO_SERVICE_TOKEN`、`IO_DEMO`、`DEEPSEEK_API_KEY`、`DEEPSEEK_BASE_URL`、`AI_MODEL`、`GRAFANA_URL` / `GRAFANA_USER` / `GRAFANA_PASS` / `GRAFANA_DS_UID` 等
- 模块：`auth`、`content`、`comments`、`feedback`、`users`、`social`、`ops`、`recommend`、`admin`、`overtime`、`gapfill`、`monitor`。
- 统一响应信封：`{ "code": 200, "message": "...", "data": ... }`（`src/common/response.ts`）。
- 鉴权：监控模块直接认 DOO 登录态（`Authorization: Bearer <token>`，查 `users.auth_token` / `user_tokens`）；管理接口兼容 `X-Admin-Token`、`Authorization: Bearer`、`admin_token`（+ `admin_uid`）以及环境变量 `ADMIN_TOKEN`。
- 测试：`test/env.test.js`（.env 加载）、`test/level.test.js`（等级/成长值）、`test/response.test.js`（响应信封）。
- 线上由 nginx 把 `/doo/server/api/v3/` 反代到本进程（`io-service/README.md` 记录的线上端口是 `3100`）。

### 5. 服务器监控（server-monitor）

零依赖纯 Node.js（Node ≥ 12），无需 `npm install`：

```bash
cd server-monitor
node server.js              # 默认 http://localhost:8080，端口被占用自动 +1
PORT=9000 node server.js    # 指定端口
```

- `GET /api/stats` 返回 CPU / 内存 / Swap / 磁盘 / 网络 / 进程快照与滚动历史；`GET /` 为看板页面（`public/`）。
- 支持 Linux / macOS / Windows。更详细的字段说明和 systemd / PM2 部署示例见 [`server-monitor/README.md`](server-monitor/README.md)。

### 6. 其它服务

| 目录 | 说明 | 运行方式 |
|------|------|----------|
| `io-service/` | 汇控 4 入 4 出数字量模块的 Modbus TCP → HTTP 网关（Python 3 标准库，无第三方依赖），供 App 监控页「开关控制」调用 | `python3 io_service.py`，环境变量 `IO_HOST` / `IO_PORT` / `LISTEN_PORT`（默认 8097）/ `IO_TOKEN` 等，详见 [`io-service/README.md`](io-service/README.md) |
| `websocket/` | 独立 WebSocket 推送服务（`ws` + `mysql2`），WS 端口 1884、内部 HTTP 推送端口 1885（仅 127.0.0.1）；App 已通过 `utils/ws.js` 接入私聊实时推送，断线时退回轮询 | 见 [`websocket/README.md`](websocket/README.md)：`npm install` 后设置 `DB_PASS`（另支持 `DB_HOST` / `DB_USER` / `DB_NAME`）再 `node ws-server.js` |
| `cloudfunctions/apiProxy/` | 微信小程序云函数代理，转发请求到线上后端 | 在微信开发者工具/云开发中部署（依赖 `wx-server-sdk`） |
| `app-landing/` | 静态 App 下载落地页（`index.html` / `index_v3.html`）及图标生成脚本 | 静态文件，任意 Web 服务器托管 |

---

## 打包与部署脚本（本机专用）

- `build/pack-app.sh`、`build/pack-wgt.sh`：构建 Android APK / wgt 热更新包。依赖 HBuilderX 离线 SDK 与 Android 壳工程，**通过环境变量配置，不再写死本机路径**：
  - 必填：`HBUILDERX_OFFLINE_SDK`（离线 SDK 目录，目录名需含 `@版本号`，如 `Android-SDK@5.15.xxxxx`）、`HBUILDERX_HOME`（HBuilderX 安装目录）、`HBUILDERX_NODE`（HBuilderX 自带 node 可执行文件）
  - 可选：`DOO_PROJ` / `DOO_PROJ_WIN`（项目根目录，默认取脚本所在仓库根）、`DOO_PACK_OUT_DIR`（输出目录，默认 `$HOME`）
  - 产物：`$DOO_PACK_OUT_DIR/Simple-DOO-<versionName>.apk`、`app_wgt_v<版本>_<时间戳>.wgt` 及 `app_wgt_version.txt`。
- `build/sync-lan.sh`：把发布包经中转主机同步到内网下载目录；发布主机由 `DEPLOY_HOST` 环境变量指定（默认占位符 `YOUR_SERVER_IP`），脚本内仍有中转端口/路径等常量，使用前按实际环境核对。
- `scripts/mp-cloud-sync.sh`：同步云函数到小程序编译产物并修正 appid。
- 根目录 `deploy_*.js`：针对具体线上环境的一次性部署脚本，通过 `DEPLOY_HOST` / `DEPLOY_ROOT` 环境变量指定目标（默认占位符 `YOUR_SERVER_IP`），依赖 `ssh2`，SSH 密钥路径取 `%USERPROFILE%/.ssh/claude.pem`（按本机环境准备）。

---

## 文档

- `server-v3/`：V3 NestJS 后端（139 `/www/server/doo-node-v3-src` 的同步：monitor 服务探测 CRUD / 告警 / 监控看板等，接口 `/doo/server/api/v3/*`）。

- [`server-monitor/README.md`](server-monitor/README.md)、[`io-service/README.md`](io-service/README.md)、[`websocket/README.md`](websocket/README.md)：对应子服务的说明。
- [`项目架构与功能文档.md`](项目架构与功能文档.md)：按仓库现状整理的架构与功能文档。
- `方案-*.md`：历史设计方案（PHP 后端时期为主），部分已在文末补充现状说明。

## 响应格式

```json
{ "code": 200, "message": "成功", "data": { ... } }
```

## License

ISC（见 `LICENSE`）

---

## 更新记录：2.9.5 → 2.9.6（2026-12-28）

> 同一天内多轮热更新（wgt）落地，APK 版本仍为 **2.9.6 / 594**；wgt 版本号为「APK 版本.构建时分」（如 `2.9.6.2228`）。

### App（uni-app）
- **首页**：恢复原推荐流 `recommend_images.php?user_id=`（登录个性化、未登录热门兜底，卡片带 `source_name` / `published_at`）；去掉「智能体」页与入口（首页顶部只留「首页 / 文章」）。
- **发现页**：来源增至 **11 个**（微博、头条、知乎、小红书、HackerNews、国际新闻、抖音、36氪、掘金、少数派、B站）；按源搜索（服务端 `get_articles.php?keyword=`）；来源色块、来源·日期·评论数、切源保位置。
- **热榜条目详情页**（新页 `pages/content/hot-item.vue`）：读 `hot_item.php`，展示摘要 / readability 正文（`content`，OpenAPI v1.0.7）/ 首图 / 原文按钮 / 同榜其他条目；无正文回退摘要，无链接走站内搜索。
- **文章详情**：顶部「来源胶囊 · 时间」，热榜榜单改卡片（序号、标题、热度、「看原文」），正文清理与图片懒加载，底部「同源更多」；直链 `?id=` 可按 id 翻页扫描 4 类（含公告）。
- **发帖**：「我」页去掉工时入口改为「发布视频」（`upload.php` ≤200MB / ≤5 分钟、`content.php?type=video`），支持图文/纯文字/视频。
- **安全与体验**：`DOMPurify` 对正文 HTML 白名单净化（外链 `rel="nofollow noopener"`）；正文图片点击 `uni.previewImage` 看大图；检查更新页支持 `hotUpdate`（iOS 手检会显示可安装的热更新）。
- **关于我们**：版本号回到 2.9.6，文案改「内容、热点、视频，一个 App」。

### 管理后台（admin-vue）
- **系统监控页**（`/system-monitor`，超管可见）：概览、主机指标、服务探测表、告警列表、主机详情；30s 自动刷新 / 立即探测。
- **服务管理**：服务探测右上「管理」可新增 / 编辑 / 探测 / 删除 / 停用启用（`hub_services`，http 或 tcp 探活）。
- **版本管理**：安卓 / iOS 分平台切换与过滤；上传支持 `platform`、`force_update`、4 段版本号；iOS 只能选 WGT（整包 ipa 走 `downloads/doo_ios_*.ipa`）。
- 监控接口鉴权用 `monitor_token`（super_admin 的 `users.auth_token`），网页后台自动换取并 401 重试一次。

### 服务端（PHP v1 / Nest monitor）
- 新接口：`hot_item.php`（热榜条目摘要/正文/首图，表 `hot_item_details`，cron `35 8 * * *`）、`notifications.php`、`content_likes.php`、`content_collections.php`、`follows.php`、`reports.php`、`user_blocks.php`。
- `check_update.php`：安卓 ≥2.9.5 且 wgt 更新时优先热更（`hasUpdate=false`）；iOS 只发 `platform='ios'` 的 wgt 且加 **2.9.6 版本门槛**；`hotUpdate` 单独返回。
- `get_versions.php` 返回全部版本行（含 `platform`、`update_type`、`force_update`）；`upload_version.php` 支持 `platform` / `force_update` / 4 段版本号与 `app_wgt_ios_v…` 文件名。
- `admin_auth.php`：全局 `ADMIN_TOKEN` 不再被误当作用户级 `auth_token`；`admin_my_permissions.php` 为超管返回 `monitor_token`；`admin_login.php` 同样返回 `monitor_token`。
- **RSSHub 扩源**：simpleos 上 docker 跑 RSSHub（国内镜像 `docker.1ms.run/diygod/rsshub`），经 `tunnel-139-rsshub.service` 暴露到 `139:127.0.0.1:1200`；`api/crawl_rsshub.php?source=36kr|juejin|sspai|bilibili` 抓取写 `articles`（`category` 用源名：36氪 / 掘金 / 少数派 / B站），cron `10 12,16 * * *`。
- **readability**：`server/lib/readability/`（fivefilters/readability.php v3.1.0），`hot_item_details.content` 存净化正文 HTML；图片转存 `uploads/hot/`。
- Nest monitor（`server-node` / 139 `/www/server/doo-node-v3-src`）：`POST /services`、`PUT /services/:id`、`DELETE /services/:id`、`POST /services/:id/probe`；`GET /services` 默认返回全部（`?all=0` 只看启用中）。

### 发布与运维
- Android：APK 2.9.6/594（`downloads/app_v2_9_6.apk`）+ wgt（`platform=''`）；iOS：未签名 ipa（`downloads/doo_ios_2.9.6_unsigned.ipa`，`/dl/DOO-2.9.6-ios-unsigned.ipa`）+ wgt（`platform='ios'`，compilerVersion 5.24）。
- 官网 `/app/` 版本接口已同步 2.9.6（apk、ios_url 指向新 ipa，更新日志只列 APK 版本）。
- 内网下载 `/opt/dl/` 同步 apk 与 wgt。
