const { test, expect } = require('@playwright/test');

const editorEmail = process.env.E2E_EDITOR_EMAIL || 'e2e-editor@example.test';
const editorPassword = process.env.E2E_EDITOR_PASSWORD || 'E2eEditor!123456';

// The recipe-search enhancement is explicitly budgeted below.
// The Event Timing maximum recorded here is a lab proxy, not a field INP measurement.

async function loginAsEditor(page) {
  await page.goto('/login');
  await page.getByLabel('Correo electrónico').fill(editorEmail);
  await page.getByLabel('Contraseña').fill(editorPassword);
  await page.getByRole('button', { name: 'Acceder' }).click();
  await expect(page).toHaveURL(/\/es$/);
}

async function createPublishedRecipe(page) {
  await loginAsEditor(page);
  const suffix = Date.now().toString();
  const title = `Rendimiento E2E ${suffix}`;
  await page.goto('/editor/recetas/nueva');
  await page.getByRole('textbox', { name: 'Título', exact: true }).fill(title);
  await page.locator('input[name="ingredients[0][reference]"]').fill('harina');
  await page.locator('input[name="ingredients[0][quantity]"]').fill('500');
  await page.locator('input[name="ingredients[0][unit]"]').fill('g');
  await page.locator('textarea[name="steps[0][instruction]"]').fill('Mezclar los ingredientes.');
  await page.getByRole('button', { name: 'Guardar borrador' }).click();
  await page.waitForURL('**/editor/recetas');
  const row = page.getByRole('row').filter({ hasText: title });
  await row.getByRole('link', { name: 'Editar' }).click();
  await page.getByRole('button', { name: 'Guardar nueva versión' }).click();
  await page.waitForURL('**/editor/recetas');
  const publishedRow = page.getByRole('row').filter({ hasText: title });
  await publishedRow.getByRole('button', { name: 'Publicar' }).click();
  await page.waitForURL('**/editor/recetas');
  const recipeLink = await publishedRow.getByRole('link', { name: 'Ver pública' }).getAttribute('href');
  expect(recipeLink).toMatch(/^\/es\/recetas\/[^/]+$/);
  await page.locator('.account-menu-trigger').click();
  await page.locator('.account-menu-panel').getByRole('link', { name: 'Salir', exact: true }).click();
  await expect(page).toHaveURL(/\/es\/acceder$/);
  return { title, path: recipeLink };
}

