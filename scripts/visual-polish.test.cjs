const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

const source = readFileSync(join(__dirname, '../public/js/visual-polish.js'), 'utf8');

test('motion fallback reveals content if IntersectionObserver exists but is undefined', () => {
  const classes = new Set();
  const add = (...values) => values.forEach((value) => classes.add(value));
  const element = { classList: { add } };
  const document = {
    documentElement: { classList: { add() {} } },
    querySelector: () => null,
    querySelectorAll: (selector) => selector === '.recipe-card__media img' ? [] : [element],
  };
  const window = { matchMedia: () => ({ matches: false }), IntersectionObserver: undefined };
  runInNewContext(source, { window, document, IntersectionObserver: undefined });
  assert(classes.has('reveal-on-scroll'));
  assert(classes.has('is-visible'));
});
