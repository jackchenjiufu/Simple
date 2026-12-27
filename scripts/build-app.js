/**
 * App 构建入口（uni CLI 默认找 src/ 目录，本项目源码在根目录，必须显式指定 UNI_INPUT_DIR）
 * 用法：node scripts/build-app.js [h5|app|mp-weixin]
 */
const { spawnSync } = require('child_process');
const path = require('path');

const target = process.argv[2] || 'app';
process.env.UNI_INPUT_DIR = path.resolve(__dirname, '..');

const args = ['build', '-p', target];

const r = spawnSync('npx', ['uni', ...args], { stdio: 'inherit', shell: true });
if ((r.status || 0) !== 0) process.exit(r.status || 1);

// app 目标：把产物清单里的 compilerVersion 对齐手机端 5+ Runtime SDK（默认 5.15），
// 否则每次热更新启动都会弹「HBuilderX 5.12 编译 / 手机端 SDK 5.15 版本不匹配」。
// 可用环境变量覆盖：WGT_SDK_VERSION=5.16 node scripts/build-app.js app
if (target === 'app') {
  const sdk = process.env.WGT_SDK_VERSION || '5.15';
  spawnSync('node', [path.join(__dirname, 'patch-manifest-sdk.js'), sdk], { stdio: 'inherit' });
}
process.exit(0);
