#!/bin/bash
# sync_v2.sh - v2 接口注册表同步（方案 B）
#
# 原理：v2/ 目录本质是"接口注册表"，nginx 直接按文件路径执行 PHP 并命中此处。
#       App 前端基址 = /doo/server/api/v2/，任何新增接口若在 v2 缺同名条目就会 404。
# 本脚本让 api/*.php 与 v2/ 保持同步：凡 v2 缺失的同名条目，自动补软链 -> ../同名文件。
# 幂等：可反复执行；只补缺失，不删改已有条目，不追逐 real 文件。
#
# 用法：
#   bash sync_v2.sh            # 补齐所有缺失软链
#   bash sync_v2.sh --report   # 只报告，不改动
#
# 排除白名单：这些文件不应出现在 v2（内部/初始化/构建类），用 EXCLUDE 数组声明。
#   空数组 = 全量镜像（当前线上即此形态）。按需往数组里加文件名即可。
EXCLUDE=(
  # deploy.php
  # init_database.php
  # crawl_*.php
)

cd "$(dirname "$0")"
V2DIR=./v2
REPORT_ONLY=0
[[ "$1" == "--report" ]] && REPORT_ONLY=1

mkdir -p "$V2DIR"

# 判定文件名是否命中 EXCLUDE 通配（支持 *）。未命中返回 1（不排除）
excluded() {
  local f="$1" pat
  for pat in "${EXCLUDE[@]}"; do
    [[ "$f" == $pat ]] && return 0   # 支持 glob 通配
  done
  return 1
}

missing=0
exists=0
excl=0
for f in *.php; do
  # 跳过隔离真实文件的 v2 内文件自身的副本（本脚本不涉及）
  b="$f"
  [[ -f "$f" ]] || continue
  excluded "$b" && { ((excl++)); continue; }
  if [[ -e "$V2DIR/$b" ]]; then
    ((exists++))
  else
    ((missing++))
    echo "MISSING v2/$b"
    if [[ $REPORT_ONLY == 0 ]]; then
      ln -s "../$b" "$V2DIR/$b" && echo "  -> created symlink v2/$b"
    fi
  fi
done

echo "-----------------------------------------"
echo "api/*.php 总数        : $(ls *.php | wc -l)"
echo "v2 已有条目同源       : $exists"
echo "被 EXCLUDE 排除       : $excl"
if [[ $REPORT_ONLY == 0 ]]; then
  echo "本次新增软链         : $missing"
else
  echo "本次应新增（--report）: $missing"
fi