/**
 **** WARNING: No ES6 modules here. Not transpiled! ****
 */
/* eslint-disable import/no-nodejs-modules */
/* eslint-disable @typescript-eslint/no-var-requires */

/**
 * External dependencies
 */
const getBaseWebpackConfig = require( 'newspack-scripts/config/getWebpackConfig' );
const { resolveSourceFile } = require( 'newspack-scripts/config/resolveSource' );
const path = require( 'path' );
const webpack = require( 'webpack' );

/**
 * Internal variables
 */

const entry = {
	editor: path.join( __dirname, 'src', 'editor' ),
	admin: path.join( __dirname, 'src', 'admin' ),
	'admin-shell': path.join( __dirname, 'src', 'admin-shell' ),
	'wizard-bridge': path.join( __dirname, 'src', 'wizard-bridge' ),
	adsEditor: path.join( __dirname, 'src', 'ads', 'editor' ),
	newsletterAdsEditor: path.join( __dirname, 'src', 'ads', 'newsletter-editor' ),
	branding: path.join( __dirname, 'src', 'branding' ),
	quickEdit: path.join( __dirname, 'src', 'quick-edit' ),
	editorBlocks: path.join( __dirname, 'src', 'editor', 'blocks' ),
	legacyBlockStyles: path.join( __dirname, 'src', 'editor', 'legacy-block-styles' ),
	newsletterEditor: path.join( __dirname, 'src', 'newsletter-editor' ),
	blocks: path.join( __dirname, 'src', 'blocks' ),
	subscribeBlock: resolveSourceFile( path.join( __dirname, 'src', 'blocks', 'subscribe', 'view' ) ),
	subscriptions: path.join( __dirname, 'src', 'subscriptions' ),
	'manage-lists': path.join( __dirname, 'src', 'manage-lists' ),
};

const webpackConfig = getBaseWebpackConfig( {
	entry,
} );

// `newspack-icons` ships raw TSX in `node_modules/newspack-icons/src/`. The
// default babel-loader rule from `@wordpress/scripts` (test `/\.m?(j|t)sx?$/`,
// presets including `@babel/preset-typescript`) excludes node_modules, so the
// package fails to parse. Carve out an exception. Detect the rule by
// presence of `babel-loader` in `rule.use` rather than matching `rule.test`
// verbatim — keeps working if upstream tweaks the test regex. Path separator
// uses `[\\/]` so the exclude works on Windows too.
webpackConfig.module.rules = webpackConfig.module.rules.map( rule => {
	const usesBabel =
		Array.isArray( rule.use ) &&
		rule.use.some(
			loader =>
				( typeof loader === 'string' && loader.includes( 'babel-loader' ) ) ||
				( loader && typeof loader === 'object' && typeof loader.loader === 'string' && loader.loader.includes( 'babel-loader' ) )
		);
	if ( usesBabel && rule.exclude ) {
		return { ...rule, exclude: /node_modules[\\/](?!newspack-icons[\\/])/ };
	}
	return rule;
} );

// `newspack-components`' barrel re-exports `Wizard` from a module whose top-level
// `registerStore('newspack/wizards')` collides with newspack-plugin's wizards bundle in
// bundled mode. Newsletters doesn't use Wizard — stub the module so the side effect drops.
webpackConfig.plugins = webpackConfig.plugins || [];
webpackConfig.plugins.push(
	new webpack.NormalModuleReplacementPlugin(
		/[\\/]newspack-components[\\/]dist[\\/]esm[\\/]wizard[\\/]index\.js$/,
		path.resolve( __dirname, 'webpack-shims/newspack-components-wizard.js' )
	)
);

// `newspack-components`' image-upload imports `Button` through the package barrel, which would pull
// every component and the global design tokens into the small wizard-bridge bundle. Point that one
// import at the Button module alone.
webpackConfig.plugins.push(
	new webpack.NormalModuleReplacementPlugin( /^\.\.\/?$/, resource => {
		if ( resource.context && /(newspack-components|packages[\\/]components)[\\/]dist[\\/]esm[\\/]image-upload$/.test( resource.context ) ) {
			resource.request = path.resolve( __dirname, 'webpack-shims/newspack-components-image-upload-barrel.js' );
		}
	} )
);

module.exports = webpackConfig;
