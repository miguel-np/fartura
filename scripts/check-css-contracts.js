'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '..');
const stylesheetPaths = fs.readdirSync(path.join(root, 'public', 'styles'))
  .filter(file => file.endsWith('.css')).sort();
for (const required of ['design-system', 'app', 'premium', 'backoffice', 'responsive', 'auth', 'personal-space', 'author-profile']) {
  assert(stylesheetPaths.includes(required + '.css'), 'Missing stylesheet: ' + required);
}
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
const expectedOrder = [
  '/styles/design-system.css',
  '/styles/app.css',
  '/styles/premium.css',
  '/styles/responsive.css',
];

assert.deepEqual(
  actualOrder,
  expectedOrder,
  'base.html.twig should load common sheets only; account/admin styles must remain route-scoped.',
);
assert(!actualOrder.includes('/styles/auth.css'), 'auth.css must not be loaded globally.');
assert(!actualOrder.includes('/styles/backoffice.css'), 'backoffice.css must not be loaded globally.');

const pageStylesBlock = baseTemplate.indexOf('{% block page_styles %}');
const responsiveStylesheet = baseTemplate.indexOf('/styles/responsive.css');
assert(
  pageStylesBlock >= 0 && pageStylesBlock < responsiveStylesheet,
  'The page_styles block must appear before responsive.css so shared responsive rules keep precedence.',
);

const authTemplates = [
  'templates/registration/check_email.html.twig',
  'templates/registration/register.html.twig',
  'templates/security/account.html.twig',
  'templates/security/privacy.html.twig',
  'templates/security/2fa_recovery_codes.html.twig',
  'templates/security/2fa_setup.html.twig',
  'templates/security/2fa_verify.html.twig',
  'templates/security/email_verification_request.html.twig',
  'templates/security/email_verified.html.twig',
  'templates/security/login.html.twig',
  'templates/security/password_reset.html.twig',
  'templates/security/password_reset_request.html.twig',
  'templates/security/token_expired.html.twig',
];
for (const templatePath of authTemplates) {
  const content = fs.readFileSync(path.join(root, templatePath), 'utf8');
  assert(
    /{% block head %}[\s\S]*?href="\/styles\/auth\.css"[\s\S]*?{% endblock %}/.test(content),
    `${templatePath} must load auth.css in its head block.`,
  );
}

const adminTemplates = [
  'templates/admin/dashboard.html.twig',
  'templates/admin/report_queue.html.twig',
  'templates/admin/review_queue.html.twig',
];
for (const templatePath of adminTemplates) {
  const content = fs.readFileSync(path.join(root, templatePath), 'utf8');
  assert(
    /{% block page_styles %}[\s\S]*?href="\/styles\/backoffice\.css"[\s\S]*?{% endblock %}/.test(content),
    `${templatePath} must load backoffice.css before responsive.css.`,
  );
}

assert.doesNotMatch(stylesheetContents.get('premium.css'), /--fartura-[\w-]+\s*:/,
  'Define shared Fartura aliases in design-system.css.');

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
