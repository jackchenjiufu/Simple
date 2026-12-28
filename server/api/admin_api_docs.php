<?php
/**
 * admin_api_docs.php — 分版本文档管理（管理员）
 *
 * GET ?action=list            → 列出所有版本 + 各自已保存的接口文档
 * POST action=save {version, docs} → 保存某版本的完整接口文档（自动建版本）
 * POST action=delete {version}    → 删除某版本的文档文件
 *
 * 存储：server/api/docs/{version}.json（纯文件，无数据库依赖）
 * 安全：version 白名单 ^v\d+$，防路径穿越。
 *
 * 说明：与 admin_v2api.php 同一套「文件操作 + 管理员鉴权」结构。
 */
require_once __DIR__ . '/../config/Session.php';
Session::start();
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");
header("Access-Control-Allow-Origin: *");

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

require_once __DIR__ . '/admin_auth.php';
checkAdminAuth();

$method = $_SERVER['REQUEST_METHOD'];
$input = $method === 'POST' ? (json_decode(file_get_contents('php://input'), true) ?: []) : [];
$action = isset($_GET['action']) ? trim($_GET['action']) : (isset($input['action']) ? trim($input['action']) : 'list');

$DOCS_DIR = __DIR__ . '/docs';

/** 校验版本号：仅 v + 数字 */
function validVersion($version) {
    return is_string($version) && preg_match('/^v\d+$/', $version);
}

/** 读取某版本文档；不存在返回 null */
function readDocs($version) {
    global $DOCS_DIR;
    $file = $DOCS_DIR . '/' . $version . '.json';
    if (!is_file($file)) return null;
    $raw = file_get_contents($file);
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

/** 扫描 docs 目录，返回已存在的版本号列表 */
function listVersions() {
    global $DOCS_DIR;
    $versions = array();
    if (is_dir($DOCS_DIR)) {
        foreach (glob($DOCS_DIR . '/v*.json') as $f) {
            $name = basename($f, '.json');
            if (validVersion($name)) $versions[] = $name;
        }
    }
    sort($versions);
    return $versions;
}

try {
    if ($method === 'POST' && $action === 'save') {
        $version = trim($input['version'] ?? '');
        if (!validVersion($version)) {
            http_response_code(400);
            echo json_encode(array('code' => 400, 'message' => '无效的版本号（须为 v1/v2/...）'), JSON_UNESCAPED_UNICODE);
            exit;
        }
        $docs = $input['docs'] ?? array();
        if (!is_array($docs)) {
            http_response_code(400);
            echo json_encode(array('code' => 400, 'message' => 'docs 须为数组'), JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (!is_dir($DOCS_DIR)) { if (!mkdir($DOCS_DIR, 0755, true)) { http_response_code(500); echo json_encode(array('code'=>500,'message'=>'目录创建失败（无写入权限）'), JSON_UNESCAPED_UNICODE); exit; } }
        $json = json_encode($docs, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        if (file_put_contents($DOCS_DIR . '/' . $version . '.json', $json) === false) {
            http_response_code(500);
            echo json_encode(array('code' => 500, 'message' => '保存失败（目录无写入权限）'), JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo json_encode(array('code' => 200, 'message' => '已保存 ' . $version . ' 版本文档（' . count($docs) . ' 个接口）', 'data' => array('version' => $version, 'count' => count($docs))), JSON_UNESCAPED_UNICODE);

    } elseif ($method === 'POST' && $action === 'delete') {
        $version = trim($input['version'] ?? '');
        if (!validVersion($version)) {
            http_response_code(400);
            echo json_encode(array('code' => 400, 'message' => '无效的版本号'), JSON_UNESCAPED_UNICODE);
            exit;
        }
        $file = $DOCS_DIR . '/' . $version . '.json';
        if (!is_file($file)) {
            echo json_encode(array('code' => 200, 'message' => $version . ' 文档不存在'), JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (!unlink($file)) {
            http_response_code(500);
            echo json_encode(array('code' => 500, 'message' => '删除失败'), JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo json_encode(array('code' => 200, 'message' => '已删除 ' . $version . ' 文档'), JSON_UNESCAPED_UNICODE);

    } else { // list — 返回所有已保存版本文档
        $versions = listVersions();
        $result = array();
        foreach ($versions as $v) {
            $result[$v] = readDocs($v);
        }
        echo json_encode(array(
            'code' => 200,
            'message' => '成功',
            'data' => array(
                'versions' => $versions,
                'docs' => $result
            )
        ), JSON_UNESCAPED_UNICODE);
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(array('code' => 500, 'message' => '操作失败: ' . $e->getMessage()), JSON_UNESCAPED_UNICODE);
}