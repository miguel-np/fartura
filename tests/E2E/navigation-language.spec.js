const { test, expect } = require('@playwright/test');

test('locale switch preserves search context and mobile navigation stays labeled', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 });
  await page.goto('/es/buscar?q=tortilla');

  const languageMenu = page.locator('details.nav-language');
  const languageTrigger = languageMenu.locator('summary');
  await expect(languageTrigger).toContainText('Español');
  await languageTrigger.focus();
  await page.keyboard.press('Enter');
  await expect(languageMenu).toHaveAttribute('open', '');

  await languageMenu.getByRole('link', { name: 'Galego', exact: true }).click();
  await expect(page).toHaveURL(/\/gl\/procurar\?q=tortilla$/);

  const mobileNavigation = page.locator('nav.mobile-nav');
  await expect(mobileNavigation.getByRole('link', { name: 'Inicio', exact: true })).toBeVisible();
  await expect(mobileNavigation.getByRole('link', { name: 'Explorar', exact: true })).toBeVisible();
  await expect(mobileNavigation.getByRole('link', { name: 'Favoritos', exact: true })).toBeVisible();
  await expect(mobileNavigation.getByRole('link', { name: 'Perfil', exact: true })).toBeVisible();
  await expect(mobileNavigation.getByRole('link', { name: 'Coleccións', exact: true })).toBeVisible();
  await expect(mobileNavigation.getByRole('link', { name: 'Crear', exact: true })).toHaveCount(0);
  await expect(mobileNavigation.locator('svg[aria-hidden="true"]')).toHaveCount(5);
});

test('mobile navigation labels fit on one line at narrow widths in both languages', async ({ page }, testInfo) => {
  for (const [locale, path] of [['es', '/es/buscar'], ['gl', '/gl/procurar']]) {
    for (const width of [320, 375, 640, 280]) {
      await page.setViewportSize({ width, height: 812 });
      await page.goto(path);
      const nav = page.locator('nav.mobile-nav');
      await expect(nav.getByRole('link')).toHaveCount(5);
      const geometry = await nav.locator('.mobile-nav-link').evaluateAll((links) => links.map((link) => {
        const label = link.querySelector('span');
        const range = document.createRange();
        range.selectNodeContents(label);
        const fragments = [...range.getClientRects()];
        const box = link.getBoundingClientRect();
        return {
          label: label.textContent.trim(),
          lines: fragments.length,
          fits: fragments.every((fragment) => fragment.left >= box.left - 1 && fragment.right <= box.right + 1),
          target: Math.min(box.width, box.height),
        };
      }));
      for (const item of geometry) {
        expect(item.lines, `${locale} ${width}px: ${item.label} must not split`).toBe(1);
        expect(item.fits, `${locale} ${width}px: ${item.label} must fit`).toBeTruthy();
        expect(item.target, `${locale} ${width}px: ${item.label} touch target`).toBeGreaterThanOrEqual(44);
      }
      const widths = await page.evaluate(() => ({
        viewport: document.documentElement.clientWidth,
        content: document.documentElement.scrollWidth,
      }));
      expect(widths.content).toBeLessThanOrEqual(widths.viewport + 1);
      if (width < 320) {
        const last = nav.getByRole('link', { name: 'Perfil', exact: true });
        await last.focus();
        await expect(last).toBeFocused();
        const box = await last.boundingBox();
        expect(box.x + box.width).toBeLessThanOrEqual(width + 1);
      } else {
        const screenshot = testInfo.outputPath(`explore-navigation-${locale}-${width}.png`);
        await nav.screenshot({ path: screenshot, animations: 'disabled' });
        await testInfo.attach(`explore-navigation-${locale}-${width}`, { path: screenshot, contentType: 'image/png' });
      }
    }
  }
});

