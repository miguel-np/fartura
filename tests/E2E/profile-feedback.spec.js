const { test, expect } = require('@playwright/test');
const { communityEmail, fixtureEmail } = require('./support/community-journeys.js');

test('public name explains its visibility and associates validation with the field in both locales', async ({ browser }, testInfo) => {
  const context = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 375, height: 812 } });
  try {
    const page = await context.newPage();
    await page.setExtraHTTPHeaders({ 'X-Forwarded-For': `198.51.100.${83 + testInfo.retry}` });
    await page.goto('/es/acceder');
    await page.locator('[name="_username"]').fill(fixtureEmail(communityEmail, 'profile-feedback', testInfo.retry));
    await page.locator('[name="_password"]').fill(process.env.E2E_COMMUNITY_PASSWORD || 'E2eCommunity!123456');
    await page.getByRole('button', { name: 'Acceder', exact: true }).click();
    await expect(page).toHaveURL(/\/es$/);
    for (const locale of [
      { path: '/es/perfil', favorites: '/es/favoritos', collections: '/es/colecciones', reviews: '/es/perfil/opiniones', label: 'Nombre público', save: 'Guardar cambios', help: /Tu correo no se mostrará/, invalid: /Elige un nombre público de hasta 80 caracteres.*Tu correo no se mostrará/, value: 'Lector de prueba de perfil' },
      { path: '/gl/perfil', favorites: '/gl/favoritos', collections: '/gl/coleccions', reviews: '/gl/perfil/opinions', label: 'Nome público', save: 'Gardar cambios', help: /O teu correo non se amosará/, invalid: /Escolle un nome público de ata 80 caracteres.*O teu correo non se amosará/, value: 'Lector de proba de perfil' },
    ]) {
      await page.goto(locale.path);
      const links = page.locator('.personal-summary-card');
      await expect(links).toHaveCount(3);
      await expect(links.locator('svg.personal-summary-card__arrow[aria-hidden="true"]')).toHaveCount(3);
      expect(await links.evaluateAll(cards => cards.map(card => card.getAttribute('href')))).toEqual([locale.favorites, locale.collections, locale.reviews]);
      const capture = testInfo.outputPath('profile-link-' + locale.path.slice(1, 3) + '.png');
      await links.first().screenshot({ path: capture, animations: 'disabled' });
      await testInfo.attach('profile-summary-link-' + locale.path.slice(1, 3), { path: capture, contentType: 'image/png' });
      const name = page.getByRole('textbox', { name: locale.label, exact: true });
      await expect(name).toHaveAccessibleDescription(locale.help);
      await name.fill('   ');
      const [result] = await Promise.all([
        page.waitForResponse(response => response.request().method() === 'POST' && new URL(response.url()).pathname === locale.path),
        page.getByRole('button', { name: locale.save }).click(),
      ]);
      expect(result.status()).toBe(422);
      await expect(name).toHaveAttribute('aria-invalid', 'true');
      await expect(name).toHaveAccessibleDescription(locale.invalid);
      await name.fill(locale.value);
      await page.getByRole('button', { name: locale.save }).click();
      await expect(page.locator('.flash-success[role="status"]')).toBeVisible();
      await expect(name).toHaveValue(locale.value);
      await expect(name).not.toHaveAttribute('aria-invalid', 'true');
      await expect(name).toHaveAccessibleDescription(locale.help);
    }
  } finally {
    await context.close();
  }
});
