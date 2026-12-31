// Product-level responsive, accessibility and interaction coverage for #143.
const { test, expect } = require('@playwright/test');

const editorEmail = process.env.E2E_EDITOR_EMAIL || 'e2e-editor@example.test';
const editorPassword = process.env.E2E_EDITOR_PASSWORD || 'E2eEditor!123456';

async function assertAccessiblePage(page) {
  await expect(page.locator('html')).toHaveAttribute('lang', /.+/);
  await expect(page.locator('main#main-content')).toHaveCount(1);
  await expect(page.locator('main#main-content')).toHaveAttribute('tabindex', '-1');
  await expect(page.locator('nav.site-nav[aria-label]')).toHaveCount(1);

  const ids = await page.locator('[id]').evaluateAll((nodes) => nodes.map((node) => node.id));
  expect(new Set(ids).size).toBe(ids.length);

  await expect(page.locator('img:not([alt])')).toHaveCount(0);

  const headings = await page.locator('h1,h2,h3,h4,h5,h6').evaluateAll((nodes) =>
    nodes.map((node) => Number(node.tagName.substring(1))),
  );
  expect(headings.filter((level) => level === 1).length).toBeLessThanOrEqual(1);
  for (let i = 1; i < headings.length; i += 1) {
    expect(headings[i] - headings[i - 1]).toBeLessThanOrEqual(1);
  }

  const unlabeledInputs = await page.locator('input,textarea,select').evaluateAll((nodes) => nodes.filter((node) => {
    if (node.type === 'hidden') return false;
    if (node.getAttribute('aria-label') || node.getAttribute('aria-labelledby')) return false;
    if (node.labels && node.labels.length > 0) return false;
    return true;
  }).length);
  expect(unlabeledInputs).toBe(0);

  await page.locator('body').press('Tab');
  const focused = await page.evaluate(() =>
    Boolean(document.activeElement && document.activeElement.matches('a,button,input,textarea,select,[tabindex]:not([tabindex="-1"])')),
  );
  expect(focused).toBeTruthy();

  const overflow = await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
  expect(overflow).toBeTruthy();
}

