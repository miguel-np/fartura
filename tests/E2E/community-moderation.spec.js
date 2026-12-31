const { test, expect } = require('@playwright/test');
const { randomUUID } = require('node:crypto');
const { createActionTimings } = require('./support/action-timing.js');
const { recipe, recipeTitle, communityEmail, adminEmail, adminPassword, fixtureEmail, newIsolatedContext, credentials, communityLogin, createReview } = require('./support/community-journeys.js');

test.use({ trace: 'off', screenshot: 'off', video: 'off' });
test.beforeEach(({ browserName }, testInfo) => {
  testInfo.annotations.push({ type: 'sensitive-diagnostics', description: browserName });
});

test('report recipe and review, keep recipe visible, hide review and show author the effective status', async ({ browser }, testInfo) => {
  test.setTimeout(90_000);
  const timing = createActionTimings(testInfo, 'community-moderation', 'moderator');
  const author = await newIsolatedContext(browser, 1, testInfo.retry);
  const reporter = await newIsolatedContext(browser, 2, testInfo.retry);
  const admin = await newIsolatedContext(browser, 3, testInfo.retry);
  const anonymous = await browser.newContext();
  try {
    const authorPage = await author.newPage();
    const reporterPage = await reporter.newPage();
    const adminPage = await admin.newPage();
    const publicPage = await anonymous.newPage();
    const review = 'Opinión moderación ' + randomUUID();
    await communityLogin(authorPage, 'reporter-review', testInfo.retry);
    await createReview(authorPage, review);
    await communityLogin(reporterPage, 'reporter-content', testInfo.retry);
    await reporterPage.goto(recipe);
    const reviewCard = reporterPage.locator('.review-public').filter({ hasText: review });
    await reviewCard.locator('.review-tools summary').click();
    await reviewCard.getByLabel('Motivo de la denuncia').selectOption('spam');
    await reviewCard.getByRole('button', { name: 'Denunciar esta opinión' }).click();
    await expect(reporterPage.locator('.flash-success[role="status"]')).toContainText('Denuncia registrada');
    await reviewCard.locator('.review-tools summary').click();
    await reviewCard.getByLabel('Motivo de la denuncia').selectOption('spam');
    await reviewCard.getByRole('button', { name: 'Denunciar esta opinión' }).click();
    await expect(reporterPage.getByRole('alert')).toContainText('Ya has denunciado este contenido');

    const reportRecipe = reporterPage.locator('details').filter({ has: reporterPage.locator('#recipe-report-reason') });
    await reportRecipe.locator('summary').click();
    await reportRecipe.getByLabel('Motivo de la denuncia').selectOption('other');
    await reportRecipe.getByRole('button', { name: 'Denunciar contenido' }).click();
    await expect(reporterPage.locator('.flash-success[role="status"]')).toContainText('Denuncia registrada');

    const reporterId = fixtureEmail(communityEmail, 'reporter-content', testInfo.retry);
    await credentials(adminPage, fixtureEmail(adminEmail, 'report-moderator', testInfo.retry), adminPassword);
    await expect(adminPage).toHaveURL(/\/admin\/2fa\/verify$/);
    const codes = (process.env.E2E_ADMIN_RECOVERY_CODES || '').split(',').map(code => code.trim()).filter(Boolean);
    expect(codes.length > testInfo.retry).toBe(true);
    await adminPage.getByLabel('Código').fill(codes[testInfo.retry]);
    await adminPage.getByRole('button', { name: 'Verificar', exact: true }).click();
    await expect(adminPage).toHaveURL(/\/admin$/);
    await adminPage.goto('/es/admin/denuncias');
    await adminPage.locator('#report-search').fill(reporterId);
    await adminPage.getByRole('button', { name: 'Filtrar', exact: true }).click();
    const specific = adminPage.getByRole('row').filter({ hasText: reporterId }).filter({ hasText: review });
    const recipeRow = adminPage.getByRole('row').filter({ hasText: reporterId }).filter({ hasNotText: review });
    await expect(specific).toHaveCount(1);
    await expect(recipeRow).toHaveCount(1);
    await specific.getByRole('button', { name: 'Marcar en revisión' }).click();
    await expect(specific).toContainText('En revisión');
    await expect(adminPage.locator('.flash-success[role="status"]')).toContainText('Denuncia actualizada');
    await recipeRow.getByRole('button', { name: 'Rechazar denuncia' }).click();
    await expect(recipeRow).toContainText('Rechazada');
    await expect(recipeRow).toContainText('Sin ocultación por moderación');
    const resolve = timing.start('report-resolve', adminPage);
    await specific.getByRole('button', { name: 'Resolver y ocultar' }).click();
    await expect(specific).toContainText('Resuelta');
    await expect(specific).toContainText('Oculto por moderación');
    resolve();
    for (const width of [320, 375, 1440]) {
      await adminPage.setViewportSize({ width, height: 900 });
      await expect(specific.getByText('Oculto por moderación', { exact: true })).toBeVisible();
      await expect(recipeRow.getByText('Sin ocultación por moderación', { exact: true })).toBeVisible();
      expect(await adminPage.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true);
    }
    const response = await publicPage.goto(recipe);
    expect(response.status()).toBe(200);
    await expect(publicPage.getByRole('heading', { name: recipeTitle })).toBeVisible();
    await expect(publicPage.getByText(review, { exact: true })).toHaveCount(0);

    await authorPage.goto(recipe);
    await expect(authorPage.locator('.review-own textarea')).toHaveValue(review);
    await expect(authorPage.locator('.review-own .review-visibility')).toContainText('Retirada de la vista pública');
    await authorPage.goto('/es/perfil/opiniones');
    const profile = authorPage.locator('.profile-review-card').filter({ hasText: review });
    await expect(profile).toBeVisible();
    await expect(profile.locator('.profile-review-status')).toHaveText('Retirada de la vista pública');
    await timing.attach();
  } finally {
    await author.close();
    await reporter.close();
    await admin.close();
    await anonymous.close();
  }
});
