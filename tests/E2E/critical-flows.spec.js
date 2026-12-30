const { test, expect } = require('@playwright/test');
const crypto = require('node:crypto');

const editorEmail = process.env.E2E_EDITOR_EMAIL || 'e2e-editor@example.test';
const editorPassword = process.env.E2E_EDITOR_PASSWORD || 'E2eEditor!123456';
const adminEmail = process.env.E2E_ADMIN_EMAIL || 'e2e-admin@example.test';
const communityFixtureEmail = process.env.E2E_COMMUNITY_EMAIL || 'e2e-community@example.test';
const communityFixturePassword = process.env.E2E_COMMUNITY_PASSWORD || 'E2eCommunity!123456';
const adminPassword = process.env.E2E_ADMIN_PASSWORD || 'E2eAdmin!123456';
const adminTotpSecret = 'JBSWY3DPEHPK3PXP';

// Each serial attempt uses fresh synthetic principals, matching prepare.php.
function serialEmail(email, actor, retry) {
  const at = email.lastIndexOf('@');
  return `${email.slice(0, at)}+serial-${actor}-${retry}${email.slice(at)}`;
}

function serialHeaders(actorIndex, retry) {
  return { 'X-Forwarded-For': `198.51.100.${40 + actorIndex * 3 + retry}` };
}

async function login(page, email, password, path = '/login') {
  await page.goto(path);
  await page.getByLabel('Correo electrónico').fill(email);
  await page.getByLabel('Contraseña').fill(password);
  await page.getByRole('button', { name: 'Acceder' }).click();
  await expect(page).toHaveURL(/\/es\/?$/);
}

function totpCode(secret, timestamp = Math.floor(Date.now() / 1000)) {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  let buffer = 0;
  let bits = 0;
  const bytes = [];

  for (const character of secret) {
    const value = alphabet.indexOf(character.toUpperCase());
    if (value < 0) {
      throw new Error('Invalid TOTP secret.');
    }
    buffer = (buffer << 5) | value;
    bits += 5;
    if (bits >= 8) {
      bits -= 8;
      bytes.push((buffer >> bits) & 0xff);
    }
  }

  const counter = Math.floor(timestamp / 30);
  const counterBuffer = Buffer.alloc(8);
  counterBuffer.writeUInt32BE(Math.floor(counter / 0x100000000), 0);
  counterBuffer.writeUInt32BE(counter >>> 0, 4);
  const digest = crypto.createHmac('sha1', Buffer.from(bytes)).update(counterBuffer).digest();
  const offset = digest[19] & 0x0f;
  const value = ((digest[offset] & 0x7f) << 24)
    | ((digest[offset + 1] & 0xff) << 16)
    | ((digest[offset + 2] & 0xff) << 8)
    | (digest[offset + 3] & 0xff);

  return String(value % 1_000_000).padStart(6, '0');
}
async function submitDraftWithFeedback(page) {
  let submitState;
  await page.exposeFunction('captureEditorialSubmit', (state) => { submitState = state; });
  await page.locator('form[data-dynamic-form]').evaluate((form) => {
    form.addEventListener('submit', (event) => {
      void window.captureEditorialSubmit({
        busy: form.getAttribute('aria-busy'),
        disabled: event.submitter.disabled,
        intent: form.querySelector('input[data-submitting-intent][name="intent"]')?.value,
        prevented: event.defaultPrevented,
      });
    }, { once: true });
  });
  let releasePost;
  const postCanContinue = new Promise((resolve) => { releasePost = resolve; });
  await page.route('**/editor/recetas/nueva', async (route) => {
    if (route.request().method() === 'POST') {
      await postCanContinue;
    }
    await route.continue();
  });
  const saveDraftButton = page.locator('button[name="intent"][value="draft"]');
  await expect(saveDraftButton).toHaveText('Guardar borrador');
  const pendingClick = saveDraftButton.click();
  try {
    await expect.poll(() => submitState).toEqual({ busy: 'true', disabled: true, intent: 'draft', prevented: false });
  } finally {
    releasePost();
    await pendingClick;
  }
}

async function assertFavoritePersists(page, recipePath) {
  const favoriteButton = page.locator('form[action*="/favorito"] button').first();
  await expect(favoriteButton).toBeVisible();
  await expect(favoriteButton).toContainText('Guardar en favoritos');
  const [submitted, redirected] = await Promise.all([
    page.waitForResponse((response) =>
      response.request().method() === 'POST' && response.url().includes('/favorito')
    ),
    page.waitForResponse((response) =>
      response.request().method() === 'GET'
      && response.request().isNavigationRequest()
      && new URL(response.url()).pathname === recipePath
    ),
    favoriteButton.click(),
  ]);
  expect(submitted.status()).toBe(303);
  expect(redirected.status()).toBe(200);
  await expect(favoriteButton).toContainText('Guardado en favoritos');
  await page.waitForLoadState('load');
  await page.reload();
  await expect(favoriteButton).toContainText('Guardado en favoritos');
}

