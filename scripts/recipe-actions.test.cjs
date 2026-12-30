const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { runInNewContext } = require('node:vm');

const source = readFileSync(require('node:path').join(__dirname, '../public/js/recipe-actions.js'), 'utf8');

function openRecipe(storage) {
  const handlers = {};
  const shown = [];
  const currentStep = {
    replaceChildren: (element) => shown.push(element),
    setAttribute() {},
    classList: { remove() {} },
    addEventListener() {},
  };
  const steps = [1, 2].map((number) => ({
    querySelector: () => ({ cloneNode: () => number }),
    setAttribute() {},
    classList: { toggle() {} },
  }));
  const cookingMode = {
    open: false,
    addEventListener() {},
    querySelector: (selector) => selector === '[data-cooking-ingredients]' ? { replaceChildren() {} } : null,
    showModal() {
      this.open = true;
    },
  };
  const controls = {
    '[data-cooking-mode]': cookingMode,
    '[data-cooking-current-step]': currentStep,
    '[data-cooking-mode-open]': { addEventListener: (event, handler) => { handlers[event] = handler; } },
    '[data-cooking-step]': { addEventListener() {}, setAttribute() {} },
    '[data-recipe-servings]': { children: [], dataset: {} },
  };
  const page = {
    dataset: {},
    querySelector: (selector) => controls[selector] ?? null,
    querySelectorAll: (selector) => selector === '[data-recipe-step]' ? steps : [],
  };
  const window = { location: { pathname: '/es/recetas/example' }, ...storage };
  const document = {
    querySelector: (selector) => selector === '.recipe-page' ? page : null,
    querySelectorAll: () => [],
    addEventListener() {},
    body: { classList: { add() {} } },
    documentElement: { lang: 'es' },
  };
  runInNewContext(source, { window, document });
  handlers.click();
  assert.equal(cookingMode.open, true);
  return shown;
}

test('cooking mode works with invalid, stale or inaccessible local storage', () => {
  assert.deepEqual(openRecipe({ localStorage: { getItem: () => '2', setItem() {} } }), [2]);
  assert.deepEqual(openRecipe({ localStorage: { getItem: () => 'not-a-step', setItem() {} } }), [1]);
  assert.deepEqual(openRecipe({ localStorage: { getItem: () => '99', setItem() {} } }), [2]);
  assert.deepEqual(openRecipe({ localStorage: { getItem() { throw new Error('denied'); }, setItem() {} } }), [1]);
  assert.deepEqual(openRecipe({ localStorage: { getItem: () => '2', setItem() { throw new Error('quota exceeded'); } } }), [2]);
});
