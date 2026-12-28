#!/usr/bin/env python3
"""DOO V3 87 端点回归矩阵：对比两个实例（默认 A=线上 Nest10:3100，B=Nest11 临时:3101）。

用法：
  python3 scripts/regression_v3.py                 # 默认对比 3100 vs 3101
  python3 scripts/regression_v3.py --base-a URL --base-b URL --doc v3.json --json-out report.json

请求口径：按 docs/v3.json 的 87 个条目（88 个 method+path 组合）发匿名请求：
  - GET：不带 body
  - POST/PUT/PATCH/DELETE（写方法）：三种空 body 变体各测一次
      * no-body   : 不带 body、不带 Content-Type（Express 5 下 req.body === undefined 的元凶）
      * ct-empty  : Content-Type: application/json，body 为空（Content-Length: 0）
      * json-empty: Content-Type: application/json，body 为 {}
比较项：HTTP 状态码、信封 code/message、响应 JSON 顶层结构（键集合）、X-Request-Id 头。
附加断言：B（Nest11）在三种空 body 变体下不得返回 5xx（Express 5 兜底中间件的作用面）。
另加专项项（targeted）：PUT /content?id=1、DELETE /overtime、PATCH /content、POST /feedback、GET /content
  逐条断言 B 的期望状态码（400/401/404/200），确保空 body 落 400 而不是 500、GET 不受影响。
另加附加项（extras）：/health、/metrics 无 token、未定义路径 404、坏 JSON、admin_users 未鉴权。
不做写操作（无鉴权，全部请求都会在鉴权/参数校验处被拒；DELETE 不带 id>0，PUT 的空 body 不会改数据）。
"""
import argparse
import json
import sys
import time
import urllib.error
import urllib.request
from concurrent.futures import ThreadPoolExecutor

DEFAULT_DOC = '/www/wwwroot/139.196.185.197_7070/doo/server/api/docs/v3.json'
WRITE_METHODS = ('POST', 'PUT', 'PATCH', 'DELETE')
EMPTY_BODY_VARIANTS = ('no-body', 'ct-empty', 'json-empty')


def http_call(base, method, path, body_variant, body=None):
    url = base.rstrip('/') + path
    data = None
    headers = {'Accept': 'application/json'}
    if body is not None:
        data = body if isinstance(body, bytes) else body.encode('utf-8')
        headers['Content-Type'] = 'application/json'
    elif method in WRITE_METHODS:
        if body_variant == 'json-empty':
            data = b'{}'
            headers['Content-Type'] = 'application/json'
        elif body_variant == 'ct-empty':
            data = b''
            headers['Content-Type'] = 'application/json'
        # no-body: 不带 data / Content-Type
    req = urllib.request.Request(url, data=data, headers=headers, method=method)
    try:
        with urllib.request.urlopen(req, timeout=8) as r:
            code, raw, hdrs = r.status, r.read(), dict(r.headers)
    except urllib.error.HTTPError as ex:
        code, raw, hdrs = ex.code, ex.read(), dict(ex.headers or {})
    except Exception as ex:  # 连接失败等
        return {'status': 'ERR', 'raw': str(ex), 'env': None, 'keys': None, 'reqid': False}
    text = raw.decode('utf-8', 'replace')
    env = None
    keys = None
    try:
        j = json.loads(text)
        if isinstance(j, dict):
            keys = sorted(j.keys())
            env = {'code': j.get('code'), 'message': j.get('message')}
            data_val = j.get('data')
            if isinstance(data_val, dict):
                keys = keys + ['data:' + k for k in sorted(data_val.keys())[:20]]
            elif isinstance(data_val, list):
                keys = keys + ['data[]']
    except Exception:
        pass
    return {
        'status': code,
        'raw': text[:400],
        'env': env,
        'keys': keys,
        'reqid': bool(hdrs.get('X-Request-Id') or hdrs.get('x-request-id')),
    }


def load_cases(doc_path):
    doc = json.load(open(doc_path, encoding='utf-8'))
    cases = []
    for e in doc:
        p = e['path']
        prefix = '/doo/server/api/v3'
        if p.startswith(prefix):
            p = p[len(prefix):]
        if not p.startswith('/'):
            p = '/' + p
        for m in e['methods']:
            cases.append({'method': m.upper(), 'path': p, 'group': e.get('group', '')})
    return cases


