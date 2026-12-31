const { test, expect } = require('@playwright/test');

test('mobile review validation and publication feedback are visible at the returned section without JavaScript', async ({ browser }, testInfo) => {
  const context = await browser.newContext({ javaScriptEnabled: false, viewport: { width: 375, height: 812 } });
  try {
    const page = await context.newPage();
    await page.goto('/es/acceder');
    await page.locator('[name="_username"]').fill(process.env.E2E_COMMUNITY_EMAIL || 'e2e-community@example.test');
    await page.locator('[name="_password"]').fill(process.env.E2E_COMMUNITY_PASSWORD || 'E2eCommunity!123456');
    await page.getByRole('button', { name: 'Acceder', exact: true }).click();
    await expect(page).toHaveURL(/\/es$/);
    await page.goto('/es/recetas/tortilla-e2e');
    const composer = page.locator('.review-composer form');
    await composer.getByLabel('Comentario').fill('   ');
    await composer.getByRole('button', { name: 'Enviar opinión' }).click();
    await expect(page).toHaveURL(/#community-reviews$/);
    await page.waitForLoadState('load');
    await expect(page.locator('.recipe-layout')).toHaveCSS('display', 'grid');
    const error = page.getByRole('alert');
    await expect(error).toBeVisible();
    await expect(error).toBeInViewport({ ratio: 0.8 });
    await expect(page.locator('#community-reviews .flash-error')).toHaveCount(1);
    await expect(page.locator('#community-reviews')).toHaveCount(1);
    await expect(page.locator('#community-reviews .flash-error')).toBeInViewport({ ratio: 0.8 });
    await expect(page.locator('#community-reviews')).toBeFocused();
    const errorScreenshot = testInfo.outputPath('review-feedback-error-mobile.png');
    await page.screenshot({ path: errorScreenshot, animations: 'disabled' });
    await testInfo.attach('review-feedback-error-mobile', { path: errorScreenshot, contentType: 'image/png' });
    await composer.getByLabel('Comentario').fill('Comentario sintético de prueba de retorno.');
    await composer.getByRole('button', { name: 'Enviar opinión' }).click();
    const success = page.locator('#community-reviews .flash-success');
    await expect(success).toContainText('Gracias por tu opinión');
    await page.waitForLoadState('load');
    await expect(success).toBeInViewport({ ratio: 0.8 });
    await expect(page.locator('#community-reviews')).toBeFocused();
    const successScreenshot = testInfo.outputPath('review-feedback-success-mobile.png');
    await page.screenshot({ path: successScreenshot, animations: 'disabled' });
    await testInfo.attach('review-feedback-success-mobile', { path: successScreenshot, contentType: 'image/png' });
    await page.reload();
    await expect(page.locator('#community-reviews .flash-success')).toHaveCount(0);
    await page.locator('.review-own').getByRole('button', { name: 'Eliminar opinión' }).click();
    await expect(page.locator('#community-reviews .flash-success')).toContainText('Opinión eliminada');
    await expect(page.locator('.review-own')).toHaveCount(0);
  } finally {
    await context.close();
  }
});
