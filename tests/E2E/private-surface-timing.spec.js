const { test, expect } = require('@playwright/test');
const { writeFile } = require('node:fs/promises');
const { installSurfaceTiming, readSurfaceTiming } = require('./support/surface-timing.js');

// Storage state is transferred in memory only, to start a fresh browser cache with
// the same synthetic session. The report never contains cookies, URLs or content.
const viewport = { width: 375, height: 812 };
const cases = [
  { key: 'collections', role: 'reader', path: '/es/colecciones', email: process.env.E2E_COMMUNITY_EMAIL || 'e2e-community@example.test', password: process.env.E2E_COMMUNITY_PASSWORD || 'E2eCommunity!123456' },
  { key: 'editorial-list', role: 'publisher', path: '/es/editor/recetas', email: process.env.E2E_EDITOR_EMAIL || 'e2e-editor@example.test', password: process.env.E2E_EDITOR_PASSWORD || 'E2eEditor!123456' },
];

for (const sample of cases) {
  test(`${sample.key}: compare a fresh browser cache with a repeat visit`, async ({ browser }, testInfo) => {
    const auth = await browser.newContext({ viewport });
    let measurement;
    try {
      const login = await auth.newPage();
      await login.goto('/es/acceder');
      await login.getByLabel('Correo electrónico').fill(sample.email);
      await login.getByLabel('Contraseña', { exact: true }).fill(sample.password);
      await login.getByRole('button', { name: 'Acceder', exact: true }).click();
      await expect(login).toHaveURL(/\/es\/?$/);
      measurement = await browser.newContext({ viewport, storageState: await auth.storageState() });
      const page = await measurement.newPage();
      await installSurfaceTiming(page);
      const samples = [];
      for (const phase of ['fresh-browser-context', 'repeat-visit']) {
        const response = await page.goto(sample.path, { waitUntil: 'networkidle' });
        expect(response.status()).toBe(200);
        expect(new URL(page.url()).pathname).toBe(sample.path);
        await expect(page.locator('main#main-content')).toBeVisible();
        const metrics = await readSurfaceTiming(page);
        expect(metrics.navigationTtfbMs).not.toBeNull();
        expect(metrics.domContentLoadedMs).not.toBeNull();
        samples.push({ phase, ...metrics });
      }
      const name = `ux-private-cache-timing-${sample.key}.json`;
      const path = testInfo.outputPath(name);
      await writeFile(path, JSON.stringify({ surface: sample.key, role: sample.role, viewport, samples, mode: 'browser-cache-lab' }, null, 2));
      await testInfo.attach(name, { path, contentType: 'application/json' });
    } finally {
      await measurement?.close();
      await auth.close();
    }
  });
}
