const wordpress = require( '@wordpress/eslint-plugin' );
const tanstackQuery = require( '@tanstack/eslint-plugin-query' );
const globals = require( 'globals' );

module.exports = [
	{
		ignores: [ 'build/**', 'node_modules/**', 'release/**', 'vendor/**', 'webpack.config.js' ],
	},
	...wordpress.configs.recommended,
	{
		languageOptions: {
			globals: {
				...globals.browser,
				...globals.jest,
			},
		},
		rules: {
			'react-hooks/rules-of-hooks': 'error',
			'react-hooks/exhaustive-deps': 'warn',
		},
	},
	{
		files: [ '**/*.ts', '**/*.tsx' ],
		rules: {
			'@typescript-eslint/no-unused-vars': [ 'error', { ignoreRestSiblings: true, caughtErrors: 'none' } ],
		},
	},
	...tanstackQuery.configs[ 'flat/recommended' ],
];
