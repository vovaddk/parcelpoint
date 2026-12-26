import js from '@eslint/js';
import globals from 'globals';

export default [
	{ ignores: [ '.cache/', 'vendor/', 'node_modules/', 'playwright-report/', 'test-results/' ] },
	js.configs.recommended,
	{
		rules: {
			eqeqeq: 'error',
			'no-var': 'error',
			'prefer-const': 'error',
		},
	},
	{
		files: [ 'assets/**/*.js' ],
		languageOptions: { sourceType: 'script', globals: { ...globals.browser, jQuery: 'readonly' } },
	},
	{
		// Callbacks of page.evaluate() run in the browser.
		files: [ '*.js', 'mock/**/*.mjs', 'scripts/**/*.mjs', 'tests/**/*.js' ],
		languageOptions: { sourceType: 'module', globals: { ...globals.node, ...globals.browser } },
	},
];
