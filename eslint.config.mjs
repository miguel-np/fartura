import js from '@eslint/js';
import globals from 'globals';

export default [
  { ignores: ['vendor/**', 'assets/vendor/**', 'var/**', 'node_modules/**', 'public/assets/**', 'playwright-report/**', 'test-results/**'] },
  js.configs.recommended,
  {
    files: ['assets/**/*.js', 'public/js/**/*.js'],
    languageOptions: { globals: globals.browser },
  },
  {
    files: ['scripts/**/*.{js,cjs}', 'tests/E2E/**/*.js', 'playwright.config.js'],
    languageOptions: {
      sourceType: 'commonjs',
      globals: { ...globals.node, ...globals.browser },
    },
  },
  {
    files: ['eslint.config.mjs'],
    languageOptions: { globals: globals.node },
  },
  {
    rules: {
      'eqeqeq': ['error', 'always'],
      'no-var': 'error',
      'prefer-const': 'error',
      'complexity': ['error', 24],
      'max-depth': ['error', 4],
      'max-lines-per-function': ['error', { max: 120, skipBlankLines: true, skipComments: true }],
      'no-unused-vars': ['error', { caughtErrors: 'none', argsIgnorePattern: '^_' }],
    },
  },
  {
    files: ['tests/E2E/**/*.js'],
    rules: { 'max-lines-per-function': ['error', { max: 200, skipBlankLines: true, skipComments: true }] },
  },
];
