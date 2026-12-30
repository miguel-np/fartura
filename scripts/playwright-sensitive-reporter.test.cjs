const { test } = require('node:test');
const assert = require('node:assert/strict');
const { mkdtempSync, writeFileSync, readFileSync, rmSync } = require('node:fs');
const { tmpdir } = require('node:os');
const { join } = require('node:path');
const SensitiveReporter = require('./playwright-sensitive-reporter.cjs');

test('removes private page snapshots without changing failed status or safe assertion evidence', () => {
  const dir = mkdtempSync(join(tmpdir(), 'sensitive-reporter-'));
  try {
    const path = join(dir, 'error-context.md');
    writeFileSync(path, 'synthetic secret from an accessibility snapshot');
    const error = { message: 'QR equality check failed', errorContext: 'synthetic secret' };
    const attachment = { name: 'error-context', contentType: 'text/markdown', path };
    const safeAttachment = { name: 'ux-surface-account-two-factor-setup-320.png', contentType: 'image/png' };
    const result = { status: 'failed', annotations: [{ type: 'sensitive-diagnostics' }], errors: [error], attachments: [attachment, safeAttachment] };
    new SensitiveReporter().onTestEnd({ annotations: [] }, result);
    assert.equal(result.status, 'failed');
    assert.equal(error.message, 'QR equality check failed');
    assert.equal(error.errorContext, undefined);
    assert.doesNotMatch(readFileSync(path, 'utf8'), /synthetic secret/);
    assert.equal(result.attachments[1], safeAttachment);
  } finally {
    rmSync(dir, { recursive: true });
  }
});

test('keeps nonsensitive diagnostics intact and redacts in-memory snapshots when marked', () => {
  const reporter = new SensitiveReporter();
  const original = Buffer.from('synthetic private page snapshot');
  const result = { status: 'failed', annotations: [], errors: [{ errorContext: 'snapshot' }], attachments: [{ name: 'error-context', body: original }] };
  reporter.onTestEnd({ annotations: [] }, result);
  assert.equal(result.attachments[0].body, original);
  assert.equal(result.errors[0].errorContext, 'snapshot');
  reporter.onTestEnd({ annotations: [{ type: 'sensitive-diagnostics' }] }, result);
  assert.doesNotMatch(result.attachments[0].body.toString(), /synthetic private/);
  assert.equal(result.errors[0].errorContext, undefined);
});

test('fails closed when the on-disk snapshot cannot be overwritten', () => {
  const dir = mkdtempSync(join(tmpdir(), 'sensitive-reporter-'));
  try {
    const path = join(dir, 'unwritable-parent', 'error-context.md');
    const attachment = { name: 'error-context', path, body: Buffer.from('synthetic private snapshot') };
    const error = { message: 'safe assertion', errorContext: 'synthetic private snapshot' };
    const result = { status: 'failed', annotations: [{ type: 'sensitive-diagnostics' }], errors: [error], attachments: [attachment] };
    const reporter = new SensitiveReporter();
    assert.doesNotThrow(() => reporter.onTestEnd({ annotations: [] }, result));
    assert.equal(attachment.path, undefined);
    assert.doesNotMatch(attachment.body.toString(), /synthetic private/);
    assert.equal(error.errorContext, undefined);
    assert.deepEqual(reporter.onEnd(), { status: 'failed' });
  } finally {
    rmSync(dir, { recursive: true });
  }
});
