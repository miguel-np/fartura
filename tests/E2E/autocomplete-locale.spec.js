const { test, expect } = require('@playwright/test');
const { execFile } = require('node:child_process');
const { promisify } = require('node:util');
const { randomBytes } = require('node:crypto');

const run = promisify(execFile);
const fixture = (action, token) => run(process.env.E2E_PHP_BIN || 'php', [
  'tests/E2E/support/autocomplete-locale-fixture.php', action, token,
], { timeout: 20_000 });

for (const scenario of [
  { ui: 'es', content: 'gl', search: '/es/buscar', recipe: '/es/recetas/', title: 'Caldo de proba GL', back: 'Volver a resultados', slug: 'slugGl', touch: false, hide: false },
  { ui: 'gl', content: 'es', search: '/gl/procurar', recipe: '/gl/receitas/', title: 'Caldo de proba ES', back: 'Volver aos resultados', slug: 'slugEs', touch: true, hide: false },
  { ui: 'es', content: 'gl', search: '/es/buscar', recipe: '/es/recetas/', title: 'Caldo de proba GL', back: 'Volver a resultados', slug: 'slugGl', touch: false, hide: true },
]) {
  test.describe(`autocomplete locale ${scenario.ui}-${scenario.content} ${scenario.hide ? 'hidden collision' : 'visible collision'}`, () => {
    test.use({ hasTouch: scenario.touch, viewport: { width: scenario.touch ? 375 : 1440, height: 900 } });
    test('opens the actual matching recipe and returns to the original search', async ({ page, request }) => {
      const token = randomBytes(6).toString('hex');
      try {
        const { stdout } = await fixture('seed', token);
        const info = JSON.parse(stdout);
        if (scenario.hide) await fixture('hide-competitor', token);
        const title = scenario.title + ' ' + token;
        const params = new URLSearchParams({ q: title });
        const response = await request.get(scenario.search + '/autocomplete?' + params);
        expect(response.status()).toBe(200);
        const { results } = await response.json();
        expect(results).toHaveLength(1);
        expect(results[0]).toMatchObject({ recipe_id: info.id, slug: info[scenario.slug], locale: scenario.content, title });

        await page.goto(scenario.search + '?' + params);
        const card = page.locator('.recipe-card__title').getByRole('link', { name: title, exact: true });
        const fullResultUrl = new URL(await card.getAttribute('href'), page.url());
        expect(fullResultUrl.searchParams.get('content_locale')).toBe(scenario.content);

        const input = page.locator('#search-q');
        await input.fill('');
        await input.fill(title);
        const option = page.getByRole('option', { name: title, exact: true }).first();
        await expect(option).toBeVisible();
        await expect(option).toHaveAttribute('data-analytics-recipe-id', info.id);
        await expect(option).toHaveAttribute('data-analytics-locale', scenario.ui);
        if (scenario.touch) {
          await option.tap();
        } else {
          await input.press('ArrowDown');
          await input.press('Enter');
        }
        await expect(page.getByRole('heading', { level: 1, name: title })).toBeVisible();
        const actualUrl = new URL(page.url());
        expect(actualUrl.pathname).toBe(scenario.recipe + info[scenario.slug]);
        expect(actualUrl.searchParams.get('content_locale')).toBe(scenario.content);
        await expect(page.locator('html')).toHaveAttribute('lang', scenario.ui);
        await page.getByRole('link', { name: scenario.back }).click();
        await expect(input).toHaveValue(title);
        await expect(card).toBeVisible();
      } finally {
        await fixture('retire', token);
      }
    });
  });
}
