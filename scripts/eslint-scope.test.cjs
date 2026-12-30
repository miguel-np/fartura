const { test } = require('node:test');
const assert = require('node:assert/strict');
const { ESLint } = require('eslint');

test('excludes AssetMapper generated vendor code without excluding first-party source', async () => {
  const eslint = new ESLint();
  assert.equal(await eslint.isPathIgnored('assets/vendor/@hotwired/stimulus/stimulus.index.js'), true);

  for (const filePath of [
    'assets/controllers/dynamic_form_controller.js',
    'public/js/recipe-actions.js',
    'scripts/eslint-scope.test.cjs',
    'tests/E2E/navigation-language.spec.js',
  ]) {
    assert.equal(await eslint.isPathIgnored(filePath), false, filePath);
    const [result] = await eslint.lintText('var value = 1; if (value == 1) { value++; }', { filePath });
    const rules = result.messages.map((message) => message.ruleId);
    assert.ok(rules.includes('no-var'), filePath);
    assert.ok(rules.includes('eqeqeq'), filePath);
  }
});
