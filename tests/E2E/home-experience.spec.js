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
        featured: element.classList.contains('home-hero--featured'),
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
    if (width >= 1024 && !layout.featured) {
      expect(layout.search.left).toBeGreaterThanOrEqual(Math.max(layout.heading.right, layout.intro.right));
      expect(layout.search.top).toBeLessThan(layout.intro.bottom);
      expect(layout.search.right - layout.search.left).toBeGreaterThan(width * 0.3);
    } else {
      expect(layout.intro.bottom).toBeLessThanOrEqual(layout.search.top + 1);
    }
    expect(layout.document).toBeLessThanOrEqual(layout.viewport + 1);
  }
});

test('desktop discovery shows the first recipe when no cover is available', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 812 });
  await page.goto('/es');
  const hero = page.locator('.home-hero');
  // A published cover can be present in a shared browser fixture.
  await hero.evaluate(element => {
    element.querySelector('.home-hero__feature')?.remove();
    element.classList.remove('home-hero--featured');
  });
  await expect(page.locator('section[aria-labelledby="latest-recipes"] .recipe-card__title a').first()).toBeInViewport({ ratio: 1 });
});
