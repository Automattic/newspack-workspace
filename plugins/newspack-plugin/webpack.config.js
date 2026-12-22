/**
 **** WARNING: No ES6 modules here. Not transpiled! ****
 */
/* eslint-disable import/no-nodejs-modules */
/* eslint-disable @typescript-eslint/no-var-requires */

/**
 * External dependencies
 */
const fs = require( 'fs' );
const getBaseWebpackConfig = require( 'newspack-scripts/config/getWebpackConfig' );
const path = require( 'path' );
const { findSourceFile, resolveSourceFile } = require( 'newspack-scripts/config/resolveSource' );
const wizardsDir = path.join( __dirname, 'src', 'wizards' );

// Entry sources are declared extensionless; the file on disk may be TS or JS.
const findSource = ( ...segments ) => findSourceFile( path.join( __dirname, ...segments ) );
const resolveSource = ( ...segments ) => resolveSourceFile( path.join( __dirname, ...segments ) );

// Shared modules living under src/wizards that are not wizard app entries.
const NON_WIZARD_DIRS = [ 'errors', 'types' ];

// Get files for wizards scripts.
const wizardsScripts = fs
	.readdirSync( wizardsDir )
	.filter( wizard => ! NON_WIZARD_DIRS.includes( wizard ) && findSource( 'src', 'wizards', wizard, 'index' ) );
const wizardsScriptFiles = {
	'plugins-screen': resolveSource( 'src', 'plugins-screen', 'plugins-screen' ),
};
wizardsScripts.forEach( function ( wizard ) {
	let wizardFileName = wizard;
	if ( wizard === 'advertising' ) {
		// "advertising.js" might be blocked by ad-blocking extensions.
		wizardFileName = 'billboard';
	}
	wizardsScriptFiles[ wizardFileName ] = resolveSource( 'src', 'wizards', wizard, 'index' );
} );

// Entries for the blocks and modal checkout from newspack-blocks, under the names
// newspack-blocks gave them; its PHP enqueues them by those names.
const BUNDLED_BLOCKS = [ 'author-list', 'author-profile', 'checkout-button', 'donate', 'iframe', 'video-playlist' ];
const bundledBlocksEntries = {
	placeholder_blocks: resolveSource( 'src', 'setup', 'placeholder-blocks' ),
	editor: [ resolveSource( 'src', 'setup', 'editor' ), ...BUNDLED_BLOCKS.map( block => resolveSource( 'src', 'blocks', block, 'editor' ) ) ],
	block_styles: resolveSource( 'src', 'block-styles', 'view' ),
	block_styles_classic: resolveSource( 'src', 'block-styles', 'classic' ),
	modal: resolveSource( 'src', 'modal-checkout', 'modal' ),
	modalCheckout: resolveSource( 'src', 'modal-checkout', 'index' ),
	frequencyBased: resolveSource( 'src', 'blocks', 'donate', 'frequency-based', 'index' ),
	tiersBased: resolveSource( 'src', 'blocks', 'donate', 'tiers-based', 'index' ),
};
BUNDLED_BLOCKS.forEach( block => {
	const viewScript = findSource( 'src', 'blocks', block, 'view' );
	if ( viewScript ) {
		bundledBlocksEntries[ `${ block }/view` ] = viewScript;
	}
} );

const entry = {
	'reader-activation': resolveSource( 'src', 'reader-activation', 'index' ),
	'reader-auth': resolveSource( 'src', 'reader-activation-auth', 'index' ),
	'newsletters-signup': resolveSource( 'src', 'reader-activation-newsletters', 'index' ),
	'form-capture': resolveSource( 'src', 'reader-activation-form-capture', 'index' ),
	'form-capture-editor': resolveSource( 'src', 'reader-activation-form-capture', 'editor' ),
	'reader-registration-block': resolveSource( 'src', 'blocks', 'reader-registration', 'view' ),
	'correction-box-block': resolveSource( 'src', 'blocks', 'correction-box', 'index' ),
	'correction-item-block': resolveSource( 'src', 'blocks', 'correction-item', 'index' ),
	'content-gate-countdown-block': resolveSource( 'src', 'blocks', 'content-gate', 'countdown', 'view' ),
	'overlay-menu-block': resolveSource( 'src', 'blocks', 'overlay-menu', 'view' ),
	'overlay-search-block': resolveSource( 'src', 'blocks', 'overlay-search', 'view' ),
	'color-scheme-switch-block': resolveSource( 'src', 'blocks', 'color-scheme-switch', 'view' ),
	'comments-panel-block': resolveSource( 'src', 'blocks', 'comments-panel', 'view' ),
	'content-gate-countdown-box-block': resolveSource( 'src', 'blocks', 'content-gate', 'countdown-box', 'index' ),
	'contribution-meter-block': resolveSource( 'src', 'blocks', 'contribution-meter', 'index' ),
	'my-account': resolveSource( 'src', 'my-account', 'index' ),
	'my-account-v0': resolveSource( 'src', 'my-account', 'v0', 'index' ),
	'my-account-v1': resolveSource( 'src', 'my-account', 'v1', 'index' ),
	'account-frontend': resolveSource( 'src', 'my-account', 'v1', 'frontend' ),
	admin: resolveSource( 'src', 'admin', 'index' ),
	'content-gate': resolveSource( 'src', 'content-gate', 'gate' ),
	'content-gate-metering': resolveSource( 'src', 'content-gate', 'metering' ),
	'indesign-export': resolveSource( 'src', 'indesign-export', 'index' ),

	// Newspack wizard assets.
	...wizardsScriptFiles,
	'handoff-banner-block-editor': resolveSource( 'src', 'wizards', 'handoff-banner', 'block-editor' ),
	blocks: resolveSource( 'src', 'blocks', 'index' ),
	'content-gate-editor': resolveSource( 'src', 'content-gate', 'editor', 'editor' ),
	'content-gate-editor-memberships': resolveSource( 'src', 'content-gate', 'editor', 'memberships' ),
	'content-gate-editor-metering': resolveSource( 'src', 'content-gate', 'editor', 'metering-settings' ),
	'content-gate-block-patterns': resolveSource( 'src', 'content-gate', 'editor', 'block-patterns' ),
	'content-gate-block-visibility': resolveSource( 'src', 'content-gate', 'editor', 'block-visibility' ),
	'content-gate-post-settings': resolveSource( 'src', 'content-gate', 'editor', 'post-settings' ),
	'content-banner': resolveSource( 'src', 'content-gate', 'content-banner' ),
	'content-gifting-editor': resolveSource( 'src', 'content-gate', 'editor', 'gifting-sharing-button' ),
	wizards: resolveSource( 'src', 'wizards', 'index' ),
	'newspack-ui': resolveSource( 'src', 'newspack-ui', 'index' ),
	bylines: resolveSource( 'src', 'bylines', 'index' ),
	'nicename-change': resolveSource( 'src', 'nicename-change', 'index' ),
	'collections-admin': resolveSource( 'src', 'collections', 'admin', 'index' ),
	'collections-frontend': resolveSource( 'src', 'collections', 'frontend', 'index' ),
	'group-subscription-admin': resolveSource( 'src', 'group-subscription', 'admin' ),
	'csv-export': resolveSource( 'src', 'csv-export', 'index' ),
	...bundledBlocksEntries,
};

