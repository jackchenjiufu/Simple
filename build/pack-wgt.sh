#!/usr/bin/env bash
# DOO wgt 热更新包构建脚本
#
# 与 pack-app.sh 共用同一套 5.15 离线编译器：热更新包也必须带正确的 compilerVersion，
# 否则装进 App 后运行时仍会比对版本并弹窗告警。
#
# 版本号规则（2026-10-18 起）：
#   版本号只属于 APK。wgt 不单独升号，而是「当前 APK 版本 + '.' + 构建时分」，
#   例如 APK 2.9.4 上打的热更新包版本是 2.9.4.1855。
#   原因：wgt 抢号和 APK 同号会导致两个问题 —— APK 号被跳空，
#   以及同号的热更新包因为「版本没变大」装不进去。
#   wgt 的 versionCode 与已装 APK 相同，plus.runtime.install(force:true) 可覆盖安装。
#
# 用法: bash build/pack-wgt.sh
#
# 环境变量（换机器只需设置这些，不再改脚本）：
#   HBUILDERX_OFFLINE_SDK  HBuilderX 离线 SDK 目录（必填，目录名需含 @版本号，如 Android-SDK@5.15.82650_20260710）
#   HBUILDERX_HOME         HBuilderX 安装目录（必填，如 D:\HBuilderX515；Git Bash 风格路径会自动转 Windows 路径）
#   HBUILDERX_NODE         HBuilderX 自带 node 可执行文件（必填，如 /d/HBuilderX515/plugins/node18/node.exe）
#   DOO_PROJ               项目根目录（可选，默认取本脚本所在仓库根目录）
#   DOO_PROJ_WIN           项目根的 Windows 路径（可选，默认用 cygpath 自动转换）
#   DOO_PACK_OUT_DIR       输出目录（可选，默认 $HOME）
# 产物: $DOO_PACK_OUT_DIR/app_wgt_v<版本>_<时间戳>.wgt
#       版本号写在 $DOO_PACK_OUT_DIR/app_wgt_version.txt

set -euo pipefail

PROJ="${DOO_PROJ:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
if [ -z "${HBUILDERX_OFFLINE_SDK:-}" ]; then
  echo "!! 请设置 HBUILDERX_OFFLINE_SDK（HBuilderX 离线 SDK 目录，如 /d/offline-sdk/Android-SDK@5.15.82650_20260710）" >&2
  exit 1
fi
if [ -z "${HBUILDERX_HOME:-}" ]; then
  echo "!! 请设置 HBUILDERX_HOME（HBuilderX 安装目录，如 D:\\HBuilderX515）" >&2
  exit 1
fi
if [ -z "${HBUILDERX_NODE:-}" ]; then
  echo "!! 请设置 HBUILDERX_NODE（HBuilderX 自带的 node，如 /d/HBuilderX515/plugins/node18/node.exe）" >&2
  exit 1
