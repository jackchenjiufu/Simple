#!/usr/bin/env bash
# DOO Android APK 打包脚本（离线 SDK）
#
# 解决的核心问题：uni-app 运行时会比对「前端资源的 compilerVersion」和「离线 SDK 的版本」，
# 不一致就弹窗告警（例如资源 5.24 / SDK 5.15）。HBuilderX 主程序是靠环境变量
# UNI_COMPILER_VERSION 注入这个值的，所以本脚本直接从 SDK 目录名解析出版本号并注入，
# 保证两者永远一致，不再需要事后改产物里的字符串。
#
# 用法: bash build/pack-app.sh
# 前置: 仓库根 manifest.json 里改好 versionName / versionCode
#
# 环境变量（换机器只需设置这些，不再改脚本）：
#   HBUILDERX_OFFLINE_SDK  HBuilderX 离线 SDK 目录（必填，目录名需含 @版本号，如 Android-SDK@5.15.82650_20260710）
#   HBUILDERX_HOME         HBuilderX 安装目录（必填，如 D:\HBuilderX515；Git Bash 风格路径会自动转 Windows 路径）
#   HBUILDERX_NODE         HBuilderX 自带 node 可执行文件（必填，如 /d/HBuilderX515/plugins/node18/node.exe）
#   DOO_PROJ               项目根目录（可选，默认取本脚本所在仓库根目录）
#   DOO_PROJ_WIN           项目根的 Windows 路径（可选，默认用 cygpath 自动转换）
#   DOO_PACK_OUT_DIR       APK 输出目录（可选，默认 $HOME）
# 产物: $DOO_PACK_OUT_DIR/Simple-DOO-<versionName>.apk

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
SHELL_PROJ="$SDK_ROOT/HBuilder-Integrate-AS"
MODULE="simpleDemo"
APPID="__UNI__F3BE11F"
HX_CLI_W="${HBUILDERX_HOME}\\plugins\\uniapp-cli-vite"
NODE="$HBUILDERX_NODE"
OUT="$PROJ/unpackage/dist/build/app-plus"

# 1. 从 SDK 目录名解析版本，如 Android-SDK@5.15.82650_20260710 -> 5.15
SDK_VER=$(basename "$SDK_ROOT" | sed -E 's/.*@([0-9]+\.[0-9]+).*/\1/')
if [ -z "$SDK_VER" ]; then echo "无法从 $SDK_ROOT 解析 SDK 版本"; exit 1; fi
echo "== SDK 版本: $SDK_VER"

# 2. 从 manifest.json 读版本号（唯一真值来源）
MANIFEST_VALUES=$(python - "$PROJ_WIN/manifest.json" <<'PY'
import io, json, sys
m = json.load(io.open(sys.argv[1], encoding='utf-8'))
print(m['versionName'], m['versionCode'])
PY
)
read -r VN VC <<< "$MANIFEST_VALUES"
echo "== 打包版本: $VN ($VC)"

# 3. 编译前端资源，compilerVersion 与 SDK 对齐
echo "== 编译前端资源（compilerVersion=$SDK_VER）"
rm -rf "$OUT"
export UNI_PLATFORM=app NODE_ENV=production
export UNI_INPUT_DIR="$PROJ_WIN"
export UNI_OUTPUT_DIR="$PROJ_WIN\\unpackage\\dist\\build\\app-plus"
export UNI_CLI_CONTEXT="$HX_CLI_W"
# MSYS_NO_PATHCONV 只对这一条命令生效：防止 bash 把 D:\ 路径改写成 /d/，
# 若全局导出会破坏后面 gradlew 的 classpath 转换
MSYS_NO_PATHCONV=1 UNI_COMPILER_VERSION="$SDK_VER" \
  "$NODE" "$HX_CLI_W\\node_modules\\@dcloudio\\vite-plugin-uni\\bin\\uni.js" build -p app

# 4. 校验戳记（不一致就终止，绝不带病打包）
STAMP=$(grep -o '"compilerVersion":"[^"]*"' "$OUT/app-config-service.js" | head -1 | sed -E 's/.*:"([^"]*)".*/\1/')
if [ "$STAMP" != "$SDK_VER" ]; then
  echo "!! 产物 compilerVersion=$STAMP，与 SDK $SDK_VER 不一致，终止"; exit 1
fi
grep -q '"pages/monitor/index"' "$OUT/app-service.js" || echo "!! 警告: 产物里没找到监控页"
echo "== 资源 OK: compilerVersion=$STAMP，大小 $(du -sh "$OUT" | cut -f1)"

# 5. 换入 Android 壳工程（旧资源备份到 assets 之外，避免被打进 APK）
WWW="$SHELL_PROJ/$MODULE/src/main/assets/apps/$APPID/www"
BAK_ROOT="$SHELL_PROJ/.www-backups/$APPID"
mkdir -p "$BAK_ROOT"
if [ -d "$WWW" ]; then
  cp -r "$WWW" "$BAK_ROOT/www.bak-$(date +%Y%m%d-%H%M%S)"
  # 只保留最近 2 份
  ls -1dt "$BAK_ROOT"/www.bak-* 2>/dev/null | tail -n +3 | while read -r d; do rm -rf "$d"; done
fi
rm -rf "$WWW"
cp -r "$OUT" "$WWW"
# 清掉历史遗留在 assets 里的备份（留在里面会被 Gradle 打进 APK）
rm -rf "$WWW".bak-*
echo "== 资源已换入 $MODULE（备份在 .www-backups，APK 内不再含备份）"

# 6. 同步 build.gradle 版本号
GRADLE="$SHELL_PROJ/$MODULE/build.gradle"
sed -i -E "s/versionCode [0-9]+/versionCode $VC/; s/versionName \"[^\"]*\"/versionName \"$VN\"/" "$GRADLE"
echo "== build.gradle -> $VN ($VC)"

# 7. 打包
echo "== Gradle 打包"
cd "$SHELL_PROJ"
./gradlew ":$MODULE:assembleRelease" --no-daemon 2>&1 | tr -d '\0' | iconv -f GBK -t UTF-8 2>/dev/null | tail -5

# 8. 输出产物信息
SRC="$SHELL_PROJ/$MODULE/build/outputs/apk/release/simpleDemo-release.apk"
DST="$OUT_DIR/Simple-DOO-$VN.apk"
cp "$SRC" "$DST"
echo
echo "== 完成: $DST"
echo "   大小: $(stat -c %s "$DST") 字节"
echo "   MD5 : $(md5sum "$DST" | cut -d' ' -f1)"
echo "   版本: $VN ($VC)，compilerVersion=$STAMP"
echo "   签名: $(keytool -list -v -keystore "$SHELL_PROJ/$MODULE/simple.keystore" -storepass "$(grep -oP "storePassword '\K[^']+" "$GRADLE")" 2>/dev/null | grep -m1 'SHA256:')"
