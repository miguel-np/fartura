const { test, expect } = require('@playwright/test');

const communityEmail = process.env.E2E_COMMUNITY_EMAIL || '';
const communityPassword = process.env.E2E_COMMUNITY_PASSWORD || '';
const editorEmail = process.env.E2E_EDITOR_EMAIL || '';
const editorPassword = process.env.E2E_EDITOR_PASSWORD || '';
const adminEmail = process.env.E2E_ADMIN_EMAIL || '';
const adminPassword = process.env.E2E_ADMIN_PASSWORD || '';
const adminRecoveryCodes = (process.env.E2E_ADMIN_RECOVERY_CODES || '').split(',').map((code) => code.trim()).filter(Boolean);

const fullViewports = [
  { width: 320, height: 740 },
  { width: 375, height: 812 },
  { width: 768, height: 1024 },
  { width: 1280, height: 800 },
  { width: 1440, height: 900 },
];

const roleViewports = [
  { width: 320, height: 740 },
  { width: 768, height: 1024 },
  { width: 1440, height: 900 },
];

const publicSurfaces = [
  { key: 'home', path: '/es' },
  { key: 'search-empty', path: '/es/buscar' },
  { key: 'search-no-results', path: '/es/buscar?q=fartura-quality-no-match-9c41a3' },
  { key: 'login', path: '/es/acceder' },
  { key: 'registration', path: '/es/registro' },
  { key: 'password-recovery', path: '/recuperar-contrasena' },
  { key: 'email-verification', path: '/verificar-email' },
];

async function captureSurface(page, testInfo, surface, viewport) {
  await page.setViewportSize({ width: viewport.width, height: viewport.height });
  const response = await page.goto(surface.path, { waitUntil: 'networkidle' });

  expect(response, surface.key + ': navigation should return an HTTP response').not.toBeNull();
  expect(response.status(), surface.key + ': route should not be an HTTP error').toBeLessThan(400);

  const expectedPath = new URL(surface.path, page.url()).pathname;
  const actualPath = new URL(page.url()).pathname;
  expect(
    actualPath,
    surface.key + ': route unexpectedly redirected to a different page',
  ).toBe(expectedPath);

  await expect(page.locator('#main-content')).toBeVisible();
  await expect(page.locator('html')).toHaveAttribute('lang', /^(es|gl)(-|$)/);

  const geometry = await page.evaluate(() => {
    const ids = [...document.querySelectorAll('[id]')].map((node) => node.id);
    return {
      viewportWidth: document.documentElement.clientWidth,
      documentWidth: document.documentElement.scrollWidth,
      bodyWidth: document.body.scrollWidth,
      mainCount: document.querySelectorAll('main#main-content').length,
      duplicateIds: ids.filter((id, index) => ids.indexOf(id) !== index),
      missingImageAlt: document.querySelectorAll('img:not([alt])').length,
    };
  });

  expect(geometry.documentWidth, surface.key + ' document overflow at ' + viewport.width + 'px').toBeLessThanOrEqual(geometry.viewportWidth + 1);
  expect(geometry.bodyWidth, surface.key + ' body overflow at ' + viewport.width + 'px').toBeLessThanOrEqual(geometry.viewportWidth + 1);
  expect(geometry.mainCount, surface.key + ': exactly one main landmark').toBe(1);
  expect(geometry.duplicateIds, surface.key + ': IDs must be unique').toEqual([]);
  expect(geometry.missingImageAlt, surface.key + ': images must have an alt attribute').toBe(0);

  const name = surface.key + '-' + viewport.width + '.png';
  const screenshotPath = testInfo.outputPath(name);
  await page.screenshot({ path: screenshotPath, fullPage: true, animations: 'disabled' });
  await testInfo.attach(name, { path: screenshotPath, contentType: 'image/png' });
  await testInfo.attach(surface.key + '-' + viewport.width + '-geometry.json', {
    body: JSON.stringify(geometry, null, 2),
    contentType: 'application/json',
  });
}

