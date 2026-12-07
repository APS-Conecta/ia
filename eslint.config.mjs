import { recommendedJavascript } from '@nextcloud/eslint-config'

// Nextcloud's ESLint config as shipped (rule 13 of «Estándares de código»): its code style, Vue 3, and JavaScript in
// .vue files. The theme check is the shared style check (ci.yml's job style).
export default [
	...recommendedJavascript,
	{
		files: ['src/**/*.{js,vue}'],
		// The preset declares the browser's globals. __webpack_public_path__: main.js points the file picker's lazily
		// loaded code at the app's js/.
		languageOptions: {
			globals: {
				__webpack_public_path__: 'writable',
			},
		},
		rules: {
			// A rule with teeth, named so that no preset change drops it: undeclared identifiers (territorio's "Guardar
			// never submitted the form" lesson).
			'no-undef': 'error',
			// A failed load is logged with console.error: the preset's @nextcloud/logger would be a runtime dependency
			// (rule 14 of «Estándares de código»). Any other console method fails.
			'no-console': ['error', { allow: ['error'] }],
		},
	},
	{
		files: ['tests/browser/**/*.js'],
		rules: {
			// Playwright reads what a fixture needs from its first parameter's pattern: one that needs nothing writes {}.
			'no-empty-pattern': ['error', { allowObjectPatternsAsParameters: true }],
		},
	},
]