test.describe('critical SSR accessibility and responsive checks', () => {
  for (const viewport of [
    { name: 'small-mobile', width: 320, height: 740 },
    { name: 'mobile', width: 375, height: 812 },
    { name: 'tablet', width: 768, height: 1024 },
    { name: 'desktop', width: 1440, height: 900 },
  ]) {
    test(`${viewport.name}: public pages`, async ({ browser }) => {
      const context = await browser.newContext({ viewport: { width: viewport.width, height: viewport.height } });
      const page = await context.newPage();

      const authPaths = ['/registro', '/login', '/recuperar-contrasena', '/verificar-email'];
      for (const path of ['/', '/buscar', ...authPaths]) {
        await page.goto(path, { waitUntil: 'networkidle' });
        await assertAccessiblePage(page);
        if (authPaths.includes(path)) {
          await expect(page.locator('.auth-page')).toHaveCount(1);
          await expect(page.locator('.auth-card')).toHaveCount(1);
        } else {
          await expect(page.locator('.auth-page')).toHaveCount(0);
          await expect(page.locator('.auth-card')).toHaveCount(0);
        }
        await expect(page.locator('[style]')).toHaveCount(0);
      }

      await context.close();
    });
  }



  test('authentication surfaces keep the editorial shell on mobile and desktop', async ({ browser }) => {
    for (const viewport of [
      { width: 320, height: 740 },
      { width: 768, height: 1024 },
      { width: 1440, height: 900 },
    ]) {
      const context = await browser.newContext({ viewport });
      const page = await context.newPage();

      await page.goto('/login', { waitUntil: 'networkidle' });
      await expect(page.locator('.auth-shell')).toBeVisible();
      await expect(page.locator('.auth-card')).toBeVisible();
      await expect(page.locator('.auth-submit')).toBeVisible();
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBeTruthy();

      await context.close();
    }
  });

  test('navigation keeps discovery and search visible for anonymous users', async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const page = await context.newPage();

    await page.goto('/es', { waitUntil: 'networkidle' });
    await expect(page.locator('nav.site-nav').getByRole('link', { name: 'Recetas', exact: true })).toHaveAttribute('aria-current', 'page');
    const collections = page.locator('nav.site-nav').getByRole('link', { name: 'Colecciones', exact: true });
    await expect(collections).toHaveAttribute('href', '/es/colecciones');
    await expect(page.locator('main').getByRole('search')).toBeVisible();
    await expect(page.locator('nav.site-nav').getByRole('link', { name: 'Acceder', exact: true })).toBeVisible();
    await collections.click();
    await expect(page).toHaveURL(/\/es\/acceder$/);
    await expect(page.locator('main form.auth-form')).toBeVisible();

    await context.close();
  });

  test('navigation is compact and keyboard-friendly on mobile', async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: 375, height: 812 } });
    const page = await context.newPage();

    await page.goto('/buscar', { waitUntil: 'networkidle' });
    expect(await page.evaluate(() => window.innerWidth)).toBe(375);

    const mobileNav = page.locator('nav.mobile-nav');
    await expect(mobileNav).toBeVisible();
    await expect(mobileNav.getByRole('link', { name: 'Inicio', exact: true })).toBeVisible();
    await expect(mobileNav.getByRole('link', { name: 'Explorar', exact: true })).toHaveAttribute('aria-current', 'page');
    await expect(mobileNav.getByRole('link', { name: 'Favoritos', exact: true })).toBeVisible();
    await expect(mobileNav.getByRole('link', { name: 'Perfil', exact: true })).toBeVisible();
    await expect(page.locator('.nav-primary-links')).toBeHidden();
    await expect(page.locator('.nav-account-actions')).toBeHidden();
    await expect(page.locator('main').getByRole('search')).toBeVisible();

    await context.close();
  });

  test('editorial page is keyboard and form accessible', async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('Correo electrónico').fill(editorEmail);
    await page.getByLabel('Contraseña').fill(editorPassword);
    await page.getByRole('button', { name: 'Acceder' }).click();
    await expect(page).toHaveURL(/\/es$/);
    await page.goto('/editor/recetas/nueva', { waitUntil: 'networkidle' });

    await assertAccessiblePage(page);
    await expect(page.locator('fieldset').filter({ has: page.locator('[data-dynamic-list="ingredients"]') })).toHaveCount(1);
    await expect(page.locator('fieldset').filter({ has: page.locator('[data-dynamic-list="steps"]') })).toHaveCount(1);
  });
});


test('skip link is unobscured online and offline and moves focus to main', async ({ page }) => {
  for (const width of [375, 1440]) {
    await page.setViewportSize({ width, height: 812 });
    await page.goto('/es');
    const skip = page.locator('.skip-link');
    await page.keyboard.press('Tab');
    await expect(skip).toBeFocused();
    for (const offline of [false, true]) {
      await page.context().setOffline(offline);
      const notice = page.locator('[data-network-status]');
      if (offline) await expect(notice).toBeVisible();
      // Focus alone passes even when the sticky header paints over the link.
      await expect.poll(() => skip.evaluate(link => {
        const rect = link.getBoundingClientRect();
        return [0.1, 0.5, 0.9].every(fraction =>
          link.contains(document.elementFromPoint(rect.x + rect.width * fraction, rect.y + rect.height / 2)));
      })).toBe(true);
      if (offline) await expect(notice).toBeInViewport();
    }
    await page.keyboard.press('Enter');
    await expect(page.locator('#main-content')).toBeFocused();
    await page.context().setOffline(false);
  }
});

