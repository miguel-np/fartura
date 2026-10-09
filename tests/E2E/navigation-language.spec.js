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
  await expect(mobileNavigation.locator('svg[aria-hidden="true"]')).toHaveCount(4);
});
