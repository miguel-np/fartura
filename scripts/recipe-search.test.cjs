const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

const source = readFileSync(join(__dirname, '../public/js/recipe-search.js'), 'utf8');

function element(tagName = '') {
  const attributes = new Map();
  const handlers = new Map();
  const node = {
    hidden: true, dataset: {}, children: [], value: '', id: 'query',
    tagName, clicked: false, attributes,
    get textContent() { return node.children.map(child => typeof child === 'string' ? child : child.textContent).join(''); },
    set textContent(value) { node.children = [String(value)]; },
    get href() { return attributes.get('href'); },
    set href(value) { attributes.set('href', new URL(value, 'https://example.test/').href); },
    setAttribute: (name, value) => attributes.set(name, value),
    removeAttribute: (name) => attributes.delete(name),
    addEventListener: (name, callback) => handlers.set(name, callback),
    emit: (name, event = {}) => handlers.get(name)?.(event),
    replaceChildren: () => { node.children = []; },
    appendChild: (child) => { node.children.push(child); },
    append: (...children) => { node.children.push(...children); },
    querySelectorAll: () => node.children,
    classList: { toggle() {} },
    scrollIntoView() {},
    click: () => { node.clicked = true; },
  };
  return node;
}

function deferred() {
  let resolve;
  let reject;
  const promise = new Promise((res, rej) => { resolve = res; reject = rej; });
  return { promise, resolve, reject };
}

function searchFixture(locale = 'es') {
  const input = element();
  const listbox = element();
  const status = element();
  const form = element();
  form.dataset = { recipeUrlTemplate: '/recetas/__SLUG__', autocompleteUrl: '/autocomplete' };
  const controls = { 'input[type="search"]': input, '[role="listbox"]': listbox, '[data-search-status]': status };
  form.querySelector = (selector) => controls[selector];
  form.contains = (target) => target === input;
  form.action = 'https://example.test/buscar';
  input.form = form;
  input.closest = () => form;
  const document = element();
  document.body = { dataset: {}, prepend() {} };
  document.documentElement = { lang: locale };
  document.querySelectorAll = () => [form];
  document.createElement = element;
  const timers = new Map();
  let nextTimer = 0;
  const window = {
    location: { href: 'https://example.test/buscar' },
    setTimeout: (callback) => { timers.set(++nextTimer, callback); return nextTimer; },
    clearTimeout: (id) => timers.delete(id),
    addEventListener() {},
  };
  const requests = [];
  const fetch = (url, options) => {
    const response = deferred();
    const body = deferred();
    requests.push({ query: url.searchParams.get('q'), signal: options.signal, response, body });
    return response.promise;
  };
  runInNewContext(source, { document, window, navigator: { onLine: true }, fetch, URL, AbortController });
  const type = (value) => { input.value = value; input.emit('input'); };
  const key = (key) => input.emit('keydown', { key, preventDefault() {} });
  const outside = () => document.emit('click', { target: {} });
  const flush = async () => {
    const tasks = [...timers.values()];
    timers.clear();
    return tasks.map((callback) => callback());
  };
  return { input, listbox, status, form, type, key, outside, flush, requests };
}

async function succeed(request, title) {
  request.response.resolve({ ok: true, json: () => request.body.promise });
  request.body.resolve({ results: [{ slug: title, title }] });
  await new Promise(setImmediate);
}

function assertClosed(fixture) {
  assert.equal(fixture.listbox.hidden, true);
  assert.equal(fixture.status.hidden, true);
  assert.equal(fixture.input.attributes.get('aria-expanded'), 'false');
  assert.equal(fixture.input.attributes.get('aria-busy'), 'false');
  assert.equal(fixture.input.attributes.has('aria-activedescendant'), false);
  assert.equal(fixture.listbox.children.length, 0);
}

test('Escape cancels a debounced query before any request is sent', async () => {
  const fixture = searchFixture();
  fixture.type('pa');
  fixture.key('Escape');
  await fixture.flush();
  assert.equal(fixture.requests.length, 0);
  assertClosed(fixture);
});

test('dismissal cancels an active request and late response cannot reopen suggestions', async () => {
  for (const dismiss of [
    (f) => f.key('Escape'),
    (f) => f.outside(),
    (f) => f.form.emit('submit'),
  ]) {
    const fixture = searchFixture();
    fixture.type('pa');
    const pending = await fixture.flush();
    const request = fixture.requests[0];
    dismiss(fixture);
    await succeed(request, 'Pasta');
    await Promise.all(pending);
    assert.equal(request.signal.aborted, true);
    assertClosed(fixture);
  }
});

test('changing the query removes stale selectable options immediately', async () => {
  const fixture = searchFixture();
  fixture.type('pa');
  const pending = await fixture.flush();
  await succeed(fixture.requests[0], 'Pasta');
  await Promise.all(pending);
  fixture.key('ArrowDown');
  const oldOption = fixture.listbox.children[0];
  assert.ok(oldOption);
  fixture.type('to');
  fixture.key('Enter');
  assert.equal(oldOption.clicked, false);
  assertClosed(fixture);
});

