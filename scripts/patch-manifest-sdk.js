/**
 * 把构建产物里所有「编译器版本」声明对齐到手机端 5+ Runtime 的实际 SDK 版本，
 * 消除 App 启动时的「当前应用使用 HBuilderX x.xx 编译，手机端 SDK 版本是 y.yy，版本不匹配」提示框。
 *
 * 需要改两处（编译器会分别写一次）：
 *   1) manifest.json          → plus["uni-app"].compilerVersion
 *   2) app-config-service.js  → __uniConfig.compilerVersion（运行时真正读的就是这个）
 *
 * 用法：node scripts/patch-manifest-sdk.js [5.15]
 *   不带参数默认 5.15（当前安装包 APK 的 5+ Runtime SDK 版本）。
 * 时机：npm run build:app 之后、打 wgt 包之前（已挂进 build-app.js，会自动执行）。
 */
const fs = require('fs');
const path = require('path');

const want = (process.argv[2] || '5.15').trim();
const dist = path.resolve(__dirname, '..', 'dist', 'build', 'app');
const manifestFile = path.join(dist, 'manifest.json');
const touched = [];

// 1) manifest.json
const m = JSON.parse(fs.readFileSync(manifestFile, 'utf8'));
const u = m.plus && m.plus['uni-app'];
if (!u) {
  console.error('未找到 plus["uni-app"]，manifest 结构可能变了');
  process.exit(1);
}
const before = u.compilerVersion;
u.compilerVersion = want;
fs.writeFileSync(manifestFile, JSON.stringify(m, null, 2) + '\n', 'utf8');
touched.push(`manifest.json: ${before} -> ${want}`);

// 2) 产物里的 app-config*.js（__uniConfig），只改带引号的字符串版本号
const re = /("compilerVersion"\s*:\s*")([0-9][0-9.]*)(")/g;
for (const f of fs.readdirSync(dist)) {
  if (!/^app-config.*\.js$/.test(f)) continue;
  const p = path.join(dist, f);
  const src = fs.readFileSync(p, 'utf8');
  let found = [];
  const out = src.replace(re, (all, a, ver, c) => {
    found.push(ver);
    return a + want + c;
  });
  if (found.length) {
    fs.writeFileSync(p, out, 'utf8');
    touched.push(`${f}: ${found.join(',')} -> ${want}`);
  }
}

console.log(touched.join('\n'));