// Get files for other scripts.
const otherScripts = fs
	.readdirSync( path.join( __dirname, 'src', 'other-scripts' ) )
	.filter( script => findSource( 'src', 'other-scripts', script, 'index' ) );
otherScripts.forEach( function ( script ) {
	entry[ `other-scripts/${ script }` ] = resolveSource( 'src', 'other-scripts', script, 'index' );
} );

const webpackConfig = getBaseWebpackConfig( {
	entry,
} );

webpackConfig.output.chunkFilename = '[name].[contenthash].js';

// Content-hash async CSS chunks too. The line above only governs JS chunks; the
// async CSS chunks emitted by mini-css-extract-plugin (e.g. audience-wizards.css)
// otherwise keep a bare, unversioned name and get served stale by CDNs/proxies
// after a deploy (they're loaded by webpack's runtime, not wp_enqueue_style, so
// they never pick up a ?ver). Hashing matches the JS chunks' cache-busting.
const miniCssExtractPlugin = webpackConfig.plugins.find( plugin => plugin.constructor && plugin.constructor.name === 'MiniCssExtractPlugin' );
if ( miniCssExtractPlugin && miniCssExtractPlugin.options ) {
	miniCssExtractPlugin.options.chunkFilename = '[name].[contenthash].css';
}

// Overwrite default optimisation.
// Entries left out of `commons` carry their own copy of any shared module, so they run on pages that
// don't load `commons.js`. The reCAPTCHA client must: until it starts, its forms can't send a token
// and the server refuses every submission. The CSV export script must too: the wp-admin export screens
// (users, subscriptions) don't load `commons.js`, so a shared module moved there would leave it inert.
webpackConfig.optimization.splitChunks.cacheGroups.commons = {
	name: 'commons',
	// newspack-blocks' PHP doesn't enqueue commons, so keep its entries self-contained.
	chunks: chunk =>
		chunk.canBeInitial() &&
		! Object.hasOwn( bundledBlocksEntries, chunk.name ) &&
		! [ 'overlay-menu-block', 'overlay-search-block', 'color-scheme-switch-block', 'other-scripts/recaptcha', 'csv-export' ].includes(
			chunk.name
		),
	minChunks: 2,
};

// JSX files from newspack-icons, which the bundled blocks import untranspiled.
webpackConfig.module.rules.push( {
	test: /\.jsx?$/,
	include: [ path.dirname( require.resolve( 'newspack-icons/package.json' ) ) ],
	use: {
		loader: 'babel-loader',
		options: {
			presets: [ '@babel/preset-env', [ '@babel/preset-react', { runtime: 'automatic' } ] ],
		},
	},
} );

// Fonts handling.
webpackConfig.module.rules.push( {
	test: /\.(woff|woff2|eot|ttf|otf)$/i,
	type: 'asset/resource',
} );

// The main build cleans dist/, which would take the script modules built alongside it.
webpackConfig.output.clean = { keep: /^(fonts|images|script-modules)\// };

// Script modules cannot share a configuration with classic scripts. They import no
// WordPress package, so they need no externals.
const scriptModulesConfig = getBaseWebpackConfig( {
	entry: { 'script-modules/updated-date-field': resolveSource( 'src', 'script-modules', 'updated-date-field', 'index' ) },
	experiments: { outputModule: true },
	output: {
		path: path.join( __dirname, 'dist' ),
		filename: '[name].js',
		module: true,
		chunkFormat: 'module',
		library: { type: 'module' },
	},
} );
scriptModulesConfig.optimization = { ...scriptModulesConfig.optimization, splitChunks: false };
// Only the asset file with the version is wanted from the plugins.
const dependencyExtraction = scriptModulesConfig.plugins.find( plugin => plugin.constructor.name === 'DependencyExtractionWebpackPlugin' );
scriptModulesConfig.plugins = [ new dependencyExtraction.constructor() ];

module.exports = [ webpackConfig, scriptModulesConfig ];