async function verifyImplicitDraft(page) {
  const implicitTitle = `Borrador por teclado ${Date.now()}`;
  await page.goto('/es/editor/recetas/nueva');
  const titleField = page.getByRole('textbox', { name: 'Título', exact: true });
  await titleField.fill(implicitTitle);
  await page.locator('input[name="ingredients[0][reference]"]').fill('patata');
  await page.locator('textarea[name="steps[0][instruction]"]').fill('Cocer la patata.');
  await titleField.press('Enter');
  await expect(page).toHaveURL(/\/es\/editor\/recetas$/);
  const implicitRow = page.getByRole('row').filter({ hasText: implicitTitle });
  await expect(implicitRow.locator('.badge-draft')).toHaveCount(1);
  await expect(implicitRow.getByRole('link', { name: 'Ver pública' })).toHaveCount(0);

  await implicitRow.getByRole('link', { name: 'Editar', exact: true }).click();
  const editedImplicitTitle = `${implicitTitle} editado`;
  await titleField.fill(editedImplicitTitle);
  await titleField.press('Enter');
  await expect(page).toHaveURL(/\/es\/editor\/recetas$/);
  const editedImplicitRow = page.getByRole('row').filter({ hasText: editedImplicitTitle });
  await expect(editedImplicitRow.locator('.badge-draft')).toHaveCount(1);
  await expect(editedImplicitRow.getByRole('link', { name: 'Ver pública' })).toHaveCount(0);
  await editedImplicitRow.getByRole('link', { name: 'Editar', exact: true }).click();
  await page.getByRole('button', { name: 'Guardar cambios y publicar', exact: true }).click();
  await expect(page).toHaveURL(/\/es\/editor\/recetas$/);
  await expect(editedImplicitRow.locator('.badge-published')).toHaveCount(1);
}

let recipeTitle = '';
let communityEmail = '';
let reviewBody = '';
let recipePath = '';
let editorEditPath = '';

