<?php
/**
 * ApiV2 - v2 接口公共工具（CORS / 响应规范 / 分页 / 参数解析 / 错误日志）
 *
 * 阶段 3「v2 接口逐个重写」约定（详见 server/api/v2/README.md）：
 *  - 响应包沿用 v1 的 {message, code, data}，保证切到 v2 后旧前端/App 无需发版
 *  - 列表接口额外返回顶层 pagination {limit, offset, page, page_size, total, total_pages, has_more}
 *  - 错误响应不暴露内部异常信息，细节只写 error_log
 *  - 分页/数值参数统一做类型与范围校验（上限 100），防跑飞查询
 *  - 缓存 key 沿用 v1 的业务前缀（如 articles:/announcements:/carousels:/recommend:images:），
 *    这样后台写接口已有的 Cache::forget('<前缀>:*') 能同时失效 v1 与 v2 缓存
 */
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Database.php';

class ApiV2 {
    /**
     * 初始化响应头并处理 OPTIONS 预检；所有 v2 接口入口第一行调用
     */
    public static function boot() {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
            // 已由 index.php 设置版本头时保留（如 /api/v3/ 复用 v2 实现时仍返回 v3）；直接访问 v2 文件时补 v2
            $hasVersionHeader = false;
            foreach (headers_list() as $h) {
                if (stripos((string)$h, 'X-API-Version:') === 0) { $hasVersionHeader = true; break; }
            }
            if (!$hasVersionHeader) header('X-API-Version: v2');

            $allowed = Config::get('api.allowed_origins', array('*'));
            if (!is_array($allowed)) $allowed = array('*');
            $origin = isset($_SERVER['HTTP_ORIGIN']) ? (string)$_SERVER['HTTP_ORIGIN'] : '';
            if ($origin !== '' && (in_array('*', $allowed, true) || in_array($origin, $allowed, true))) {
                header('Access-Control-Allow-Origin: ' . $origin);
                header('Access-Control-Allow-Credentials: true');
            } elseif (in_array('*', $allowed, true)) {
                header('Access-Control-Allow-Origin: *');
            }
            header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With, X-Admin-Token, X-Admin-Uid');
            header('Access-Control-Max-Age: 3600');
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
    }

