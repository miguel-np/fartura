const { test, expect } = require('@playwright/test');

const locales = [
  { login: '/es/acceder', register: '/es/registro', explore: '/es/buscar', loginLabel: 'Acceder', registerLabel: 'Crear cuenta' },
  { login: '/gl/entrar', register: '/gl/rexistro', explore: '/gl/procurar', loginLabel: 'Entrar', registerLabel: 'Crear conta' },
];

test('login and registration prioritize the form and retain direct exploration at responsive widths', async ({ browser }) => {
  test.setTimeout(90_000);
  const context = await browser.newContext({ javaScriptEnabled: false });
  try {
    const page = await context.newPage();
    for (const locale of locales) {
      for (const width of [320, 375, 768, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        for (const [path, submit] of [[locale.login, locale.loginLabel], [locale.register, locale.registerLabel]]) {
          await page.goto(path);
          await expect(page.locator('.nav-search-wrap')).toHaveCount(0);
          await expect(page.locator('main form.auth-form')).toBeVisible();
          await expect(page.locator('main form.auth-form').getByRole('button', { name: submit, exact: true })).toBeVisible();
          await expect(page.locator('details.nav-language summary')).toBeVisible();
          const navigation = page.locator(width <= 640 ? '.mobile-nav' : '.nav-primary-links');
          const explore = navigation.getByRole('link', { name: 'Explorar', exact: true });
          await expect(explore).toBeVisible();
          await expect(explore).toHaveAttribute('href', locale.explore);
          await explore.focus();
          await expect(explore).toBeFocused();
          await explore.press('Enter');
          await expect(page).toHaveURL(new RegExp(locale.explore + '$'));
        }
      }
    }
    await page.goto('/es/acceder');
    await expect(page.getByRole('link', { name: /olvidado tu contraseña/i })).toBeVisible();
    await expect(page.getByRole('link', { name: /verificar tu correo/i })).toBeVisible();
    await page.goto('/es/recetas/tortilla-e2e');
    await expect(page.locator('.nav-search-wrap')).toBeVisible();
  } finally {
    await context.close();
  }
});

test('guest login returns to the selected personal screen or recipe opinions', async ({ browser }) => {
  const cases = [
    { start: '/gl', link: 'nav.mobile-nav a[href="/gl/favoritos"]', login: /\/gl\/entrar/, result: /\/gl\/favoritos$/, locale: 'gl' },
    { start: '/es/recetas/tortilla-e2e', link: '#community-reviews a[href*="acceder"]', login: /\/es\/acceder/, result: /\/es\/recetas\/tortilla-e2e#community-reviews$/, locale: 'es' },
  ];
  for (const [index, item] of cases.entries()) {
    const context = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 375, height: 812 } });
    try {
      const page = await context.newPage();
      await page.setExtraHTTPHeaders({ 'X-Forwarded-For': `198.51.100.${77 + index}` });
      await page.goto(item.start);
      await page.locator(item.link).last().click();
      await expect(page).toHaveURL(item.login);
      const form = page.locator('main form.auth-form');
      await form.locator('[name="_username"]').fill(process.env.E2E_COMMUNITY_EMAIL || 'e2e-community@example.test');
      await form.locator('[name="_password"]').fill(process.env.E2E_COMMUNITY_PASSWORD || 'E2eCommunity!123456');
      await form.locator('button[type="submit"]').click();
      await expect(page).toHaveURL(item.result);
      await expect(page.locator('html')).toHaveAttribute('lang', item.locale);
    } finally {
      await context.close();
    }
  }
});

test('mobile sign-in keeps a single visible heading and all recovery links above navigation', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 });
  for (const locale of locales) {
    await page.goto(locale.login);
    await expect(page.locator('main h1')).toBeVisible();
    await expect(page.locator('main h2:visible, main .section-kicker:visible')).toHaveCount(0);
    const lastLink = await page.locator('.auth-links a').last().boundingBox();
    const navigation = await page.locator('.mobile-nav').boundingBox();
    expect(lastLink.y + lastLink.height).toBeLessThanOrEqual(navigation.y);
  }
});