test.describe.serial('critical browser flows', () => {
  test('editorial create, edit and publish', async ({ page }, testInfo) => {
    test.setTimeout(60_000);
    await page.setExtraHTTPHeaders(serialHeaders(0, testInfo.retry));
    await login(page, serialEmail(editorEmail, 'editor', testInfo.retry), editorPassword);

    await verifyImplicitDraft(page);

    const suffix = Date.now().toString();
    recipeTitle = `Receta E2E ${suffix}`;

    await page.goto('/editor/recetas/nueva');
    await page.getByRole('textbox', { name: 'Título', exact: true }).fill(recipeTitle);
    await page.locator('input[name="ingredients[0][reference]"]').fill('harina');
    await page.locator('input[name="ingredients[0][quantity]"]').fill('500');
    await page.locator('input[name="ingredients[0][unit]"]').fill('g');
    await page.locator('textarea[name="steps[0][instruction]"]').fill('Mezclar los ingredientes.');
    for (const list of ['ingredients', 'steps']) {
      const add = page.locator('[data-dynamic-add="' + list + '"]');
      const rows = page.locator('[data-dynamic-list="' + list + '"] [data-dynamic-row]');
      await add.click();
      await add.click();
      await expect(rows).toHaveCount(3);
      await rows.nth(1).locator('[data-dynamic-remove]').press('Enter');
      await expect(rows).toHaveCount(2);
      await expect(rows.last().locator('input:not([type="hidden"]),textarea').first()).toBeFocused();
    }
    await page.locator('input[name="ingredients[1][reference]"]').fill('agua');
    await page.locator('textarea[name="steps[1][instruction]"]').fill('Amasar.');
    await submitDraftWithFeedback(page);
    await page.waitForURL('**/editor/recetas');

    const row = page.getByRole('row').filter({ hasText: recipeTitle });
    await expect(row).toBeVisible();
    const withdraw = row.locator('.withdraw summary');
    await withdraw.click();
    await expect(row.locator('.withdraw form')).toContainText(recipeTitle);
    await page.keyboard.press('Escape');
    await expect(withdraw).toBeFocused();
    await expect(row.locator('.withdraw form')).toBeHidden();
    editorEditPath = await row.getByRole('link', { name: 'Editar' }).getAttribute('href');
    expect(editorEditPath).toMatch(/^\/es\/editor\/recetas\/[^/]+\/editar$/);
    await row.getByRole('link', { name: 'Editar' }).click();
    await expect(page.getByRole('textbox', { name: 'Título', exact: true })).toHaveValue(recipeTitle);
    await expect(page.locator('input[name="ingredients[0][reference]"]')).toHaveValue('harina');
    await expect(page.locator('textarea[name="steps[0][instruction]"]')).toHaveValue('Mezclar los ingredientes.');

    await expect(page.locator('input[name="ingredients[1][reference]"]')).toHaveValue('agua');
    await expect(page.locator('textarea[name="steps[1][instruction]"]')).toHaveValue('Amasar.');
    recipeTitle = `${recipeTitle} Editada`;
    await page.getByRole('textbox', { name: 'Título', exact: true }).fill(recipeTitle);
    await page.getByRole('button', { name: 'Guardar nueva versión' }).click();
    await page.waitForURL('**/editor/recetas');

    const editedRow = page.getByRole('row').filter({ hasText: recipeTitle });
    await expect(editedRow).toBeVisible();
    await editedRow.getByRole('button', { name: 'Publicar' }).click();
    await page.waitForURL('**/editor/recetas');

    const publishedRow = page.getByRole('row').filter({ hasText: recipeTitle });
    await expect(publishedRow.locator('.badge-published')).toHaveCount(1);
    await publishedRow.getByRole('link', { name: 'Ver pública' }).click();
    await expect(page.getByRole('heading', { name: recipeTitle })).toBeVisible();
    recipePath = new URL(page.url()).pathname;
    expect(recipePath).toMatch(/^\/es\/recetas\/[^/]+$/);

    await page.locator('.account-menu-trigger').click();
    await page.locator('.account-menu-panel').getByRole('link', { name: 'Salir', exact: true }).click();
    await expect(page).toHaveURL(/\/es\/acceder$/);
  });

  test('verified community member can create and publish without an editorial role', async ({ browser }, testInfo) => {
    const context = await browser.newContext({ extraHTTPHeaders: serialHeaders(1, testInfo.retry) });
    const page = await context.newPage();
    await login(page, serialEmail(communityFixtureEmail, 'author', testInfo.retry), communityFixturePassword, '/es/acceder');

    const title = 'Receta comunidad E2E ' + Date.now();
    await page.goto('/es/editor/recetas/nueva');
    await page.getByRole('textbox', { name: 'Título', exact: true }).fill(title);
    await page.locator('input[name="ingredients[0][reference]"]').fill('patatas');
    await page.locator('textarea[name="steps[0][instruction]"]').fill('Cocer las patatas hasta que estén tiernas.');
    const publishResponse = page.waitForResponse((response) =>
      response.request().method() === 'POST' && response.url().endsWith('/editor/recetas/nueva')
    );
    await page.getByRole('button', { name: 'Publicar receta', exact: true }).click();
    expect((await publishResponse).status()).toBe(303);
    await page.waitForURL('**/editor/recetas');

    const row = page.getByRole('row').filter({ hasText: title });
    await expect(row.locator('.badge-published')).toHaveCount(1);
    await row.getByRole('link', { name: 'Ver pública' }).click();
    await expect(page.getByRole('heading', { name: title })).toBeVisible();
    await context.close();
  });

  test('login, search, favorite, collection and review', async ({ browser }, testInfo) => {
    const context = await browser.newContext({
      extraHTTPHeaders: serialHeaders(2, testInfo.retry),
    });
    const page = await context.newPage();
    communityEmail = serialEmail(communityFixtureEmail, 'reviewer', testInfo.retry);
    reviewBody = `Opinión E2E pendiente ${Date.now()}.`;
    const collectionName = `Colección E2E ${Date.now()}`;

    await login(page, communityEmail, communityFixturePassword);

    await page.goto(`/buscar?q=${encodeURIComponent(recipeTitle)}`);
    await expect(page.getByRole('link', { name: recipeTitle, exact: true })).toBeVisible();

    await page.getByRole('link', { name: recipeTitle }).click();
    await expect(page.getByRole('heading', { name: recipeTitle })).toBeVisible();

    const cookingToggle = page.getByRole('button', { name: 'Empezar modo cocina' });
    await expect(cookingToggle).toBeVisible();
    await cookingToggle.click();
    await expect(page.locator('body')).toHaveClass(/cooking-mode/);

    const cookingStep = page.locator('[data-cooking-step]').first();
    await cookingStep.focus();
    await cookingStep.press('Enter');
    await expect(cookingStep).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('[data-cooking-progress]')).toContainText('1 de 2');
    const next = page.locator('[data-cooking-next]');
    await next.click();
    await expect(cookingStep).toHaveAttribute('aria-pressed', 'false');
    await page.locator('[data-cooking-prev]').click();
    await expect(cookingStep).toHaveAttribute('aria-pressed', 'true');
    await next.click();
    await next.click();
    await expect(page.getByRole('dialog')).toBeHidden();
    await expect(cookingToggle).toBeFocused();
    await cookingToggle.click();
    await page.getByRole('button', { name: 'Salir del modo cocina' }).click();
    await expect(page.locator('body')).not.toHaveClass(/cooking-mode/);

    await assertFavoritePersists(page, recipePath);

    await page.locator('nav.site-nav').getByRole('link', { name: 'Colecciones', exact: true }).click();
    await page.getByLabel('Nueva colección').fill(collectionName);
    const collectionResponse = page.waitForResponse((response) =>
      response.request().method() === 'POST' && response.url().includes('/colecciones')
    );
    await page.getByRole('button', { name: 'Crear colección' }).click();
    expect((await collectionResponse).status()).toBe(303);
    await page.waitForURL(/\/es\/colecciones/);
    await expect(page.getByText(collectionName, { exact: true })).toHaveCount(1);

    await page.goto(recipePath);
    const existingReviewDelete = page.getByRole('button', { name: 'Eliminar opinión' });
    if (await existingReviewDelete.count()) {
      await existingReviewDelete.click();
      await page.waitForURL(/recetas/);
    }
    await page.getByLabel('Valoración').selectOption('5');
    await page.getByLabel('Comentario').fill('   ');
    const invalidReviewResponse = page.waitForResponse((response) =>
      response.request().method() === 'POST' && response.url().includes('/opiniones')
    );
    await page.getByRole('button', { name: 'Enviar opinión' }).click();
    expect((await invalidReviewResponse).status()).toBe(303);
    await expect(page.getByRole('alert')).toHaveText('Escribe un comentario antes de enviar tu opinión.');

    await page.getByLabel('Comentario').fill(reviewBody);
    const reviewResponse = page.waitForResponse((response) =>
      response.request().method() === 'POST' && response.url().includes('/opiniones')
    );
    await page.getByRole('button', { name: 'Enviar opinión' }).click();
    expect((await reviewResponse).status()).toBe(303);
    await page.waitForURL(/\/es\/recetas\//);
    await expect(page.locator('#community-reviews')).toContainText(reviewBody);
    await page.waitForLoadState('load');
    await page.reload();
    await expect(page.locator('#community-reviews')).toHaveCount(1);
    await expect(page.locator('#community-reviews')).toContainText(reviewBody);

    await page.locator('.account-menu-trigger').click();
    await page.locator('.account-menu-panel').getByRole('link', { name: 'Salir', exact: true }).click();
    await expect(page).toHaveURL(/\/es\/acceder$/);
    await context.close();
  });

  test('admin moderation and authorization failures', async ({ browser }, testInfo) => {
    const community = await browser.newContext({ extraHTTPHeaders: serialHeaders(2, testInfo.retry) });
    const communityPage = await community.newPage();
    await login(communityPage, communityEmail, communityFixturePassword);

    const editorialResponse = await communityPage.goto('/es/editor/recetas');
    expect(editorialResponse.status()).toBe(200);
    await expect(communityPage.getByRole('row').filter({ hasText: recipeTitle })).toHaveCount(0);
    const otherAuthorsRecipe = await communityPage.goto(editorEditPath);
    expect(otherAuthorsRecipe.status()).toBe(403);
    const adminResponse = await communityPage.goto('/admin');
    expect(adminResponse.status()).toBe(403);

    await community.close();

    const admin = await browser.newContext({ extraHTTPHeaders: serialHeaders(3, testInfo.retry) });
    const adminPage = await admin.newPage();
    await adminPage.goto('/login');
    await adminPage.getByLabel('Correo electrónico').fill(serialEmail(adminEmail, 'admin', testInfo.retry));
    await adminPage.getByLabel('Contraseña').fill(adminPassword);
    await adminPage.getByRole('button', { name: 'Acceder' }).click();
    await adminPage.waitForURL('**/admin/2fa/verify');
    await adminPage.getByLabel('Código').fill(totpCode(adminTotpSecret));
    await adminPage.getByRole('button', { name: 'Verificar' }).click();
    await adminPage.waitForURL('**/admin', { timeout: 10000 });

    const reviewsResponse = await adminPage.goto('/admin/opiniones');
    expect(reviewsResponse.status()).toBe(200);
    await expect(adminPage).toHaveURL(/\/es\/admin\/opiniones$/);
    await expect(adminPage.getByRole('heading', { level: 1, name: 'Cola de opiniones', exact: true })).toBeVisible({ timeout: 10000 });
    await expect(adminPage.getByText(reviewBody)).toHaveCount(0);

    await adminPage.locator('.account-menu-trigger').click();
    await adminPage.locator('.account-menu-panel').getByRole('link', { name: 'Salir', exact: true }).click();
    await admin.close();

    const verified = await browser.newContext();
    const verifiedPage = await verified.newPage();
    await verifiedPage.goto(recipePath);
    await expect(verifiedPage.getByText(reviewBody)).toBeVisible();
    await verified.close();
  });
});
