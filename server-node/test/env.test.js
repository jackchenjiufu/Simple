const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { loadEnv } = require('../dist/config/env.js');

function withTempEnvFile(content, fn) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'doo-env-test-'));
  const file = path.join(dir, '.env');
  fs.writeFileSync(file, content, 'utf8');
  try {
    return fn(file);
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
}

function withEnv(keys, fn) {
  const saved = {};
  for (const key of keys) {
    saved[key] = process.env[key];
    delete process.env[key];
  }
  try {
    return fn();
  } finally {
    for (const key of keys) {
      if (saved[key] === undefined) delete process.env[key];
      else process.env[key] = saved[key];
    }
  }
}

test('loadEnv: 读取 KEY=VALUE，忽略注释、空行与无等号行', () => {
  withEnv(['DOO_TEST_KEY', 'DOO_TEST_EQ'], () => {
    withTempEnvFile('# 注释\n\nDOO_TEST_KEY = value123\r\nINVALID_LINE\nDOO_TEST_EQ=a=b\n', (file) => {
      loadEnv(file);
      assert.equal(process.env.DOO_TEST_KEY, 'value123');
      assert.equal(process.env.DOO_TEST_EQ, 'a=b');
    });
  });
});

test('loadEnv: 不覆盖已存在的环境变量', () => {
  withEnv(['DOO_TEST_KEY'], () => {
    process.env.DOO_TEST_KEY = 'existing';
    withTempEnvFile('DOO_TEST_KEY=from-file\n', (file) => {
      loadEnv(file);
      assert.equal(process.env.DOO_TEST_KEY, 'existing');
    });
  });
});

test('loadEnv: 文件不存在时静默返回', () => {
  const missing = path.join(os.tmpdir(), 'doo-env-missing-' + process.pid + '.env');
  assert.doesNotThrow(() => loadEnv(missing));
});