async function login(page, email, password) {
  await page.goto('/es/acceder', { waitUntil: 'networkidle' });
  await page.getByLabel('Correo electrónico').fill(email);
  await page.getByLabel('Contraseña').fill(password);
  await page.getByRole('button', { name: 'Acceder', exact: true }).click();
}

test.describe('cross-surface quality evidence', () => {
  test('public and authentication surfaces at five responsive widths', async ({ page }, testInfo) => {
    test.setTimeout(300_000);
    for (const surface of publicSurfaces) {
      for (const viewport of fullViewports) {
        await captureSurface(page, testInfo, surface, viewport);
      }
    }
  });

  test('published recipe detail at five responsive widths when a fixture exists', async ({ page }, testInfo) => {
    test.setTimeout(300_000);
    await page.goto('/es', { waitUntil: 'networkidle' });
    const firstRecipe = page.locator('.recipe-card__title a').first();
    if (await firstRecipe.count() === 0) {
      test.skip(true, 'No published recipe fixture exists in the test database.');
    }
    const path = await firstRecipe.getAttribute('href');
    expect(path).toMatch(/recetas|receitas/);
    for (const viewport of fullViewports) {
      await captureSurface(page, testInfo, { key: 'recipe-detail', path }, viewport);
    }
  });

  test('personal-space and account-security surfaces at five responsive widths', async ({ page }, testInfo) => {
    test.setTimeout(300_000);
    test.skip(!communityEmail || !communityPassword, 'Configure E2E_COMMUNITY_EMAIL and E2E_COMMUNITY_PASSWORD for an isolated community fixture.');
    await login(page, communityEmail, communityPassword);
    const surfaces = [
      { key: 'favorites', path: '/es/favoritos' },
      { key: 'collections', path: '/es/colecciones' },
      { key: 'profile', path: '/es/perfil' },
      { key: 'account-security', path: '/es/cuenta/seguridad' },
    ];
    for (const surface of surfaces) {
      for (const viewport of fullViewports) {
        await captureSurface(page, testInfo, surface, viewport);
      }
    }
  });

  test('editorial list and creation surfaces at five responsive widths', async ({ page }, testInfo) => {
    test.setTimeout(300_000);
    test.skip(!editorEmail || !editorPassword, 'Configure E2E_EDITOR_EMAIL and E2E_EDITOR_PASSWORD for an isolated editor fixture.');
    await login(page, editorEmail, editorPassword);
    const surfaces = [
      { key: 'editorial-list', path: '/es/editor/recetas' },
      { key: 'editorial-create', path: '/es/editor/recetas/nueva' },
    ];
    for (const surface of surfaces) {
      for (const viewport of fullViewports) {
        await captureSurface(page, testInfo, surface, viewport);
      }
    }
  });

  test('admin two-factor and backoffice surfaces across mobile, tablet and desktop', async ({ page }, testInfo) => {
    test.setTimeout(300_000);
    test.skip(!adminEmail || !adminPassword || adminRecoveryCodes.length === 0, 'Configure E2E_ADMIN_EMAIL, E2E_ADMIN_PASSWORD and dedicated E2E_ADMIN_RECOVERY_CODES for an isolated admin fixture.');
    await login(page, adminEmail, adminPassword);
    await page.waitForURL('**/admin/2fa/verify');

    for (const viewport of roleViewports) {
      await captureSurface(page, testInfo, { key: 'admin-two-factor', path: '/admin/2fa/verify' }, viewport);
    }

    const recoveryCode = adminRecoveryCodes[Math.min(testInfo.retry, adminRecoveryCodes.length - 1)];
    await page.getByLabel('Código').fill(recoveryCode);
    await page.getByRole('button', { name: 'Verificar', exact: true }).click();
    await page.waitForURL('**/admin', { timeout: 10000 });

    const surfaces = [
      { key: 'admin-dashboard', path: '/es/admin' },
      { key: 'admin-reviews', path: '/es/admin/opiniones' },
    ];
    for (const surface of surfaces) {
      for (const viewport of roleViewports) {
        await captureSurface(page, testInfo, surface, viewport);
      }
    }
  });
});
