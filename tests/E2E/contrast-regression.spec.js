const { test, expect } = require('@playwright/test');

async function expectContrast(locator, minimum = 4.5, border = false) {
  await expect(locator.first()).toBeVisible();
  const ratios = await locator.evaluateAll((elements, checkBorder) => elements.map(element => {
    const channels = value => {
      const match = value.match(/^rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)$/);
      if (!match) throw new Error('Unsupported CSS color');
      return [Number(match[1]), Number(match[2]), Number(match[3]), match[4] === undefined ? 1 : Number(match[4])];
    };
    const luminance = value => value.slice(0, 3).map(channel => channel / 255)
      .map(channel => channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4)
      .reduce((sum, channel, index) => sum + channel * [0.2126, 0.7152, 0.0722][index], 0);
    const foreground = channels(getComputedStyle(element)[checkBorder ? 'borderTopColor' : 'color']);
    let background;
    for (let cursor = element; cursor; cursor = cursor.parentElement) {
      const style = getComputedStyle(cursor);
      const candidate = channels(style.backgroundColor);
      if (style.backgroundImage !== 'none') throw new Error('Contrast target must use a solid background');
      if (candidate[3] === 1) { background = candidate; break; }
      if (candidate[3] !== 0) throw new Error('Contrast target must not use a translucent background');
    }
    if (!background || foreground[3] !== 1) throw new Error('Cannot determine opaque text and background');
    const light = luminance(foreground), dark = luminance(background);
    return (Math.max(light, dark) + 0.05) / (Math.min(light, dark) + 0.05);
  }), border);
  expect(ratios.length).toBeGreaterThan(0);
  for (const ratio of ratios) expect.soft(ratio).toBeGreaterThanOrEqual(minimum);
}

test('the language menu maintains normal-text contrast in both locales', async ({ browser }) => {
  const context = await browser.newContext({ viewport: { width: 375, height: 812 } });
  try {
    const page = await context.newPage();
    for (const path of ['/es', '/gl']) {
      await page.goto(path);
      await page.locator('.nav-language__trigger').click();
      await expectContrast(page.locator('.nav-language__options a[aria-current="true"]'));
      await page.locator('.nav-language__options a:not([aria-current])').hover();
      await expectContrast(page.locator('.nav-language__options a:not([aria-current])'));
    }
  } finally { await context.close(); }
});

test('editorial field help and actual draft badges maintain normal-text contrast', async ({ browser }, testInfo) => {
  const context = await browser.newContext({ viewport: { width: 375, height: 812 }, extraHTTPHeaders: { 'X-Forwarded-For': '198.51.100.' + (240 + testInfo.retry) } });
  try {
    const page = await context.newPage();
    await page.goto('/es/acceder');
    await page.locator('[name="_username"]').fill(process.env.E2E_EDITOR_EMAIL || 'e2e-editor@example.test');
    await page.locator('[name="_password"]').fill(process.env.E2E_EDITOR_PASSWORD || 'E2eEditor!123456');
    await page.getByRole('button', { name: 'Acceder', exact: true }).click();
    await expect(page).toHaveURL(/\/es$/);
    await page.goto('/es/editor/recetas/nueva');
    for (const width of [375, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expectContrast(page.locator('.backoffice__form-section > .hint, .backoffice__form-section p > .hint').filter({ visible: true }));
    }
    const title = 'Contraste de borrador ' + Date.now();
    await page.locator('#recipe-title').fill(title);
    await page.locator('[name="ingredients[0][reference]"]').fill('Harina');
    await page.locator('[name="steps[0][instruction]"]').fill('Mezclar.');
    await page.getByRole('button', { name: 'Guardar borrador', exact: true }).click();
    await expect(page).toHaveURL(/\/es\/editor\/recetas$/);
    const badge = page.getByRole('row').filter({ hasText: title }).locator('.badge-draft');
    for (const width of [375, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await expectContrast(badge);
    }
  } finally { await context.close(); }
});

test('empty authentication fields have a visible boundary at rest and on hover', async ({ page }) => {
  for (const path of ['/es/acceder', '/gl/rexistro']) {
    await page.goto(path);
    const fields = page.locator('.auth-form input:visible:not([type="checkbox"])');
    await expectContrast(fields, 3, true);
    await fields.first().hover();
    await expectContrast(fields.first(), 3, true);
  }
});