fi
SDK_ROOT="$HBUILDERX_OFFLINE_SDK"
# HBuilderX 的 Windows 版 node 需要 Windows 风格路径
HBUILDERX_HOME="${HBUILDERX_HOME%/}"
if [[ "$HBUILDERX_HOME" == /* ]]; then
  HBUILDERX_HOME="$(cygpath -w "$HBUILDERX_HOME" 2>/dev/null || echo "$HBUILDERX_HOME")"
fi
if [ -z "${DOO_PROJ_WIN:-}" ]; then
  PROJ_WIN="$(cygpath -w "$PROJ" 2>/dev/null || true)"
else
  PROJ_WIN="$DOO_PROJ_WIN"
fi
if [ -z "$PROJ_WIN" ]; then
  echo "!! 无法把 $PROJ 转换成本机 Windows 路径，请设置 DOO_PROJ_WIN（如 E:\\poo\\doo）" >&2
  exit 1
fi
OUT_DIR="${DOO_PACK_OUT_DIR:-$HOME}"
HX_CLI_W="${HBUILDERX_HOME}\\plugins\\uniapp-cli-vite"
NODE="$HBUILDERX_NODE"
OUT="$PROJ/unpackage/dist/build/app-plus"

SDK_VER=$(basename "$SDK_ROOT" | sed -E 's/.*@([0-9]+\.[0-9]+).*/\1/')
if [ -z "$SDK_VER" ]; then echo "无法从 $SDK_ROOT 解析 SDK 版本"; exit 1; fi
echo "== SDK 版本: $SDK_VER"

MANIFEST_VALUES=$(python - "$PROJ_WIN/manifest.json" <<'PY'
import io, json, sys
m = json.load(io.open(sys.argv[1], encoding='utf-8'))
print(m['versionName'], m['versionCode'])
PY
)
read -r VN VC <<< "$MANIFEST_VALUES"
STAMP_NAME=$(date +%Y%m%d%H%M)
# wgt 版本 = APK 版本 + 构建时分（保证同号 APK 上多次热更新也能按版本递增装进去）
WGT_VER="$VN.${STAMP_NAME:8:4}"
echo "== wgt 版本: $WGT_VER （APK $VN / $VC，不升 APK 号）"

echo "== 编译前端资源（compilerVersion=$SDK_VER）"
rm -rf "$OUT"
export UNI_PLATFORM=app NODE_ENV=production
export UNI_INPUT_DIR="$PROJ_WIN"
export UNI_OUTPUT_DIR="$PROJ_WIN\\unpackage\\dist\\build\\app-plus"
export UNI_CLI_CONTEXT="$HX_CLI_W"
MSYS_NO_PATHCONV=1 UNI_COMPILER_VERSION="$SDK_VER" \
  "$NODE" "$HX_CLI_W\\node_modules\\@dcloudio\\vite-plugin-uni\\bin\\uni.js" build -p app

STAMP=$(grep -o '"compilerVersion":"[^"]*"' "$OUT/app-config-service.js" | head -1 | sed -E 's/.*:"([^"]*)".*/\1/')
if [ "$STAMP" != "$SDK_VER" ]; then
  echo "!! 产物 compilerVersion=$STAMP，与 SDK $SDK_VER 不一致，终止"; exit 1
fi
echo "== 资源 OK: compilerVersion=$STAMP"

# 本次修复必须在产物里：状态栏遮罩 + 服务详情页
if grep -q 'sb-mask' "$OUT/app-service.js"; then
  echo "== 校验通过: 产物含状态栏遮罩 sb-mask"
else
  echo "!! 产物里没有 sb-mask，说明改的源码没被编进来，终止"; exit 1
fi
if grep -q 'pages/monitor/service' "$OUT/app-service.js"; then
  echo "== 校验通过: 产物含服务详情页 pages/monitor/service"
else
  echo "!! 产物里没有服务详情页，终止"; exit 1
fi

# 仪表板页签必须真的编进来（数据源 Grafana，走后端 /monitor/dashboard）
if grep -q 'Grafana' "$OUT/app-service.js" && grep -q '仪表板' "$OUT/app-service.js"; then
  echo "== 校验通过: 产物含仪表板页签 + Grafana 数据源"
else
  echo "!! 产物里没有仪表板页签，终止"; exit 1
fi

# 播放页必须是「先竖屏就地播 + 全屏用 video 控制条右下角原生按钮」（安卓/iOS 通用，能点到）
if grep -q '正在全屏播放' "$OUT/app-service.js" && grep -q 'show-fullscreen-btn' "$OUT/app-service.js" && grep -q 'vslide-gesture' "$OUT/app-service.js"; then
  echo "== 校验通过: 产物含播放页竖屏播放 + 原生全屏按钮 + 亮度/音量手势"
else
  echo "!! 产物里没有播放页竖屏/全屏逻辑，说明改的源码没被编进来，终止"; exit 1
fi
# 顶部是「状态栏下一条 44rpx 薄黑条，放返回箭头 + 剧名」：剧名必须有，压不住 video 的覆盖层写法不能再出现
if grep -q 'back-white.png' "$OUT/app-service.js" && grep -q 'tbar' "$OUT/app-service.js"; then
  if grep -q 'tb-name' "$OUT/app-service.js"; then
    echo "== 校验通过: 顶部薄标题条带剧名 tb-name"
  else
    echo "!! 产物里没有顶部剧名 tb-name，终止"; exit 1
  fi
  if grep -qE 'pg-back|back-fab|playertop-grad' "$OUT/app-service.js"; then
    echo "!! 产物里还留着真机压不住的原生返回胶囊（pg-back/back-fab），终止"; exit 1
  fi
  echo "== 校验通过: 顶部薄标题条（返回箭头 + 剧名，无覆盖层）"
else
  echo "!! 产物里没有顶部返回条，说明顶部改造没编进来，终止"; exit 1
fi
# 旧的「顶部右侧全屏胶囊 tb-fs」必须已删掉（真机上点不到的那版）
if grep -q 'tb-fs' "$OUT/app-service.js"; then
  echo "!! 产物里还有旧的全屏胶囊 tb-fs，终止"; exit 1
fi
# 播放区按片源真实比例收紧（2.39:1 电影不再上下留黑边）必须编进来
# 说明：函数名在生产包里会被压缩，所以用模板里的静态标记 data-sr 来判断
if grep -q 'data-sr' "$OUT/app-service.js"; then
  echo "== 校验通过: 产物含按片源比例收紧播放区（data-sr）"
else
  echo "!! 产物里没有按片源比例收紧播放区（data-sr），终止"; exit 1
fi
# 告警系统通知（App 自己轮询告警接口 + 本地通知）必须编进来
if grep -q 'apush_seen' "$OUT/app-service.js"; then
  echo "== 校验通过: 产物含告警本地通知 apush_seen"
else
  echo "!! 产物里没有告警本地通知（apush_seen），终止"; exit 1
fi

# 影片详情页必须真的编进来（点海报先进详情页，再选播放/选集）
if grep -q '正在读取影片信息' "$OUT/app-service.js" && grep -q 'pages/monitor/detail' "$OUT/app-service.js" && grep -q 'ep-pic' "$OUT/app-service.js" && grep -q 'ep-name' "$OUT/app-service.js"; then
  echo "== 校验通过: 产物含影片详情页"
else
  echo "!! 产物里没有影片详情页，终止"; exit 1
fi

# 更新提示抽屉必须真的编进来，且「立即更新」指向版本更新页（2.9.3 起下载统一走那个页面）
if grep -q 'update-sheet' "$OUT/app-service.js" && grep -q 'pages/info/check-update' "$OUT/app-service.js"; then
  echo "== 校验通过: 产物含更新提示抽屉 + 跳转版本更新页"
else
  echo "!! 产物里没有更新提示抽屉或跳转目标，终止"; exit 1
fi

# 告警页签必须直接铺开全量内容（组件已编入、且不再有「查看全部」跳页）
if grep -q 'fchip' "$OUT/app-service.js" && grep -q '确认是真人' "$OUT/app-service.js"; then
  echo "== 校验通过: 产物含告警页签面板（统计/筛选/分组/裁决抽屉）"
else
  echo "!! 产物里没有告警面板，说明组件没被编进去，终止"; exit 1
fi
if grep -q '查看全部' "$OUT/app-service.js"; then
  echo "!! 产物里还有「查看全部」，说明跳独立告警页的入口没删干净，终止"; exit 1
fi

# 服务器卡片详情抽屉必须编进来（网口状态 / 监听端口 / 日志，同页弹出）
if grep -q 'hdx-nic' "$OUT/app-service.js" && grep -q '监听端口' "$OUT/app-service.js"; then
  echo "== 校验通过: 产物含主机详情抽屉（网口/端口/日志）"
else
  echo "!! 产物里没有主机详情抽屉，说明改动没被编进来，终止"; exit 1
fi

# 监控页签仅超级管理员可见（2.8.6）：权限工具与守卫必须真的编进来
if grep -q '该功能仅超级管理员可见' "$OUT/app-service.js" && grep -q 'setTabBarItem' "$OUT/app-service.js"; then
  echo "== 校验通过: 产物含超管权限守卫 + 页签显隐"
else
  echo "!! 产物里没有超管权限守卫，说明 perm.js 没被编进来，终止"; exit 1
fi

WGT="$OUT_DIR/app_wgt_v${VN//./_}_${STAMP_NAME}.wgt"
echo "$WGT_VER" > "$OUT_DIR/app_wgt_version.txt"

# wgt 就是 app-plus 产物的 zip（根目录直接是 manifest.json / app-service.js）
# 必须写入目录条目：plus.runtime.install 的解压器不会自动创建父目录，
# 少了 "pages/"、"static/" 这些条目，子目录里的 *.css 和图片会装不进去 ——
# 表现就是 JS 正常跑、页面样式全丢（白底纯文本）。
rm -f "$WGT"
cd "$OUT"
python - "$WGT" <<'PY'
import os, sys, zipfile
target = sys.argv[1]
root = os.getcwd()

dirs, files = [], []
for dirpath, dirnames, filenames in os.walk(root):
    dirnames.sort()
    for d in dirnames:
        p = os.path.join(dirpath, d)
        dirs.append(os.path.relpath(p, root).replace('\\', '/') + '/')
    for fn in sorted(filenames):
        p = os.path.join(dirpath, fn)
        files.append((p, os.path.relpath(p, root).replace('\\', '/')))

with zipfile.ZipFile(target, 'w', zipfile.ZIP_DEFLATED, compresslevel=9) as z:
    for d in sorted(dirs):
        z.writestr(zipfile.ZipInfo(d), b'')
    for p, arc in files:
        z.write(p, arc)
print(f"   打包 {len(files)} 个文件 + {len(dirs)} 个目录条目")
PY

# 复核：目录条目必须在，否则装到手机上是「无样式」
python - "$WGT" <<'PY'
import sys, zipfile
z = zipfile.ZipFile(sys.argv[1])
names = set(z.namelist())
need = ['pages/', 'pages/monitor/', 'static/', 'static/img/', 'static/img/icons/']
miss = [n for n in need if n not in names]
if miss:
    raise SystemExit(f"!! wgt 缺少目录条目: {miss}")
if z.testzip() is not None:
    raise SystemExit("!! wgt CRC 校验失败")
print("   复核通过：目录条目齐全、CRC 正常")
PY

echo
echo "== 完成: $WGT"
echo "   大小: $(stat -c %s "$WGT") 字节"
echo "   MD5 : $(md5sum "$WGT" | cut -d' ' -f1)"
echo "   版本: $VN ($VC)，compilerVersion=$STAMP"
