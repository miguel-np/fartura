'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '..');
const stylesheetPaths = [
  'design-system.css',
  'app.css',
  'premium.css',
  'backoffice.css',
  'responsive.css',
  'auth.css',
];
const componentContracts = [
  'recipe-card',
  'page-header',
  'section-header',
  'form-card',
  'empty-state',
  'table-wrapper',
  'pagination',
];

const stylesheetContents = new Map(
  stylesheetPaths.map((file) => [
    file,
    fs.readFileSync(path.join(root, 'public', 'styles', file), 'utf8'),
  ]),
);
const baseTemplate = fs.readFileSync(path.join(root, 'templates', 'base.html.twig'), 'utf8');
const actualOrder = [...baseTemplate.matchAll(/<link\s+rel="stylesheet"\s+href="([^"]+)"/g)]
  .map((match) => match[1]);
const expectedOrder = stylesheetPaths.map((file) => `/styles/${file}`);

assert.deepEqual(
  actualOrder,
  expectedOrder,
  'Stylesheets in base.html.twig must keep the documented design-system → legacy → premium → backoffice → responsive → auth order.',
);

const definitions = new Set();
const references = new Map();
for (const [file, content] of stylesheetContents) {
  for (const match of content.matchAll(/(--[a-zA-Z0-9_-]+)\s*:/g)) {
    definitions.add(match[1]);
  }
  for (const match of content.matchAll(/var\(\s*(--[a-zA-Z0-9_-]+)/g)) {
    if (!references.has(match[1])) references.set(match[1], new Set());
    references.get(match[1]).add(file);
  }
}

const unresolved = [...references.entries()]
  .filter(([token]) => !definitions.has(token))
  .map(([token, files]) => ({ token, files: [...files] }));
assert.deepEqual(unresolved, [], 'Every CSS custom property reference must resolve in the application stylesheets.');

for (const component of componentContracts) {
  const selector = `.${component}`;
  assert(
    [...stylesheetContents.values()].some((content) => content.includes(selector)),
    `Missing CSS contract for ${selector}; add a token-driven rule or update the contract deliberately.`,
  );
}

process.stdout.write(
  `CSS contracts OK: ${stylesheetPaths.length} stylesheets, ${definitions.size} custom properties, ${componentContracts.length} component contracts.\n`,
);