test('autocomplete exposes loading state without mixing status into the listbox', async ({ page }) => {
  await page.goto('/buscar', { waitUntil: 'networkidle' });

  const form = page.locator('form.js-recipe-search').first();
  const input = form.locator('input[type="search"]');
  const status = form.locator('[data-search-status]');
  const autocompleteUrl = await form.getAttribute('data-autocomplete-url');
  const autocompletePath = new URL(autocompleteUrl, page.url()).pathname;

  await page.route('**' + autocompletePath + '*', async (route) => {
    await new Promise((resolve) => setTimeout(resolve, 400));
    await route.continue();
  });

  await input.fill('pa');
  await expect(status).toContainText(/Cargando/);
  await expect(form.locator('[role="listbox"] [role="status"]')).toHaveCount(0);
  await expect(input).toHaveAttribute('aria-busy', 'true');
  await expect(input).toHaveAttribute('aria-expanded', 'false');
  await expect(status).toBeHidden();
  await input.fill('ningunresultadoxyz');
  await expect(status).toContainText(/No |Sin /);
  await expect(status).toBeInViewport();
  await expect(input).toHaveAttribute('aria-expanded', 'false');
  await input.press('Escape');
  await expect(status).toBeHidden();
  await expect(input).toHaveValue('ningunresultadoxyz');
});

test('autocomplete discards selectable suggestions as soon as the query changes', async ({ page }) => {
  await page.goto('/buscar', { waitUntil: 'networkidle' });
  const form = page.locator('form.js-recipe-search').first();
  const input = form.locator('input[type="search"]');
  const listbox = form.locator('[role="listbox"]');
  const autocompleteUrl = await form.getAttribute('data-autocomplete-url');
  const autocompletePath = new URL(autocompleteUrl, page.url()).pathname;
  await page.route('**' + autocompletePath + '*', async (route) => {
    const query = new URL(route.request().url()).searchParams.get('q');
    const title = query === 'pa' ? 'Pasta' : 'Tortilla';
    await route.fulfill({ json: { results: [{ slug: title.toLowerCase(), title }] } });
  });

  await input.fill('pa');
  await expect(listbox.getByRole('option', { name: 'Pasta' })).toBeVisible();
  await input.press('ArrowDown');
  await expect(input).toHaveAttribute('aria-activedescendant', /search-option-/);

  const state = await input.evaluate((element) => {
    element.value = 'to';
    element.dispatchEvent(new Event('input', { bubbles: true }));
    const previousList = element.closest('form').querySelector('[role="listbox"]');
    return {
      expanded: element.getAttribute('aria-expanded'),
      active: element.hasAttribute('aria-activedescendant'),
      hidden: previousList.hidden,
      options: previousList.querySelectorAll('[role="option"]').length,
    };
  });
  expect(state).toEqual({ expanded: 'false', active: false, hidden: true, options: 0 });
  await expect(listbox.getByRole('option', { name: 'Tortilla' })).toBeVisible();
  await input.press('Escape');
  await expect(listbox).toBeHidden();
  await expect(input).toHaveAttribute('aria-expanded', 'false');
});

test('offline state is announced and cleared when connection returns', async ({ page }) => {
  await page.goto('/', { waitUntil: 'networkidle' });
  const networkStatus = page.locator('[data-network-status]');

  await page.context().setOffline(true);
  await expect(networkStatus).toBeVisible();
  await expect(networkStatus).toContainText(/no hay conexión|non hai conexión/);

  await page.context().setOffline(false);
  await expect(networkStatus).toContainText(/Conexión restaurada/);
});

test('reduced-motion preference disables scroll animation', async ({ browser }) => {
  const context = await browser.newContext({
    reducedMotion: 'reduce',
    viewport: { width: 375, height: 812 },
  });
  const page = await context.newPage();

  await page.goto('/', { waitUntil: 'networkidle' });
  await expect.poll(() => page.evaluate(() => getComputedStyle(document.documentElement).scrollBehavior)).toBe('auto');

  await context.close();
});
