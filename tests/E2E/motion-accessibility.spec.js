const { test, expect } = require('@playwright/test');

test('reduced motion keeps content visible without reveal transforms', async ({ page }) => {
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.goto('/es');

  await expect(page.locator('#main-content')).toBeVisible();
  await expect(page.getByRole('heading', { level: 1 }).first()).toBeVisible();
  const state = await page.evaluate(() => ({
    motionClass: document.documentElement.classList.contains('fartura-motion'),
    hiddenReveals: [...document.querySelectorAll('.reveal-on-scroll')].filter((element) => {
      const style = getComputedStyle(element);
      return style.opacity !== '1' || style.transform !== 'none'
        || style.animationName !== 'none' || style.transitionDuration !== '0s';
    }).length,
  }));
  expect(state.motionClass).toBe(false);
  expect(state.hiddenReveals).toBe(0);

  const search = page.locator('#home-search-q');
  await search.focus();
  await expect(search).toBeFocused();
});

test('content is revealed when IntersectionObserver is unavailable', async ({ page }) => {
  await page.addInitScript(() => {
    Object.defineProperty(window, 'IntersectionObserver', {
      configurable: true,
      writable: true,
      value: undefined,
    });
  });
  await page.goto('/es');

  await expect(page.locator('html')).toHaveClass(/fartura-motion/);
  const invisible = await page.locator('.reveal-on-scroll:not(.is-visible)').count();
  expect(invisible).toBe(0);
  await expect(page.locator('#main-content')).toBeVisible();
});
