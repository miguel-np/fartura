const { test, expect } = require('@playwright/test');

test('small quantities stay precise in the recipe and when reopening cooking mode', async ({ page }) => {
  await page.goto('/es/recetas/tortilla-e2e');
  const decrease = page.locator('[data-servings-decrease]');
  const increase = page.locator('[data-servings-increase]');
  const ingredients = page.locator('[data-recipe-servings] [data-ingredient-quantity]');
  const open = page.locator('[data-cooking-mode-open]');
  const dialog = page.getByRole('dialog');

  for (const [servings, salt] of [[4, '0,001'], [3, '0,00075'], [2, '0,0005'], [1, '0,00025'], [4, '0,001']]) {
    const current = Number(await page.locator('[data-servings-output]').innerText());
    for (let i = 0; i < Math.abs(servings - current); i++) {
      await (servings < current ? decrease : increase).click();
    }
    const expected = [String(125 * servings), salt];
    await expect(ingredients).toHaveText(expected);
    await open.click();
    await expect(dialog.locator('[data-cooking-mode-close]')).toBeFocused();
    if (servings === 4 && current === 4) await dialog.locator('summary').click();
    await expect(dialog.locator('[data-ingredient-quantity]')).toHaveText(expected);
    await page.keyboard.press('Escape');
    await expect(open).toBeFocused();
  }
});
