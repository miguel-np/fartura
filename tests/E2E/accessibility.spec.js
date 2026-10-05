const { test, expect } = require('@playwright/test');

const editorEmail = process.env.E2E_EDITOR_EMAIL || 'e2e-editor@example.test';
const editorPassword = process.env.E2E_EDITOR_PASSWORD || 'E2eEditor!123456';

async function assertAccessiblePage(page) {
  await expect(page.locator('html')).toHaveAttribute('lang', /.+/);
  await expect(page.locator('main#main-content')).toHaveCount(1);
  await expect(page.locator('nav.site-nav[aria-label]')).toHaveCount(1);

  const ids = await page.locator('[id]').evaluateAll((nodes) => nodes.map((node) => node.id));
  expect(new Set(ids).size).toBe(ids.length);

  await expect(page.locator('img:not([alt])')).toHaveCount(0);

  const headings = await page.locator('h1,h2,h3,h4,h5,h6').evaluateAll((nodes) =>
    nodes.map((node) => Number(node.tagName.substring(1))),
  );
  expect(headings.filter((level) => level === 1).length).toBeLessThanOrEqual(1);
  for (let i = 1; i < headings.length; i += 1) {
    expect(headings[i] - headings[i - 1]).toBeLessThanOrEqual(1);
  }

  const unlabeledInputs = await page.locator('input,textarea,select').evaluateAll((nodes) => nodes.filter((node) => {
    if (node.type === 'hidden') return false;
    if (node.getAttribute('aria-label') || node.getAttribute('aria-labelledby')) return false;
    if (node.labels && node.labels.length > 0) return false;
    return true;
  }).length);
  expect(unlabeledInputs).toBe(0);

  await page.locator('body').press('Tab');
  const focused = await page.evaluate(() =>
    Boolean(document.activeElement && document.activeElement.matches('a,button,input,textarea,select,[tabindex]:not([tabindex="-1"])')),
  );
  expect(focused).toBeTruthy();

  const overflow = await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
  expect(overflow).toBeTruthy();
}

test.describe('critical SSR accessibility and responsive checks', () => {
  for (const viewport of [
    { name: 'mobile', width: 375, height: 812 },
    { name: 'tablet', width: 768, height: 1024 },
    { name: 'desktop', width: 1440, height: 900 },
  ]) {
    test(`${viewport.name}: public pages`, async ({ browser }) => {
      const context = await browser.newContext({ viewport: { width: viewport.width, height: viewport.height } });
      const page = await context.newPage();

      for (const path of ['/', '/buscar', '/registro', '/login']) {
        await page.goto(path, { waitUntil: 'networkidle' });
        await assertAccessiblePage(page);
      }

      await context.close();
    });
  }



  test('navigation keeps discovery and search visible for anonymous users', async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const page = await context.newPage();

    await page.goto('/es', { waitUntil: 'networkidle' });
    await expect(page.locator('nav.site-nav').getByRole('link', { name: 'Recetas', exact: true })).toHaveAttribute('aria-current', 'page');
    await expect(page.locator('nav.site-nav').getByRole('link', { name: 'Colecciones', exact: true })).toHaveAttribute('href', /acceder|login/);
    await expect(page.locator('nav.site-nav').getByRole('search')).toBeVisible();
    await expect(page.locator('nav.site-nav').getByRole('link', { name: 'Acceder', exact: true })).toBeVisible();

    await context.close();
  });

  test('navigation is compact and keyboard-friendly on mobile', async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: 375, height: 812 } });
    const page = await context.newPage();

    await page.goto('/buscar', { waitUntil: 'networkidle' });
    expect(await page.evaluate(() => window.innerWidth)).toBe(375);

    const mobileNav = page.locator('nav.mobile-nav');
    await expect(mobileNav).toBeVisible();
    await expect(mobileNav.getByRole('link', { name: 'Inicio', exact: true })).toBeVisible();
    await expect(mobileNav.getByRole('link', { name: 'Explorar', exact: true })).toHaveAttribute('aria-current', 'page');
    await expect(mobileNav.getByRole('link', { name: 'Favoritos', exact: true })).toBeVisible();
    await expect(mobileNav.getByRole('link', { name: 'Perfil', exact: true })).toBeVisible();
    await expect(page.locator('.nav-primary-links')).toBeHidden();
    await expect(page.locator('.nav-account-actions')).toBeHidden();
    await expect(page.locator('nav.site-nav').getByRole('search')).toBeVisible();

    await context.close();
  });

  test('editorial page is keyboard and form accessible', async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('Correo electrónico').fill(editorEmail);
    await page.getByLabel('Contraseña').fill(editorPassword);
    await page.getByRole('button', { name: 'Acceder' }).click();
    await page.waitForURL('**/');
    await page.goto('/editor/recetas/nueva', { waitUntil: 'networkidle' });

    await assertAccessiblePage(page);
    await expect(page.locator('fieldset').filter({ has: page.locator('[data-dynamic-list="ingredients"]') })).toHaveCount(1);
    await expect(page.locator('fieldset').filter({ has: page.locator('[data-dynamic-list="steps"]') })).toHaveCount(1);
  });
});
