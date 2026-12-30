const { test } = require('node:test');
const assert = require('node:assert/strict');
const { mkdtempSync, readFileSync, rmSync } = require('node:fs');
const { join } = require('node:path');
const { tmpdir } = require('node:os');
const { createActionTimings } = require('../tests/E2E/support/action-timing.js');

test('measures a completed synthetic interaction without collecting the page URL or form values', async () => {
  const directory = mkdtempSync(join(tmpdir(), 'action-timings-'));
  try {
    let attachment;
    const testInfo = { outputPath: (name) => join(directory, name), attach: async (name, value) => { attachment = { name, ...value }; } };
    const timing = createActionTimings(testInfo, 'editorial', 'publisher');
    const confirm = timing.start('save', { viewportSize: () => ({ width: 375, height: 812 }) });
    confirm();
    assert.throws(confirm, /only once/);
    await timing.attach();
    const data = JSON.parse(readFileSync(attachment.path, 'utf8'));
    assert.equal(data.mode, 'confirmed-action-lab');
    assert.deepEqual(Object.keys(data.actions[0]).sort(), ['action', 'durationMs', 'viewportHeight', 'viewportWidth']);
    assert.equal(data.actions[0].action, 'save');
    assert.equal(data.actions[0].viewportWidth, 375);
    assert.ok(Number.isFinite(data.actions[0].durationMs) && data.actions[0].durationMs >= 0);
    assert.throws(() => timing.start('https://invalid.test/token', { viewportSize: () => null }), /stable label/);
    const empty = createActionTimings(testInfo, 'empty', 'reader');
    await assert.rejects(() => empty.attach(), /No confirmed actions/);
  } finally {
    rmSync(directory, { recursive: true });
  }
});
