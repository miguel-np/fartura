const { test, expect } = require('@playwright/test');

test('anonymous discovery returns to the same search context', async ({ page }) => {
  await page.goto('/es');
  const firstRecipe = page.locator('.recipe-card__title a').first();
  if (await firstRecipe.count() === 0) {
    test.skip(true, 'The test environment has no published recipe fixture.');
  }

  const title = (await firstRecipe.innerText()).trim();
  const homeSearch = page.locator('#home-search-q');
  await homeSearch.fill(title);
  await homeSearch.press('Enter');
  await expect(page).toHaveURL(/\/es\/buscar\?q=/);
  await expect(page.locator('#search-q')).toHaveValue(title);
  const result = page.getByRole('link', { name: title, exact: true }).first();
  await expect(result).toBeVisible();
  await result.click();
  await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible();

  await page.goBack();
  await expect(page).toHaveURL(/\/es\/buscar\?q=/);
  await expect(page.locator('#search-q')).toHaveValue(title);
  await expect(page.getByRole('link', { name: title, exact: true }).first()).toBeVisible();
});

test('explore without typing opens a public recipe and returns to discovery', async ({ page }, testInfo) => {
  for (const width of [320, 375, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    await page.goto('/es');
    const explore = page.locator('.home-hero').getByRole('link', { name: 'Explorar recetas', exact: true });
    await expect(explore).toBeVisible();
    await expect(explore).toHaveAttribute('href', '/es/buscar');
    await explore.click();
    await expect(page).toHaveURL(/\/es\/buscar$/);
    await expect(page.getByRole('heading', { level: 1, name: 'Explorar recetas' })).toBeVisible();
    const discovery = page.locator('section[aria-labelledby="explore-recipes"]');
    const first = discovery.locator('.recipe-card__title a').first();
    await expect(first).toBeVisible();
    await expect(page.locator('#search-q')).toHaveValue('');
    await expect(discovery.locator('[data-analytics-impression]')).toHaveCount(0);
    const dimensions = await page.evaluate(() => ({
      viewport: document.documentElement.clientWidth,
      content: document.documentElement.scrollWidth,
    }));
    expect(dimensions.content).toBeLessThanOrEqual(dimensions.viewport + 1);
    const title = await first.innerText();
    await first.focus();
    await expect(first).toBeFocused();
    const screenshot = testInfo.outputPath(`explore-${width}.png`);
    await page.screenshot({ path: screenshot, fullPage: true, animations: 'disabled' });
    await testInfo.attach(`explore-${width}`, { path: screenshot, contentType: 'image/png' });
    await first.press('Enter');
    await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible();
    await page.locator('.recipe-header a.button-ghost[href="/es/buscar"]').click();
    await expect(page).toHaveURL(/\/es\/buscar$/);
    await expect(discovery.getByRole('link', { name: title, exact: true })).toBeVisible();
  }
});

test('mobile autocomplete leaves every suggestion reachable and preserves the query', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 812 });
  await page.goto('/es/buscar');
  await page.locator('.recipe-card__title a').first().click();
  const input = page.locator('#nav-search-q');
  const navigation = page.locator('.mobile-nav');
  await expect(navigation).toBeVisible();
  const slug = new URL(page.url()).pathname.split('/').pop();
  const titles = ['Tarta', 'Lasaña', 'Flan', 'Helado', 'Ensalada', 'Filloas'];
  await page.route('**/buscar/autocomplete*', (route) => route.fulfill({
    json: { results: titles.map(title => ({ title, slug })) },
  }));
  await input.fill('La');
  const options = page.locator('#nav-search-suggestions [role="option"]');
  await expect(options.first()).toHaveText('Lasaña');
  await expect(options.first()).toHaveAccessibleName('Lasaña');
  await expect(navigation).toBeHidden();
  await input.press('Escape');
  await input.blur();
  await expect(navigation).toBeVisible();

  await page.setViewportSize({ width: 375, height: 440 });
  await input.fill('la');
  await expect(options).toHaveCount(6);
  await expect(navigation).toBeHidden();
  await options.last().click();
  await page.getByRole('link', { name: 'Volver a resultados' }).click();
  await expect(page.locator('#search-q')).toHaveValue('la');
});

test('invalid sign-in explains the error without revealing account existence', async ({ page }, testInfo) => {
  await page.setExtraHTTPHeaders({ 'X-Forwarded-For': `198.51.100.${30 + testInfo.retry}` });
  await page.goto('/es/acceder');
  await page.getByLabel('Correo electrónico').fill('journey-invalid@example.test');
  await page.getByLabel('Contraseña').fill('InvalidPassword!123');
  await page.getByRole('button', { name: 'Acceder' }).click();

  const error = page.getByRole('alert');
  await expect(error).toContainText('El correo o la contraseña no son correctos.');
  await expect(error).not.toContainText('journey-invalid@example.test');
  await expect(page.getByLabel('Correo electrónico')).toBeVisible();
  await expect(page.getByLabel('Contraseña')).toBeVisible();
  await expect(page.getByRole('link', { name: /contraseña/i }).first()).toBeVisible();
});
