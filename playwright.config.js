const { defineConfig } = require('@playwright/test');

module.exports = defineConfig({
  testDir: './tests/E2E',
  fullyParallel: false,
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 2 : 0,
  workers: 1,
  reporter: process.env.CI ? [['./scripts/playwright-sensitive-reporter.cjs'], ['line'], ['html', { outputFolder: 'playwright-report', open: 'never' }], ['./scripts/playwright-ci-reporter.cjs']] : [['./scripts/playwright-sensitive-reporter.cjs'], ['list']],
  use: {
    baseURL: process.env.BASE_URL || 'http://127.0.0.1:8000',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
  },
  outputDir: 'test-results',
});
