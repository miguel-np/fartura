const { test, expect } = require('@playwright/test');
const { writeFile } = require('node:fs/promises');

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
  { key: 'search-results', path: '/es/buscar?q=tortilla' },
  { key: 'search-no-results', path: '/es/buscar?q=fartura-quality-no-match-9c41a3' },
  { key: 'login', path: '/es/acceder' },
  { key: 'registration', path: '/es/registro' },
  { key: 'password-recovery', path: '/recuperar-contrasena' },
  { key: 'email-verification', path: '/verificar-email' },
];

const errorSurfaces = [
  { key: 'not-found', path: '/es/recetas/fartura-ux-missing-9c41a3', expectedStatus: 404 },
  { key: 'gl-not-found', path: '/gl/receitas/fartura-ux-missing-9c41a3', expectedStatus: 404 },
  { key: 'expired-token', path: '/verificar-email/' + '0'.repeat(64), expectedStatus: 410 },
];

const galicianPublicSurfaces = [
  { key: 'gl-home', path: '/gl' },
  { key: 'gl-search', path: '/gl/procurar' },
  { key: 'gl-search-results', path: '/gl/procurar?q=tortilla' },
  { key: 'gl-login', path: '/gl/entrar' },
  { key: 'gl-registration', path: '/gl/rexistro' },
];

const editorialForms = new Set(['editorial-create', 'editorial-edit', 'editorial-translation']);
const editorialViewports = [...fullViewports, { width: 820, height: 1180 }, { width: 1024, height: 768 }];

async function assertEditorialControlGeometry(page, surface, viewport) {
  const card = page.locator('.backoffice__form-card');
  await expect(card).toBeVisible();
  const measured = await card.evaluate((element) => {
    const bounds = element.getBoundingClientRect();
    const controls = [...element.querySelectorAll('input:not([type=hidden]), textarea, select, button')]
      .filter((control) => control.getClientRects().length > 0);
    const removeButtons = [...element.querySelectorAll('[data-dynamic-remove]')]
      .map((button) => ({ width: button.getBoundingClientRect().width, height: button.getBoundingClientRect().height }));
    return {
      controls: controls.length,
      minInset: Math.min(...controls.map((control) => {
        const rect = control.getBoundingClientRect();
        return Math.min(rect.left - bounds.left, bounds.right - rect.right);
      })),
      removeButtons,
    };
  });

  const context = surface.key + ' at ' + viewport.width + 'px';
  expect(measured.controls, context + ': measure visible form controls').toBeGreaterThan(0);
  // A clipped form card can hide overflow even when the document width passes.
  expect(measured.minInset, context + ': controls must remain inside the padded card').toBeGreaterThanOrEqual(10);
  if (surface.key !== 'editorial-translation') {
    expect(measured.removeButtons.length, context + ': dynamic rows have removal controls').toBeGreaterThan(0);
    for (const button of measured.removeButtons) {
      expect(button.width, context + ': removal action must not collapse').toBeGreaterThanOrEqual(100);
      expect(button.height, context + ': removal text must not wrap one character per line').toBeLessThanOrEqual(100);
    }
  }
  await expect(page.locator('.backoffice__form > .backoffice__form-actions')).toBeVisible();
}

