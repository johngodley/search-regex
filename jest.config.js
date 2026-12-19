module.exports = {
	preset: '@wordpress/jest-preset-default',
	reporters: [ 'default', 'github-actions' ],
	testMatch: [ '<rootDir>/src/**/__tests__/**/*.[jt]s?(x)', '<rootDir>/src/**/*.test.[jt]s?(x)' ],
	transform: {
		'\\.[jt]sx?$': [ 'babel-jest', { presets: [ '@wordpress/babel-preset-default' ] } ],
	},
	moduleNameMapper: {
		'^@wp-plugin-lib$': '<rootDir>/src/wp-plugin-lib',
		'^@wp-plugin-components$': '<rootDir>/src/wp-plugin-components',
	},
};