    /**
     * 读取 JSON 请求体（兼容 application/json 与表单提交）；同一请求内只解析一次
     * @return array
     */
    public static function body() {
        static $parsed = null;
        if ($parsed !== null) return $parsed;
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true);
        if (!is_array($data)) $data = array();
        if (empty($data) && !empty($_POST) && is_array($_POST)) $data = $_POST;
        $parsed = $data;
        return $parsed;
    }

    /**
     * 成功响应：{message, code, data[, pagination]}
     * @param mixed $data
     * @param string $message
     * @param int $httpStatus
     * @param array|null $pagination 顶层分页信息（由 pagination() 生成）
     */
    public static function respond($data, $message = '成功', $httpStatus = 200, $pagination = null) {
        if (!headers_sent()) header('Content-Type: application/json; charset=UTF-8');
        $status = (int)$httpStatus;
        $resp = array(
            'message' => $message,
            'code' => $status,
            'data' => $data,
        );
        if ($pagination !== null) $resp['pagination'] = $pagination;
        $json = json_encode($resp, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            http_response_code(500);
            echo json_encode(array('message' => '响应编码失败', 'code' => 500), JSON_UNESCAPED_UNICODE);
            return;
        }
        http_response_code($status);
        echo $json;
    }

    /**
     * 错误响应：{message, code}（不含 data，不暴露内部异常信息）
     */
    public static function fail($httpStatus, $message) {
        if (!headers_sent()) header('Content-Type: application/json; charset=UTF-8');
        $status = (int)$httpStatus;
        http_response_code($status);
        echo json_encode(array('message' => (string)$message, 'code' => $status), JSON_UNESCAPED_UNICODE);
    }

    /**
     * 构造顶层分页信息
     * @param int|null $total 总数；null 表示未完整枚举（如推荐流超出单次计算上限）
     * @param int $limit 每页条数；0 表示不分页（全部）
     * @param int $offset 偏移量
     * @param bool|null $hasMore total 为 null 时由调用方传入是否还有下一页
     * @return array
     */
    public static function pagination($total, $limit, $offset, $hasMore = null) {
        $limit = (int)$limit;
        $offset = max(0, (int)$offset);
        $page = $limit > 0 ? (int)floor($offset / $limit) + 1 : 1;
        if ($total === null) {
            return array(
                'limit' => $limit,
                'offset' => $offset,
                'page' => $page,
                'page_size' => $limit,
                'total' => null,
                'total_pages' => null,
                'has_more' => $hasMore === null ? false : (bool)$hasMore,
            );
        }
        $total = max(0, (int)$total);
        if ($limit > 0) {
            $totalPages = (int)ceil($total / $limit);
            $more = ($offset + $limit) < $total;
            $pageSize = $limit;
        } else {
            $totalPages = $total > 0 ? 1 : 0;
            $more = false;
            $pageSize = $total;
        }
        return array(
            'limit' => $limit,
            'offset' => $offset,
            'page' => $page,
            'page_size' => $pageSize,
            'total' => $total,
            'total_pages' => $totalPages,
            'has_more' => $more,
        );
    }

    /**
     * 解析分页参数：兼容 v1 的 limit/offset 与分页风格的 page/page_size
     *  - 参数齐全时以 offset 优先，其次按 page 计算
     *  - $defaultLimit = 0 表示未传分页参数时不分页（返回全部）
     *  - $maxLimit > 0 时对 limit 做上限保护
     * @param array $src 通常是 $_GET
     * @return array{limit:int, offset:int}
     */
    public static function parsePaging($src, $defaultLimit = 20, $maxLimit = 100) {
        if (!is_array($src)) $src = array();
        $limitRaw = null;
        foreach (array('limit', 'page_size', 'pageSize') as $k) {
            if (isset($src[$k]) && $src[$k] !== '' && is_numeric($src[$k])) {
                $limitRaw = (int)$src[$k];
                break;
            }
        }
        $hasPage = isset($src['page']) && $src['page'] !== '' && is_numeric($src['page']);

        if ($limitRaw === null) {
            $limit = (int)$defaultLimit;
            if ($limit === 0 && $hasPage) $limit = 20; // 仅传 page 时按每页 20 处理
        } else {
            $limit = $limitRaw;
        }
        if ($limit < 0) $limit = (int)$defaultLimit;
        if ($maxLimit > 0 && $limit > $maxLimit) $limit = (int)$maxLimit;
        // 防 ?limit=0 绕过上限（默认按页返回的接口不允许用 0 取全量）
        if ($limit === 0 && $maxLimit > 0 && (int)$defaultLimit > 0) $limit = (int)$defaultLimit;

        if (isset($src['offset']) && $src['offset'] !== '' && is_numeric($src['offset'])) {
            $offset = (int)$src['offset'];
            if ($offset < 0) $offset = 0;
        } elseif ($hasPage) {
            $page = max(1, (int)$src['page']);
            $offset = $limit > 0 ? ($page - 1) * $limit : 0;
        } else {
            $offset = 0;
        }
        if ($offset > 100000) $offset = 100000;

        return array('limit' => $limit, 'offset' => $offset);
    }

    /**
     * 读取整数参数；非数字/缺失返回默认值
     */
    public static function intParam($src, $key, $default = 0) {
        if (!is_array($src) || !isset($src[$key]) || $src[$key] === '' || !is_numeric($src[$key])) {
            return (int)$default;
        }
        return (int)$src[$key];
    }

    /**
     * LIKE 通配符转义（配合 SQL 中 ESCAPE '!' 使用，不依赖 sql_mode 的默认反斜杠转义）
     */
    public static function escapeLike($s) {
        return str_replace(array('!', '%', '_'), array('!!', '!%', '!_'), (string)$s);
    }

    /**
     * 获取数据库连接
     * @return PDO
     */
    public static function db() {
        $database = new Database();
        return $database->getConnection();
    }

    /**
     * 记录异常日志（不把细节返回给客户端）
     */
    public static function logError($tag, $e) {
        $msg = ($e instanceof Throwable) ? $e->getMessage() : (string)$e;
        error_log('[api/v2][' . $tag . '] ' . $msg);
    }
}