test('a replaced request cannot overwrite the latest result or its error state', async () => {
  const fixture = searchFixture();
  fixture.type('pa');
  const oldPending = await fixture.flush();
  fixture.type('to');
  const freshPending = await fixture.flush();
  await succeed(fixture.requests[1], 'Tortilla');
  await Promise.all(freshPending);
  fixture.requests[0].response.reject(new Error('late failure'));
  await Promise.all(oldPending);
  assert.equal(fixture.requests[0].signal.aborted, true);
  assert.equal(fixture.listbox.hidden, false);
  assert.equal(fixture.listbox.children[0].textContent, 'Tortilla');
  assert.equal(fixture.status.hidden, true);
});

test('a cleared query cannot render an old response during the debounce window', async () => {
  const fixture = searchFixture();
  fixture.type('pa');
  const pending = await fixture.flush();
  fixture.type('');
  await succeed(fixture.requests[0], 'Pasta');
  await Promise.all(pending);
  assert.equal(fixture.requests[0].signal.aborted, true);
  assertClosed(fixture);
});

test('out-of-order successful responses only present the newest query', async () => {
  const fixture = searchFixture();
  fixture.type('pa');
  const oldPending = await fixture.flush();
  fixture.type('to');
  const freshPending = await fixture.flush();
  await succeed(fixture.requests[1], 'Tortilla');
  await Promise.all(freshPending);
  await succeed(fixture.requests[0], 'Pasta');
  await Promise.all(oldPending);
  assert.equal(fixture.listbox.children[0].textContent, 'Tortilla');
});

test('the current request still exposes loading and network errors', async () => {
  const fixture = searchFixture();
  fixture.type('pa');
  const pending = await fixture.flush();
  assert.equal(fixture.input.attributes.get('aria-busy'), 'true');
  assert.equal(fixture.status.hidden, false);
  fixture.requests[0].response.reject(new Error('current failure'));
  await Promise.all(pending);
  assert.equal(fixture.input.attributes.get('aria-busy'), 'false');
  assert.equal(fixture.listbox.hidden, true);
  assert.equal(fixture.status.hidden, false);
  assert.match(fixture.status.textContent, /No se pudieron cargar/);
});

test('a hidden listbox remains collapsed while loading, empty, or failed', async () => {
  const fixture = searchFixture();
  fixture.type('pa');
  const pending = await fixture.flush();
  assert.equal(fixture.input.attributes.get('aria-expanded'), 'false');
  fixture.requests[0].response.resolve({ ok: true, json: () => fixture.requests[0].body.promise });
  fixture.requests[0].body.resolve({ results: [] });
  await Promise.all(pending);
  assert.equal(fixture.input.attributes.get('aria-expanded'), 'false');
  assert.equal(fixture.listbox.hidden, true);
  assert.equal(fixture.status.hidden, false);
  fixture.type('to');
  const failure = await fixture.flush();
  fixture.requests[1].response.reject(new Error('current failure'));
  await Promise.all(failure);
  assert.equal(fixture.input.attributes.get('aria-expanded'), 'false');
  assert.equal(fixture.status.hidden, false);
});

test('suggestions preserve search context, rank prefixes and highlight as text', async () => {
  const fixture = searchFixture();
  fixture.type('pa');
  const pending = await fixture.flush();
  fixture.requests[0].response.resolve({ ok: true, json: () => fixture.requests[0].body.promise });
  fixture.requests[0].body.resolve({ results: [
    { slug: 'sopa', title: 'Sopa' },
    { slug: 'pa-<slug>', title: 'Pasta <b>' },
  ] });
  await Promise.all(pending);
  assert.equal(fixture.listbox.children[0].textContent, 'Pasta <b>');
  const suggestion = fixture.listbox.children[0];
  assert.equal(suggestion.attributes.get('aria-label'), 'Pasta <b>');
  assert.equal(new URL(suggestion.href).pathname, '/recetas/pa-%3Cslug%3E');
  assert.equal(new URL(suggestion.href).searchParams.get('from'), '/buscar?q=pa');
  assert.equal(suggestion.children.find(child => child.tagName === 'mark').textContent, 'Pa');
  assert.equal(fixture.listbox.children[1].textContent, 'Sopa');
  fixture.form.emit('focusout', { relatedTarget: {} });
  assertClosed(fixture);
});

test('suggestions preserve the matched content locale without changing interface analytics or return context', async () => {
  for (const [locale, resultLocale] of [['es', 'gl'], ['gl', 'es'], ['es', 'es'], ['gl', 'gl'], ['es', 'zz'], ['es', undefined]]) {
    const fixture = searchFixture(locale);
    fixture.type('caldo');
    const pending = await fixture.flush();
    fixture.requests[0].response.resolve({ok: true, json: () => fixture.requests[0].body.promise});
    fixture.requests[0].body.resolve({results: [
      {slug: 'caldo', title: 'Caldo de proba', locale: resultLocale, recipe_id: 'recipe-id'},
    ]});
    await Promise.all(pending);
    const suggestion = fixture.listbox.children[0];
    const url = new URL(suggestion.href);
    const expected = ['es', 'gl'].includes(resultLocale) && resultLocale !== locale ? resultLocale : null;
    assert.equal(url.searchParams.get('content_locale'), expected);
    assert.equal(url.searchParams.get('from'), '/buscar?q=caldo');
    assert.equal(suggestion.dataset.analyticsLocale, locale);
    assert.equal(suggestion.dataset.analyticsRecipeId, 'recipe-id');
    assert.equal(suggestion.dataset.analyticsRank, '1');
  }
});
