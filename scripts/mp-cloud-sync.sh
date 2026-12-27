#!/bin/bash
# 把云函数同步进小程序编译产物 + 修正 appid
# 原因：uni-app 编译会重建 unpackage/dist/build/mp-weixin，cloudfunctions 不会自动带过去；
#       HBuilderX 未登录 DCloud 时 project.config.json 的 appid 会写成 touristappid。
# 用法：bash scripts/mp-cloud-sync.sh
set -e
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DIST="$ROOT/unpackage/dist/build/mp-weixin"
APPID="wxea022e02d32e8f74"

[ -d "$DIST" ] || { echo "先编译：D:\\HBuilderX515\\cli.exe publish --platform mp-weixin --project \"E:\\poo\\doo\""; exit 1; }

rm -rf "$DIST/cloudfunctions"
cp -r "$ROOT/cloudfunctions" "$DIST/cloudfunctions"
echo "已同步云函数 -> $DIST/cloudfunctions"

python - "$DIST/project.config.json" "$APPID" <<'PY'
import io, sys, re
p, appid = sys.argv[1], sys.argv[2]
s = io.open(p, encoding='utf-8').read()
s2 = re.sub(r'"appid":\s*"[^"]*"', '"appid": "%s"' % appid, s)
io.open(p, 'w', encoding='utf-8').write(s2)
print('appid ->', appid if appid in s2 else 'FAILED')
PY
