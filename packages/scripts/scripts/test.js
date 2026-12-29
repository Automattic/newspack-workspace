'use strict';

process.env.BABEL_ENV = 'test';
process.env.NODE_ENV = 'test';

const path = require( 'path' );

const spawn = require( 'cross-spawn' );
const modules = require( './utils/modules' );
const utils = require( './utils/index.js' );
const wpScripts = require.resolve( '@wordpress/scripts/bin/wp-scripts' );

utils.log( 'Starting tests…' );

const JEST_CONFIG = {
	rootDir: modules.rootDirectory,
	setupFilesAfterEnv: [ path.resolve( __dirname, 'utils/jestSetup.js' ) ],
	// TypeScript test files count too — the transform below already handles them,
	// and matching only .js/.jsx silently collects nothing from a .ts test.
	testMatch: [ '<rootDir>/**/*test.[jt]s?(x)' ],
	// Skip compiled copies (packages compile src into dist/ and shared/) and
	// PHP vendor trees; <rootDir> anchors keep plugin src/shared/ tests running.
	testPathIgnorePatterns: [ '/node_modules/', '<rootDir>/dist/', '<rootDir>/shared/', '/vendor/' ],
	transform: {
		'^.+\\.(m?j|t)sx?$': path.resolve( __dirname, 'utils/babelJestTransformer.js' ),
	},
	transformIgnorePatterns: [
		// Ignore all node_modules except for newspack-scripts, @wordpress/* packages, and
		// some transitive dependencies which distribute ES6 modules.
		//
		// The optional `.pnpm/<name>@<ver>/node_modules/` segment makes the allowlist
		// match under pnpm's nested store too: those packages resolve to a real path
		// like `node_modules/.pnpm/@wordpress+components@30.9.0_.../node_modules/@wordpress/components/...`,
		// where the leading `.pnpm/` segment would otherwise short-circuit the match
		// and leave the ES module source un-transformed (jest "unexpected token").
		'/node_modules/(?!(\\.pnpm/[^/]+/node_modules/)?(newspack-scripts|newspack-motion|@wordpress|is-plain-obj|memize|uuid)/)',
	],
	moduleNameMapper: {
		'\\.(scss|css)$': path.resolve( __dirname, 'utils/babelJestTransformer.js' ),
	},
	modulePaths: [ path.resolve( modules.rootDirectory, 'node_modules' ), path.resolve( __dirname, '../node_modules' ) ],
	testEnvironment: 'jsdom',
	collectCoverageFrom: [ '**/*.{js,jsx,ts,tsx}', '!**/*.d.ts', '!**/node_modules/**', '!**/dist/**', '!**/vendor/**' ],
};

// The script name comes first: wp-scripts hands anything before it to Node, not Jest.
const args = [ 'test-unit-js', '--config', JSON.stringify( JEST_CONFIG ), ...process.argv.slice( 2 ) ];

const result = spawn.sync( wpScripts, args, {
	cwd: modules.rootDirectory,
	stdio: 'inherit',
	env: { ...process.env, NODE_ENV: 'development' },
} );

process.exit( result.status );
