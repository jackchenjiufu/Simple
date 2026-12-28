const test = require('node:test');
const assert = require('node:assert/strict');
const { ok, fail } = require('../dist/common/response.js');

test('ok: 返回 code 200、message 与 data', () => {
  assert.deepEqual(ok('成功', { id: 1 }), { code: 200, message: '成功', data: { id: 1 } });
});

test('ok: data 缺省为 null', () => {
  assert.deepEqual(ok('成功'), { code: 200, message: '成功', data: null });
});

test('fail: 返回指定错误码与消息', () => {
  assert.deepEqual(fail(401, '未登录'), { code: 401, message: '未登录' });
});
