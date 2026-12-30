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
