# server/api/v2 —— v2 接口目录（阶段 3：逐接口重写）

> 方案依据：根目录 `方案-Redis缓存与API版本控制.md` 第三章 3.2「阶段 3：按接口逐个提供真正的 v2 实现」
> —— 需要新逻辑/大改的接口把实现放进 `server/api/v2/`，**v1 原文件冻结不动**；v2 稳定后再给 v1 加 `Deprecation` 头并规划下线。

## 1. 路由与加载规则

- `server/api/index.php` 解析 URL 版本前缀（`/api/v2/xxx.php` → `apiVersion = 2`），响应带 `X-API-Version: vN`。
- **v2 目录优先**：`apiVersion >= 2` 且 `server/api/v2/<resource>.php` 存在时，直接 `require` 该文件（对所有资源生效，包括 `index.php` 里原本走 Service 的 RESTful 路由 `content`/`auth`/`users`/`carousels`）。
- **v1 fallback**：`server/api/v2/<resource>.php` 不存在时，继续走 v1 根目录文件（或 index.php 内置处理器），行为不变。
- nginx 直指 `/api/v2/*.php` 时不经过 `index.php`，**必须有物理文件**；服务器上可用 `server/api/sync_v2.sh` 为其余 v1 接口补软链（`v2/xxx.php -> ../xxx.php`）。
- 资源名只允许 `[A-Za-z0-9_]`（`index.php` 已做白名单校验）。
- v2 文件必须自包含：直接访问（不走 index.php）时也要能工作，因此每个 v2 文件自行 `require_once __DIR__ . '/../../config/ApiV2.php'`（含 Config/Database）与 `Cache.php`，并调用 `ApiV2::boot()` 输出 CORS/JSON/`X-API-Version` 头与处理 `OPTIONS`。

## 2. v2 响应与字段规范

统一公共工具：`server/config/ApiV2.php`（类 `ApiV2`）。

### 2.1 响应包（兼容 v1）

```json
{ "message": "获取成功", "code": 200, "data": ... }
```

- 保留 v1 `{message, code, data}` 结构与全部 v1 字段名/含义，切到 v2 后旧 App / admin-vue 无需发版。
- 成功/失败均使用对应 HTTP 状态码，`code` 与 HTTP 状态码一致（200/201/400/401/403/404/405/500）。
- **不返回内部异常信息**（v1 部分接口会回传 `$e->getMessage()` / `error` 字段）；细节只写 `error_log('[api/v2][tag] ...')`。
- 列表接口额外返回**顶层** `pagination` 对象：

```json
{
  "limit": 20, "offset": 0, "page": 1, "page_size": 20,
  "total": 123, "total_pages": 7, "has_more": true
}
```

  - `limit = 0` 表示不分页（返回全部）：此时 `page_size = total`、`total_pages = total > 0 ? 1 : 0`、`has_more = false`。
  - 推荐流 `total` 可能为 `null`（未完整枚举，见下）。

### 2.2 分页参数

`ApiV2::parsePaging($_GET, $defaultLimit, $maxLimit)` 同时支持：

- v1 风格：`limit` + `offset`
- 分页风格：`page` + `page_size`（别名 `pageSize`）
- 优先级：显式 `offset` 优先；只有 `page` 时 `offset = (page - 1) * limit`
- 上限保护：`limit` 超过上限（一般 100）自动截断；负值/非数字回退默认值；`offset` 上限 100000

### 2.3 安全 / 性能

- 输入校验：类型强制转换、长度上限、必填校验；`LIKE` 分类筛选使用 `ApiV2::escapeLike()` 转义通配符（`ESCAPE '!'`）。
- 管理写操作使用 `admin_auth.php` 的 `checkAdminAuth('<权限>')`（Session + Token 双模式）；v2 路径从 `v2/` 目录 require 时用 `dirname(__DIR__) . '/admin_auth.php'`。
- 所有 SQL 使用预处理绑定；排序增加 `id` 兜底保证翻页稳定。
- 缓存 key 沿用 v1 的业务前缀，保证后台已有的 `Cache::forget('<前缀>:*')` 同时失效 v1/v2 缓存：
  - 文章：`articles:v2:list:<md5(category)>:<limit>:<offset>`（TTL 600s，匹配 `articles:*`）
  - 公告：`announcements:v2:list`（TTL 300s，匹配 `announcements:*`）
  - 轮播：`carousels:v2:list`（TTL 600s，匹配 `carousels:*`）
  - 推荐：`recommend:images:v2:<uid|anon>:<pool>:<scope>:<md5(algo)>`（TTL 600s，匹配 `recommend:images:*`）；视觉指纹分组沿用 `recommend:imgfp:groupmap` 共享缓存
  - 站点信息：`site_info:v2`（TTL 300s，后台 `admin_system_config.php` 保存站点信息后 `Cache::forget('site_info:*')`）