def compare(a, b, method, variant):
    diffs = []
    if a['status'] != b['status']:
        diffs.append(f"status {a['status']}!={b['status']}")
    if a['env'] != b['env']:
        diffs.append(f"envelope {a['env']} != {b['env']}")
    if a['keys'] != b['keys']:
        diffs.append(f"keys {a['keys']} != {b['keys']}")
    if a['reqid'] != b['reqid']:
        diffs.append(f"X-Request-Id {a['reqid']}!={b['reqid']}")
    # 新增 5xx 才判失败：A/B 同为 5xx（如 /forgot_password 设计上的 503）不算回归
    if (method in WRITE_METHODS and variant in EMPTY_BODY_VARIANTS
            and isinstance(b['status'], int) and b['status'] >= 500
            and not (isinstance(a['status'], int) and a['status'] >= 500)):
        diffs.append(f"B_5XX(={b['status']}, A={a['status']})")
    return diffs


def run_one(args, c, v):
    a = http_call(args.base_a, c['method'], c['path'], v)
    b = http_call(args.base_b, c['method'], c['path'], v)
    return {'method': c['method'], 'path': c['path'], 'variant': v, 'group': c['group'],
            'a': a, 'b': b, 'diffs': compare(a, b, c['method'], v)}


# 专项断言：空 body + 路由/方法覆盖面（B 期望状态码）
TARGETED = [
    # 空 body 的三变体：PUT 有 id、路由在鉴权前就校验字段 → 必须 400 不是 500
    {'method': 'PUT', 'path': '/content?id=1', 'variant': 'no-body', 'expect_b': 400},
    {'method': 'PUT', 'path': '/content?id=1', 'variant': 'ct-empty', 'expect_b': 400},
    {'method': 'PUT', 'path': '/content?id=1', 'variant': 'json-empty', 'expect_b': 400},
    {'method': 'PUT', 'path': '/content', 'variant': 'no-body', 'expect_b': 400},
    # DELETE：鉴权在 body 读取之前 → 401，不得 500
    {'method': 'DELETE', 'path': '/overtime', 'variant': 'no-body', 'expect_b': 401},
    {'method': 'DELETE', 'path': '/overtime', 'variant': 'ct-empty', 'expect_b': 401},
    {'method': 'DELETE', 'path': '/overtime?id=0', 'variant': 'no-body', 'expect_b': 401},
    {'method': 'DELETE', 'path': '/overtime', 'variant': 'json-empty', 'expect_b': 401},
    # PATCH：本服务无 PATCH 路由 → 404（不是 500）
    {'method': 'PATCH', 'path': '/content', 'variant': 'no-body', 'expect_b': 404},
    {'method': 'PATCH', 'path': '/content', 'variant': 'ct-empty', 'expect_b': 404},
    {'method': 'PATCH', 'path': '/overtime', 'variant': 'no-body', 'expect_b': 404},
    # 空 body → 400 的原始哨兵
    {'method': 'POST', 'path': '/feedback', 'variant': 'no-body', 'expect_b': 400},
    {'method': 'POST', 'path': '/feedback', 'variant': 'ct-empty', 'expect_b': 400},
    {'method': 'POST', 'path': '/register', 'variant': 'ct-empty', 'expect_b': 400},
    # 既有设计行为（A/B 一致，非回归）：邮件后端仍留在 PHP 引擎
    {'method': 'POST', 'path': '/forgot_password', 'variant': 'no-body', 'expect_b': 503},
    # GET（无 body）不受影响
    {'method': 'GET', 'path': '/content?limit=1', 'variant': 'default', 'expect_b': 200},
    {'method': 'GET', 'path': '/site_info', 'variant': 'default', 'expect_b': 200},
    {'method': 'GET', 'path': '/overtime', 'variant': 'default', 'expect_b': 401},
]


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--base-a', default='http://127.0.0.1:3100/api/v3')
    ap.add_argument('--base-b', default='http://127.0.0.1:3101/api/v3')
    ap.add_argument('--doc', default=DEFAULT_DOC)
    ap.add_argument('--json-out', default='')
    ap.add_argument('--only', default='', help='只跑某个 path 包含子串的用例（调试）')
    ap.add_argument('--workers', type=int, default=4)
    args = ap.parse_args()

    cases = load_cases(args.doc)
    if args.only:
        cases = [c for c in cases if args.only in c['path']]
    jobs = []
    for c in cases:
        variants = EMPTY_BODY_VARIANTS if c['method'] in WRITE_METHODS else ('default',)
        for v in variants:
            jobs.append((c, v))
    with ThreadPoolExecutor(max_workers=args.workers) as pool:
        results = list(pool.map(lambda j: run_one(args, j[0], j[1]), jobs))

    expect_fails = []
    expect_total = 0
    if not args.only:
        for t in TARGETED:
            a = http_call(args.base_a, t['method'], t['path'], t['variant'])
            b = http_call(args.base_b, t['method'], t['path'], t['variant'])
            ok = (b['status'] == t['expect_b'])
            expect_total += 1
            if not ok:
                expect_fails.append(f"{t['method']} {t['path']} [{t['variant']}] expect {t['expect_b']} got {b['status']} (A={a['status']})")
            results.append({'method': t['method'], 'path': t['path'], 'variant': t['variant'],
                            'group': 'targeted', 'a': a, 'b': b,
                            'diffs': compare(a, b, t['method'], t['variant']) if not ok else [],
                            'expect_b': t['expect_b'], 'expect_ok': ok})

        # extras：health / metrics 无 token / 未知路径 / 坏 JSON / 未鉴权
        extras = [
            {'method': 'GET', 'path': '/health', 'variant': 'default', 'group': 'extras'},
            {'method': 'GET', 'path': '/metrics', 'variant': 'default', 'group': 'extras'},
            {'method': 'GET', 'path': '/__no_such_endpoint__', 'variant': 'default', 'group': 'extras'},
            {'method': 'POST', 'path': '/login', 'variant': 'bad-json', 'group': 'extras'},
            {'method': 'GET', 'path': '/admin_users', 'variant': 'default', 'group': 'extras'},
        ]
        for e in extras:
            body = '{bad' if e['variant'] == 'bad-json' else None
            a = http_call(args.base_a, e['method'], e['path'], e['variant'], body=body)
            b = http_call(args.base_b, e['method'], e['path'], e['variant'], body=body)
            diffs = []
            if a['status'] != b['status']:
                diffs.append(f"status {a['status']}!={b['status']}")
            if e['variant'] != 'bad-json' and a['env'] != b['env']:
                diffs.append(f"envelope {a['env']} != {b['env']}")
            if e['variant'] != 'bad-json' and a['keys'] != b['keys']:
                diffs.append(f"keys {a['keys']} != {b['keys']}")
            if a['reqid'] != b['reqid']:
                diffs.append(f"X-Request-Id {a['reqid']}!={b['reqid']}")
            results.append({'method': e['method'], 'path': e['path'], 'variant': e['variant'],
                            'group': e['group'], 'a': a, 'b': b, 'diffs': diffs})

    for r in results:
        mark = 'OK  ' if not r['diffs'] else 'DIFF'
        extra = ''
        if r.get('expect_b') is not None:
            extra = f" expectB={r['expect_b']} {'ok' if r.get('expect_ok') else 'FAIL'}"
        print(f"{mark} {r['method']:6} {r['path'][:44]:44} [{r['variant']:10}] "
              f"A={r['a']['status']} B={r['b']['status']}{extra}"
              + ('' if not r['diffs'] else ' | ' + '; '.join(r['diffs'])))
    total = len(results)
    bad = [r for r in results if r['diffs']]
    print('-------------------------------')
    print(f"MATRIX {'PASS' if not bad else 'FAIL'}: {total - len(bad)}/{total} 一致, {len(bad)} 差异")
    if not args.only:
        print(f"TARGETED {'PASS' if not expect_fails else 'FAIL'}: {expect_total - len(expect_fails)}/{expect_total} 断言通过")
        for f in expect_fails:
            print('  FAIL:', f)
    if args.json_out:
        with open(args.json_out, 'w', encoding='utf-8') as f:
            json.dump({'ts': time.strftime('%Y-%m-%d %H:%M:%S'), 'total': total,
                       'diff_count': len(bad), 'cases': results}, f, ensure_ascii=False, indent=1)
        print('detail:', args.json_out)
    return 0 if (not bad and not expect_fails) else 1


if __name__ == '__main__':
    sys.exit(main())
