import { recommendedJavascript } from '@nextcloud/eslint-config'

// A regular expression is a substring match written down; a string says exact: true or exact: false.
const looseGetByText = {
	selector: "CallExpression[callee.property.name='getByText'][arguments.length=1]:not([arguments.0.regex]):not([arguments.0.type='NewExpression'])",
	message: 'getByText(text) matches a substring and, for a toast, finds its screen-reader copy too: pass { exact: true } (or { exact: false } for a substring on purpose).',
}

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
			// ia#160's four flake fixes: a toast also sits in a screen-reader copy that reads «Error: » before it, so a loose
			// text match finds two elements (ia#203), and an actions menu clicked before it settles loses the click
			// (ia#196, ia#200).
			'no-restricted-syntax': ['error', looseGetByText, {
				selector: "CallExpression[callee.property.name='getByRole'][arguments.0.value='menuitem']",
				message: 'Open an actions menu through act() or menuItems() of tests/browser/escriba.js, which wait for the menu.',
			}],
		},
	},
	{
		// The helpers that every other spec's menu step goes through.
		files: ['tests/browser/escriba.js'],
		// Only the menu click is allowed there: a loose getByText still fails.
		rules: { 'no-restricted-syntax': ['error', looseGetByText] },
	},
]