- 结果池上限：推荐单次计算池最多 200 条（`V2_REC_MAX_POOL`），避免无界查询。

## 3. 第一批 v2 真实实现（阶段 3 开工）

| 接口 | 文件 | v2 改动摘要 |
|---|---|---|
| 文章列表 | `v2/get_articles.php` | 分页 page/page_size + limit/offset（上限 100）；顶层 pagination；稳定排序 `created_at DESC, id DESC`；分类 LIKE 转义 + 长度校验；数值字段 int 归一；excerpt 仅超长加省略号；独立 v2 缓存 key；异常不回传内部信息 |
| 公告 | `v2/announcements.php` | 读支持 POST action（兼容 v1）与 GET；默认返回全部（兼容公告详情页按 id 查找），可选分页；写操作（增/改/删）保留 `manage_announcements` 权限 + 长度/必填/存在性校验；写后清 `announcements:*`；异常不回传内部信息 |
| 轮播图 | `v2/get_carousels.php` | 独立实现（取代转发壳）；保留 `link_type/link_id/link_url` 与图片 URL 规范化；新增 `is_active` 字段；数值字段 int 归一；支持 limit/offset 分页；独立 v2 缓存 key |
| 图片推荐 | `v2/recommend_images.php` | 独立实现（算法逻辑与 v1 一致，函数加 `v2_` 前缀）；`limit` 默认 50、上限 100，新增 `offset`；顶层 pagination（池触顶时 `total=null`）；单次计算池上限 200；参数校验；独立 v2 缓存 key |
| 站点信息 | `v2/site_info.php` | 去掉请求路径里的 `CREATE TABLE` DDL；单次 `IN (...)` 查询 + 300s 缓存；表缺失/异常降级默认值；`service_url` 按 HTTPS/`X-Forwarded-Proto` 动态协议并过滤 Host 非法字符 |

其余 `v2/*.php` 仍是转发到 v1 的薄包装（或独立实现如 `admin_api_monitor.php`），未列入本批。

## 4. 新增一个 v2 真实实现的步骤

1. 复制 v1 接口的契约（路径/方法/参数/字段名），在 `server/api/v2/<name>.php` 自包含重写。
2. 顶部 `require_once __DIR__ . '/../../config/ApiV2.php';` + `require_once __DIR__ . '/../../config/Cache.php';` + `ApiV2::boot();`。
3. 用 `ApiV2::respond/fail/parsePaging/pagination` 统一输出；不泄露异常信息。
4. 缓存 key 用 `<原业务前缀>:v2:...`，确保后台已有 forget 前缀能覆盖。
5. 若给 RESTful 路由（`content`/`auth`/`users`/`carousels`）提供 v2 文件，`index.php` 会自动优先加载，无需改路由。
6. 更新 `server/api/docs/v2.json` 与本 README 的接口表。
7. 无 PHP CLI 时：人工逐行复查语法，部署前在服务器 `php -l server/api/v2/<name>.php`。

## 5. 部署/验证注意

- **服务器旧软链覆盖风险**：若线上 `server/api/v2/<name>.php` 之前由 `sync_v2.sh` 建成了指向 `../<name>.php` 的软链，直接用 `scp`/`cp` 覆盖会**跟随软链写进 v1 文件**。部署新增的 v2 真实实现前先 `rm -f server/api/v2/<name>.php` 再上传（或 `cp --remove-destination`）。
- `sync_v2.sh` 只补缺失软链、不覆盖已有条目：本批 5 个接口为物理文件，不会被它改回软链。
- 冒烟：
  - `curl -i .../api/v2/get_articles.php?limit=2` 看 `X-API-Version: v2`、`data.articles` 与 `pagination`
  - `curl -i .../api/v2/announcements.php`（GET）与 `-X POST -d '{"action":"get_announcements"}'` 均返回列表
  - `curl .../api/v2/get_carousels.php` 返回含 `link_type/link_id/link_url/is_active`
  - `curl '.../api/v2/recommend_images.php?user_id=1&limit=10'` 看 `data.type/title/items` 与 `pagination`
  - `curl .../api/v2/site_info.php` 字段与 v1 一致
  - 未建 v2 文件的接口（如 `login.php`）走 `/api/v2/login.php` 仍 fallback v1 正常返回

## 6. 后续（阶段 3 剩余 / 生命周期）

- 继续按「高频/关键优先」补其余接口的真实 v2 实现（候选：`content` RESTful 路由、`overtime`、`get_user_articles`、`comments`、`messages` 等）。
- v2 稳定一段时间后：给 v1 响应加 `Deprecation: version="1"` 头，文档标注下线日期，最后移除 `index.php` 的 v1 fallback 分支。