async function captureSurface(page, testInfo, surface, viewport) {
  await page.setViewportSize({ width: viewport.width, height: viewport.height });
  const response = await page.goto(surface.path, { waitUntil: 'networkidle' });

  expect(response, surface.key + ': navigation should return an HTTP response').not.toBeNull();
  expect(response.status(), surface.key + ': expected HTTP status').toBe(surface.expectedStatus ?? 200);

  const expectedPath = new URL(surface.path, page.url()).pathname;
  const actualPath = new URL(page.url()).pathname;
  expect(
    actualPath,
    surface.key + ': route unexpectedly redirected to a different page',
  ).toBe(expectedPath);

  if (surface.expectedStatus !== undefined) {
    // These are synthetic public error URLs; report safe rendering metadata, not request data.
    console.info(JSON.stringify({ surface: surface.key, status: response.status(), title: await page.title(), headings: await page.locator('h1').allTextContents(), mainCount: await page.locator('main#main-content').count() }));
  }
  await expect(page.locator('#main-content'), surface.key + ': application main landmark').toBeVisible();
  const routeLocale = expectedPath.startsWith('/gl') ? 'gl' : (expectedPath.startsWith('/es') ? 'es' : /^(es|gl)(-|$)/);
  await expect(page.locator('html')).toHaveAttribute('lang', routeLocale);
  if (surface.expectedStatus !== undefined) {
    await expect(page.locator('body')).not.toContainText('Symfony Exception');
    await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', 'noindex,nofollow');
  }

  const geometry = await page.evaluate(() => {
    const ids = [...document.querySelectorAll('[id]')].map((node) => node.id);
    return {
      viewportWidth: document.documentElement.clientWidth,
      documentWidth: document.documentElement.scrollWidth,
      bodyWidth: document.body.scrollWidth,
      mainCount: document.querySelectorAll('main#main-content').length,
      duplicateIds: ids.filter((id, index) => ids.indexOf(id) !== index),
      missingImageAlt: document.querySelectorAll('img:not([alt])').length,
      locale: document.documentElement.lang,
      viewportHeight: document.documentElement.clientHeight,
      formCount: document.querySelectorAll('form').length,
      visibleFormControls: [...document.querySelectorAll('form input:not([type=hidden]), form select, form textarea')].filter((control) => control.getClientRects().length > 0).length,
    };
  });

  expect(geometry.documentWidth, surface.key + ' document overflow at ' + viewport.width + 'px').toBeLessThanOrEqual(geometry.viewportWidth + 1);
  expect(geometry.bodyWidth, surface.key + ' body overflow at ' + viewport.width + 'px').toBeLessThanOrEqual(geometry.viewportWidth + 1);
  expect(geometry.mainCount, surface.key + ': exactly one main landmark').toBe(1);
  expect(geometry.duplicateIds, surface.key + ': IDs must be unique').toEqual([]);
  expect(geometry.missingImageAlt, surface.key + ': images must have an alt attribute').toBe(0);

  if (editorialForms.has(surface.key)) {
    await assertEditorialControlGeometry(page, surface, viewport);
  }

  const stem = 'ux-surface-' + surface.key + '-' + viewport.width;
  const name = stem + '.png';
  const screenshotPath = testInfo.outputPath(name);
  const mask = [page.locator('#two-factor-secret'), page.locator('#provisioning-uri')];
  await page.screenshot({ path: screenshotPath, fullPage: true, animations: 'disabled', mask });
  await testInfo.attach(name, { path: screenshotPath, contentType: 'image/png' });
  const geometryName = stem + '-geometry.json';
  const geometryPath = testInfo.outputPath(geometryName);
  await writeFile(geometryPath, JSON.stringify({ ...geometry, httpStatus: response.status() }, null, 2));
  await testInfo.attach(geometryName, { path: geometryPath, contentType: 'application/json' });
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
    await page.setExtraHTTPHeaders({ 'X-Forwarded-For': `198.51.100.${100 + testInfo.retry}` });
    for (const surface of publicSurfaces) {
      for (const viewport of fullViewports) {
        await captureSurface(page, testInfo, surface, viewport);
      }
    }
    for (const surface of galicianPublicSurfaces) {
      for (const viewport of roleViewports) {
        await captureSurface(page, testInfo, surface, viewport);
      }
    }
  });

  for (const [index, surface] of errorSurfaces.entries()) {
    test(surface.key + ' error page preserves the product shell', async ({ page }, testInfo) => {
      test.setTimeout(60_000);
      await page.setExtraHTTPHeaders({ 'X-Forwarded-For': `198.51.100.${90 + index * 3 + testInfo.retry}` });
      for (const viewport of fullViewports) {
        await captureSurface(page, testInfo, surface, viewport);
      }
    });
  }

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
    await page.setExtraHTTPHeaders({ 'X-Forwarded-For': `198.51.100.${103 + testInfo.retry}` });
    test.skip(!communityEmail || !communityPassword, 'Configure E2E_COMMUNITY_EMAIL and E2E_COMMUNITY_PASSWORD for an isolated community fixture.');
    await login(page, communityEmail, communityPassword);
    const surfaces = [
      { key: 'favorites', path: '/es/favoritos' },
      { key: 'collections', path: '/es/colecciones' },
      { key: 'profile', path: '/es/perfil' },
      { key: 'account-security', path: '/es/cuenta/seguridad' },
      { key: 'profile-reviews', path: '/es/perfil/opiniones' },
      { key: 'privacy', path: '/es/cuenta/privacidad' },
      { key: 'account-two-factor-setup', path: '/es/cuenta/seguridad/2fa/configurar' },
    ];
    for (const surface of surfaces) {
      for (const viewport of fullViewports) {
        await captureSurface(page, testInfo, surface, viewport);
      }
    }
    await page.goto('/es/colecciones');
    const collectionName = 'Colección auditoría ' + Date.now();
    await page.getByLabel('Nueva colección').fill(collectionName);
    await page.getByRole('button', { name: 'Crear colección' }).click();
    const collection = page.getByRole('link', { name: collectionName, exact: true });
    await expect(collection).toBeVisible();
    const collectionPath = await collection.getAttribute('href');
    expect(collectionPath).toMatch(/^\/es\/colecciones\/[^/]+$/);
    for (const viewport of fullViewports) {
      await captureSurface(page, testInfo, { key: 'collection-detail', path: collectionPath }, viewport);
    }
    for (const surface of [
      { key: 'gl-favorites', path: '/gl/favoritos' },
      { key: 'gl-collections', path: '/gl/coleccions' },
      { key: 'gl-profile', path: '/gl/perfil' },
      { key: 'gl-privacy', path: '/gl/conta/privacidade' },
    ]) {
      for (const viewport of roleViewports) {
        await captureSurface(page, testInfo, surface, viewport);
      }
    }
  });

  test('editorial and public author surfaces at responsive widths', async ({ page, browser }, testInfo) => {
    test.setTimeout(300_000);
    await page.setExtraHTTPHeaders({ 'X-Forwarded-For': `198.51.100.${106 + testInfo.retry}` });
    test.skip(!editorEmail || !editorPassword, 'Configure E2E_EDITOR_EMAIL and E2E_EDITOR_PASSWORD for an isolated editor fixture.');
    await login(page, editorEmail, editorPassword);
    await page.goto('/es/perfil');
    await page.getByLabel('Nombre público').fill('Autor de auditoría E2E');
    await page.getByRole('button', { name: 'Guardar cambios' }).click();
    await expect(page.getByLabel('Nombre público')).toHaveValue('Autor de auditoría E2E');
    await page.goto('/es/editor/recetas');
    const fixtureRow = page.getByRole('row').filter({ hasText: 'Tortilla de patatas para pruebas de navegador' });
    await expect(fixtureRow).toBeVisible();
    const edit = await fixtureRow.getByRole('link', { name: 'Editar', exact: true }).getAttribute('href');
    const translation = await fixtureRow.getByRole('link', { name: /^Gallego/ }).getAttribute('href');
    expect(edit).toMatch(/\/editar$/);
    expect(translation).toMatch(/\/traduccion\/gl$/);
    const surfaces = [
      { key: 'editorial-list', path: '/es/editor/recetas' },
      { key: 'editorial-create', path: '/es/editor/recetas/nueva' },
      { key: 'editorial-edit', path: edit },
      { key: 'editorial-translation', path: translation },
    ];
    for (const surface of surfaces) {
      for (const viewport of editorialForms.has(surface.key) ? editorialViewports : fullViewports) {
        await captureSurface(page, testInfo, surface, viewport);
      }
    }
    const anonymous = await browser.newContext();
    try {
      const publicPage = await anonymous.newPage();
      await publicPage.goto('/es/recetas/tortilla-e2e');
      const author = publicPage.locator('a[href^="/es/autores/"]').first();
      await expect(author).toBeVisible();
      const authorPath = await author.getAttribute('href');
      expect(authorPath).toMatch(/^\/es\/autores\/[^/]+$/);
      for (const viewport of fullViewports) {
        await captureSurface(publicPage, testInfo, { key: 'public-author', path: authorPath }, viewport);
      }
    } finally {
      await anonymous.close();
    }
  });

  test('admin two-factor and backoffice surfaces across mobile, tablet and desktop', async ({ page }, testInfo) => {
    test.setTimeout(300_000);
    await page.setExtraHTTPHeaders({ 'X-Forwarded-For': `198.51.100.${109 + testInfo.retry}` });
    test.skip(!adminEmail || !adminPassword || adminRecoveryCodes.length === 0, 'Configure E2E_ADMIN_EMAIL, E2E_ADMIN_PASSWORD and dedicated E2E_ADMIN_RECOVERY_CODES for an isolated admin fixture.');
    await login(page, adminEmail, adminPassword);
    await page.waitForURL('**/admin/2fa/verify');

    for (const viewport of roleViewports) {
      await captureSurface(page, testInfo, { key: 'admin-two-factor', path: '/admin/2fa/verify' }, viewport);
    }

    const recoveryCode = adminRecoveryCodes[Math.min(testInfo.retry, adminRecoveryCodes.length - 1)];
    await page.getByLabel('Código').fill(recoveryCode);
    const [verification] = await Promise.all([
      page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).pathname === '/admin/2fa/verify'),
      page.getByRole('button', { name: 'Verificar', exact: true }).click(),
    ]);
    expect(verification.status(), 'admin second-factor response: ' + new URL(page.url()).pathname + '; ' + (await page.getByRole('alert').allTextContents()).join(' ')).toBe(302);
    await page.waitForURL('**/admin', { timeout: 10000 });

    const surfaces = [
      { key: 'admin-dashboard', path: '/es/admin' },
      { key: 'admin-reviews', path: '/es/admin/opiniones' },
      { key: 'admin-reports', path: '/es/admin/denuncias' },
    ];
    for (const surface of surfaces) {
      for (const viewport of roleViewports) {
        await captureSurface(page, testInfo, surface, viewport);
      }
    }
  });
});
