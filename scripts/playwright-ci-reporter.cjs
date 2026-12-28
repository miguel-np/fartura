/** Reject incomplete or unstable suites in CI, even when Playwright tolerates skips. */
class StrictCiReporter {
  onBegin(_config, suite) {
    this.suite = suite;
  }

  async onEnd(result) {
    if (result.status !== 'passed') return;

    const tests = this.suite?.allTests() ?? [];
    const invalid = tests.filter((test) =>
      test.expectedStatus !== 'passed' ||
      test.outcome() !== 'expected' ||
      test.results.length !== 1 ||
      test.results[0].status !== 'passed'
    );
    if (tests.length === 0 || invalid.length > 0) {
      process.stderr.write(`Strict browser CI: ${tests.length} discovered, ${invalid.length} incomplete or unstable.\n`);
      return { status: 'failed' };
    }
  }
}

module.exports = StrictCiReporter;