async function measurePage(page, path) {
  await page.addInitScript(() => {
    window.__farturaPerf = { lcp: null, cls: 0, events: [] };
    new PerformanceObserver((list) => {
      const entries = list.getEntries();
      const last = entries[entries.length - 1];
      if (last) window.__farturaPerf.lcp = last.startTime;
    }).observe({ type: 'largest-contentful-paint', buffered: true });
    new PerformanceObserver((list) => {
      for (const entry of list.getEntries()) {
        if (!entry.hadRecentInput) window.__farturaPerf.cls += entry.value;
      }
    }).observe({ type: 'layout-shift', buffered: true });
    if (PerformanceObserver.supportedEntryTypes?.includes('event')) {
      new PerformanceObserver((list) => {
        for (const entry of list.getEntries()) {
          if (entry.interactionId) window.__farturaPerf.events.push(entry.duration);
        }
      }).observe({ type: 'event', durationThreshold: 16, buffered: true });
    }
  });

  await page.goto(path, { waitUntil: 'networkidle' });
  await page.locator('.skip-link').focus();
  await expect(page.locator('.skip-link')).toBeFocused();

  // Exercise one real interaction so the Event Timing observer is not merely passive.
  const searchInput = page.locator('#home-search-q, #search-q').first();
  if (await searchInput.count()) {
    await searchInput.fill('tortilla');
    await searchInput.press('Escape');
  } else {
    const cookingMode = page.locator('[data-cooking-mode-open]').first();
    if (await cookingMode.count()) {
      await cookingMode.click();
      await page.locator('[data-cooking-mode-close]').click();
    }
  }
  await page.waitForTimeout(100);
  const metrics = await page.evaluate(() => ({
    ...window.__farturaPerf,
    maxObservedEventDurationMs: window.__farturaPerf.events.length
      ? Math.max(...window.__farturaPerf.events)
      : null,
    jsResources: performance.getEntriesByType('resource').filter((entry) => /\/js\//.test(entry.name)).map((entry) => entry.name),
    cssResource: performance.getEntriesByType('resource').find((entry) => /\/styles\/app\.css(?:\?|$)/.test(entry.name))?.transferSize ?? null,
    resources: performance.getEntriesByType('resource').filter((entry) => /\/(?:js|styles)\//.test(entry.name)).map((entry) => ({ name: entry.name, transferSize: entry.transferSize, encodedBodySize: entry.encodedBodySize, decodedBodySize: entry.decodedBodySize })),
    cssResources: performance.getEntriesByType('resource').filter((entry) => /\/styles\/[^/?]+\.css(?:\?|$)/.test(entry.name)).map((entry) => entry.name),
  }));

  expect(metrics.lcp, `LCP missing for ${path}`).not.toBeNull();
  expect(metrics.lcp).toBeLessThanOrEqual(2500);
  expect(metrics.cls).toBeLessThanOrEqual(0.1);
  if (metrics.maxObservedEventDurationMs !== null) {
    expect(metrics.maxObservedEventDurationMs).toBeLessThanOrEqual(200);
  }
  return metrics;
}

test('public performance budgets cover home, search and recipe', async ({ page, browser }) => {
  const performanceBase = process.env.E2E_PERFORMANCE_BASE_URL;
  if (process.env.CI) expect(performanceBase, 'CI budgets must use the Caddy compression proxy').toBeTruthy();
  const recipe = await createPublishedRecipe(page);
  const measurements = {};
  for (const path of ['/', '/buscar?q=rendimiento', recipe.path]) {
    const publicContext = await browser.newContext();
    const publicPage = await publicContext.newPage();
    try {
      measurements[path] = await measurePage(publicPage, new URL(path, performanceBase || process.env.BASE_URL || 'http://127.0.0.1:8000').href);
    } finally {
      await publicContext.close();
    }
    const allowedJs = ['/js/recipe-search.js', '/js/recipe-actions.js', '/js/recipe-cooking.js', '/js/product-analytics.js', '/js/visual-polish.js'];
    const unexpectedJs = measurements[path].jsResources.filter(
      (resource) => !allowedJs.some((allowed) => resource.endsWith(allowed)),
    );
    expect(unexpectedJs, `Unexpected JS on ${path}`).toEqual([]);

    for (const allowed of allowedJs) {
      const resources = measurements[path].jsResources.filter((resource) => resource.endsWith(allowed));
      expect(resources.length, `Duplicate JS resource on ${path}: ${allowed}`).toBeLessThanOrEqual(1);

      const resource = resources[0];
      if (!resource) continue;

      const jsTransferSize = measurements[path].resources.filter((entry) => entry.name === resource).reduce((total, entry) => total + entry.transferSize, 0);
      expect(jsTransferSize, `Missing cold JS transfer evidence on ${path}: ${allowed}`).toBeGreaterThan(0);

      expect(jsTransferSize, `Allowed JS budget exceeded on ${path}: ${allowed}`).toBeLessThan(12 * 1024);
    }
  }
  for (const path of Object.keys(measurements)) {
    const cssSize = measurements[path].cssResource;
    expect(cssSize, `Missing cold app.css evidence on ${path}`).toBeGreaterThan(0);
    expect(cssSize, `CSS budget exceeded on ${path}`).toBeLessThan(20 * 1024);
    const styles = measurements[path].resources.filter((entry) => /\/styles\//.test(entry.name));
    const appStyle = styles.find((entry) => /\/styles\/app\.css(?:\?|$)/.test(entry.name));
    expect(appStyle.decodedBodySize, `Uncompressed app.css growth on ${path}`).toBeLessThanOrEqual(22791);
    if (performanceBase) {
      expect(appStyle.encodedBodySize, `Caddy did not compress app.css on ${path}`).toBeLessThan(appStyle.decodedBodySize);
      expect(styles.reduce((total, entry) => total + entry.transferSize, 0), `Aggregate CSS transfer budget on ${path}`).toBeLessThan(24 * 1024);
    }

    const routeScopedStyles = measurements[path].cssResources.filter((resource) =>
      /\/styles\/(?:auth|backoffice)\.css(?:\?|$)/.test(resource),
    );
    expect(routeScopedStyles, `Route-specific auth/backoffice CSS loaded on public page ${path}`).toEqual([]);
  }
  test.info().attach('performance-metrics.json', { body: JSON.stringify(measurements, null, 2), contentType: 'application/json' });
});

test('public HTTP routes meet their warm response budgets', async ({ request }, testInfo) => {
  const routes = [
    { path: '/es', budget: 1000 },
    { path: '/es/recetas/tortilla-e2e', budget: 1000 },
    { path: '/es/buscar?q=tortilla', budget: 1200 },
    { path: '/es/buscar/autocomplete?q=tortilla', budget: 500 },
  ];
  const measurements = [];
  for (const { path, budget } of routes) {
    const samples = [];
    for (let attempt = 0; attempt < 6; attempt += 1) {
      const start = performance.now();
      const response = await request.get(path, { maxRedirects: 0 });
      const elapsed = performance.now() - start;
      expect(response.status(), path).toBe(200);
      if (path.includes('autocomplete')) {
        const payload = await response.json();
        expect(payload.results.length).toBeGreaterThan(0);
      } else {
        expect(response.headers()['content-type']).toContain('text/html');
      }
      await response.dispose();
      if (attempt > 0) samples.push(elapsed);
    }
    const median = [...samples].sort((a, b) => a - b)[2];
    measurements.push({ path, samples, median, budget });
    expect.soft(median, path).toBeLessThan(budget);
  }
  await testInfo.attach('http-latencies.json', {
    body: JSON.stringify(measurements, null, 2),
    contentType: 'application/json',
  });
});
