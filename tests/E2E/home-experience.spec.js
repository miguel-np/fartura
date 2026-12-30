const { test, expect } = require('@playwright/test');

const widths = [320, 375, 768, 1280, 1440];

test('home hero remains readable and operable at reference widths', async ({ page }) => {
  for (const width of widths) {
    await page.setViewportSize({ width, height: 900 });
    await page.goto('/es');

    const hero = page.locator('.home-hero');
    await expect(hero.getByRole('heading', { level: 1 })).toBeVisible();
    await expect(hero.getByRole('search')).toBeVisible();
    const input = hero.locator('#home-search-q');
    await expect(input).toBeVisible();
    await input.fill('calabaza');
    const field = await input.evaluate((element) => ({
      color: getComputedStyle(element).color,
      height: element.offsetHeight,
    }));
    expect(field.height).toBeGreaterThanOrEqual(44);
    expect(field.height).toBeLessThanOrEqual(80);
    expect(field.color).toBe(await hero.evaluate((element) => getComputedStyle(element).color));

    const layout = await hero.evaluate((element) => {
      const box = (selector) => {
        const target = element.querySelector(selector);
        if (!target) return null;
        const rect = target.getBoundingClientRect();
        return { top: rect.top, bottom: rect.bottom, left: rect.left, right: rect.right };
      };
      return {
        heading: box('h1'),
        intro: box('.hero__intro'),
        search: box('form[role="search"]'),
        viewport: document.documentElement.clientWidth,
        document: document.documentElement.scrollWidth,
      };
    });
    expect(layout.heading).not.toBeNull();
    expect(layout.intro).not.toBeNull();
    expect(layout.search).not.toBeNull();
    expect(layout.heading.bottom).toBeLessThanOrEqual(layout.intro.top + 1);
    expect(layout.intro.bottom).toBeLessThanOrEqual(layout.search.top + 1);
    expect(layout.document).toBeLessThanOrEqual(layout.viewport + 1);
  }
});
