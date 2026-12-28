const test = require('node:test');
const assert = require('node:assert/strict');
const { LEVEL_THRESHOLDS, growthFromCounts, levelFromGrowth } = require('../dist/level.js');

test('growthFromCounts: 发帖×20 + 有效评论×2 + 在线秒数÷600', () => {
  assert.equal(growthFromCounts(3, 4, 1200), 3 * 20 + 4 * 2 + 2);
  assert.equal(growthFromCounts(0, 0, 599), 0);
  assert.equal(growthFromCounts(0, 0, 600), 1);
  assert.equal(growthFromCounts(1, 0, 0), 20);
});

test('levelFromGrowth: 按阈值边界返回等级', () => {
  assert.equal(levelFromGrowth(0), 0);
  assert.equal(levelFromGrowth(19), 0);
  assert.equal(levelFromGrowth(20), 1);
  assert.equal(levelFromGrowth(59), 1);
  assert.equal(levelFromGrowth(60), 2);
  assert.equal(levelFromGrowth(LEVEL_THRESHOLDS.at(-1)), LEVEL_THRESHOLDS.length);
  assert.equal(levelFromGrowth(999999), LEVEL_THRESHOLDS.length);
});