test('sign-in editorial copy follows the selected locale', async ({ page }) => {
  await page.goto('/gl/entrar', { waitUntil: 'networkidle' });
  await expect(page.getByRole('heading', { level: 1, name: 'Entrar', exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Entrar', exact: true })).toBeVisible();
  await expect(page.getByText('A túa cociña, as túas coleccións e as túas receitas gardadas, sempre a man.')).toBeVisible();
  await expect(page.getByText('Introduce as túas credenciais para continuar.')).toBeVisible();
  await expect(page.getByText('Tu cocina, tus colecciones y tus recetas guardadas, siempre a mano.')).toHaveCount(0);

  await page.goto('/es/acceder', { waitUntil: 'networkidle' });
  await expect(page.getByRole('heading', { level: 1, name: 'Acceder', exact: true })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Acceder', exact: true })).toBeVisible();
  await expect(page.getByText('Tu cocina, tus colecciones y tus recetas guardadas, siempre a mano.')).toBeVisible();
  await expect(page.getByText('Introduce tus credenciales para continuar.')).toBeVisible();
  await expect(page.getByText('A túa cociña, as túas coleccións e as túas receitas gardadas, sempre a man.')).toHaveCount(0);
});


test('mobile navigation offers Create exclusively to the designated publisher', async ({ browser }) => {
  const roles = [
    { email: process.env.E2E_COMMUNITY_EMAIL || 'e2e-community@example.test', password: process.env.E2E_COMMUNITY_PASSWORD || 'E2eCommunity!123456', path: '/es/colecciones', label: 'Colecciones', absent: 'Crear' },
    { email: process.env.E2E_EDITOR_EMAIL || 'e2e-editor@example.test', password: process.env.E2E_EDITOR_PASSWORD || 'E2eEditor!123456', path: '/es/editor/recetas/nueva', label: 'Crear', absent: 'Colecciones' },
  ];
  for (const role of roles) {
    const context = await browser.newContext({ viewport: { width: 375, height: 812 } });
    try {
      const page = await context.newPage();
      await page.goto('/es/acceder');
      await page.getByLabel('Correo electrónico').fill(role.email);
      await page.getByLabel('Contraseña', { exact: true }).fill(role.password);
      await page.getByRole('button', { name: 'Acceder', exact: true }).click();
      await expect(page).toHaveURL(/\/es\/?$/);
      const response = await page.goto(role.path);
      expect(response.status()).toBe(200);
      const nav = page.locator('nav.mobile-nav');
      await expect(nav.getByRole('link', { name: role.label, exact: true })).toHaveAttribute('aria-current', 'page');
      await expect(nav.getByRole('link', { name: role.absent, exact: true })).toHaveCount(0);
      await expect(nav.getByRole('link')).toHaveCount(5);
    } finally {
      await context.close();
    }
  }
});

test('all mobile destinations stay fully reachable with wider fallback fonts at 280px', async ({ page }) => {
  await page.setViewportSize({ width: 280, height: 812 });
  for (const [locale, path] of [['es', '/es/buscar'], ['gl', '/gl/procurar']]) {
    await page.goto(path);
    await page.evaluate(() => document.body.style.setProperty('font-family', '"DejaVu Sans", sans-serif', 'important'));
    const nav = page.locator('nav.mobile-nav');
    const links = nav.getByRole('link');
    await expect(links).toHaveCount(5);
    for (const link of await links.all()) {
      await link.focus();
      await expect(link).toBeFocused();
      const bounds = await link.boundingBox();
      expect(bounds.x, locale).toBeGreaterThanOrEqual(-1);
      expect(bounds.x + bounds.width, locale).toBeLessThanOrEqual(281);
      expect(Math.min(bounds.width, bounds.height), locale).toBeGreaterThanOrEqual(44);
      const labelFits = await link.locator('span').evaluate((label) => {
        const range = document.createRange();
        range.selectNodeContents(label);
        const box = label.closest('a').getBoundingClientRect();
        const fragments = [...range.getClientRects()];
        return fragments.length === 1 && fragments[0].left >= box.left - 1 && fragments[0].right <= box.right + 1;
      });
      expect(labelFits, locale).toBeTruthy();
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(281);
  }
});
