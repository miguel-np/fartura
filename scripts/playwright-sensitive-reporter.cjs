const { writeFileSync, unlinkSync } = require('node:fs');

const annotation = 'sensitive-diagnostics';
const redacted = 'Page snapshot omitted for credential-bearing test. The assertion, stack and test status remain available.\n';

/** Playwright may write an accessibility snapshot even when traces and screenshots are off. */
class SensitiveDiagnosticsReporter {
  redactionFailed = false;

  onTestEnd(test, result) {
    if (![...test.annotations, ...(result.annotations ?? [])].some((item) => item.type === annotation)) return;

    for (const error of result.errors) delete error.errorContext;
    for (const attachment of result.attachments) {
      if (attachment.name !== 'error-context') continue;
      const snapshotPath = attachment.path;
      delete attachment.path;
      attachment.body = Buffer.from(redacted);
      if (!snapshotPath) continue;
      try {
        writeFileSync(snapshotPath, redacted, 'utf8');
      } catch {
        this.redactionFailed = true;
        // Never let another reporter read the original path, even if the disk is full.
        // The workflow also excludes raw error-context files from artifact upload.
        try { unlinkSync(snapshotPath); } catch { /* The artifact exclusion is the final safeguard. */ }
      }
    }
  }

  onEnd() {
    if (this.redactionFailed) return { status: 'failed' };
    return undefined;
  }
}

module.exports = SensitiveDiagnosticsReporter;
