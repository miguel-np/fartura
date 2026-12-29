const { test } = require('node:test');
const assert = require('node:assert/strict');
const StrictCiReporter = require('./playwright-ci-reporter.cjs');

const passing = { expectedStatus: 'passed', outcome: () => 'expected', results: [{ status: 'passed' }] };

async function check(tests, status = 'passed') {
  const reporter = new StrictCiReporter();
  reporter.onBegin({}, { allTests: () => tests });
  return reporter.onEnd({ status });
}

test('requires a nonempty suite and each case to pass on its first attempt', async () => {
  assert.equal(await check([passing]), undefined);
  assert.deepEqual(await check([]), { status: 'failed' });
  assert.deepEqual(await check([{ ...passing, outcome: () => 'skipped', results: [] }]), { status: 'failed' });
  assert.deepEqual(await check([{ ...passing, expectedStatus: 'failed' }]), { status: 'failed' });
  assert.deepEqual(await check([{ ...passing, outcome: () => 'flaky', results: [{ status: 'failed' }, { status: 'passed' }] }]), { status: 'failed' });
  assert.deepEqual(await check([{ ...passing, results: [{ status: 'interrupted' }] }]), { status: 'failed' });
  assert.equal(await check([passing], 'failed'), undefined);
  assert.equal(await check([passing], 'interrupted'), undefined);
});
