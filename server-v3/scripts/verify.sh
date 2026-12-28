#!/usr/bin/env bash
# DOO V3 合并门验收：tsc 构建 → dist 与运行目录逐文件比对 → 冒烟
#
# 用法：
#   bash scripts/verify.sh                # 默认：build + 严格 diff + 冒烟(线上 127.0.0.1:3100)
#   ALLOW_DIFF=1 bash scripts/verify.sh   # 分支未上线时：diff 只报告不判失败
#   BASE_URL=http://127.0.0.1:3101/api/v3 bash scripts/verify.sh   # 冒烟打临时实例
#
# 环境变量：
#   SRC_DIR     源码仓库目录（默认 /www/server/doo-node-v3-src）
#   RUN_DIR     线上运行目录（默认 /www/server/doo-node-v3）
#   SMOKE       冒烟脚本路径（默认 /root/doo-v3-backups/smoke_v3.sh，回退 ./scripts/smoke_v3.sh）
#   ALLOW_DIFF  1 = dist 有差异时仅告警不失败（用于尚未部署的分支）
#   BASE_URL    传给 smoke_v3.sh 的 base url
set -uo pipefail

SRC_DIR="${SRC_DIR:-/www/server/doo-node-v3-src}"
RUN_DIR="${RUN_DIR:-/www/server/doo-node-v3}"
BASE_URL="${BASE_URL:-http://127.0.0.1:3100/api/v3}"
NODE_BIN="${NODE_BIN:-/opt/node22/bin}"
SMOKE="${SMOKE:-}"
if [ -z "$SMOKE" ]; then
  if [ -f /root/doo-v3-backups/smoke_v3.sh ]; then
    SMOKE=/root/doo-v3-backups/smoke_v3.sh
  else
    SMOKE="$SRC_DIR/scripts/smoke_v3.sh"
  fi
fi

fail=0
export PATH="$NODE_BIN:$PATH"
cd "$SRC_DIR" || exit 2

echo "== [1/3] tsc build =="
npm run build
rc=$?
if [ $rc -ne 0 ]; then
  echo "BUILD FAIL (rc=$rc)"
  exit 1
fi

echo "== [2/3] diff -rq src/dist vs run/dist =="
diff -rq "$SRC_DIR/dist" "$RUN_DIR/dist"
drc=$?
if [ $drc -ne 0 ]; then
  if [ "${ALLOW_DIFF:-0}" = "1" ]; then
    echo "DIFF WARN (rc=$drc)：与运行目录不一致（ALLOW_DIFF=1，仅告警）"
  else
    echo "DIFF FAIL (rc=$drc)：src/dist 与运行目录 dist 不一致"
    fail=$((fail+1))
  fi
else
  echo "DIFF OK：dist 与运行目录逐文件一致"
fi

echo "== [3/3] smoke (${BASE_URL}) =="
if [ ! -f "$SMOKE" ]; then
  echo "SMOKE FAIL：找不到冒烟脚本 $SMOKE"
  fail=$((fail+1))
else
  bash "$SMOKE" "$BASE_URL"
  src=$?
  if [ $src -ne 0 ]; then
    fail=$((fail+1))
  fi
fi

echo "==============="
if [ $fail -eq 0 ]; then
  echo "VERIFY PASS"
else
  echo "VERIFY FAIL ($fail)"
fi
exit $fail
