/**
 **** WARNING: No ES6 modules here. Not transpiled! ****
 */
/* eslint-disable import/no-nodejs-modules, @typescript-eslint/no-var-requires */

/**
 * External dependencies
 */
const fs = require( 'fs' );
const getBaseWebpackConfig = require( 'newspack-scripts/config/getWebpackConfig' );
const path = require( 'path' );
const { exec } = require( 'child_process' );

/**
 * Internal variables
 */
const blocks = fs.readdirSync( path.join( __dirname, 'includes', 'blocks' ) ).reduce( ( acc, asset ) => {
	if ( fs.lstatSync( path.join( __dirname, 'includes', 'blocks', asset ) ).isDirectory() ) {
		fs.readdirSync( path.join( __dirname, 'includes', 'blocks', asset ) )
			.filter( file => /\.(j|t)sx?$/.test( file ) )
			.forEach( file => {
				const name = file.replace( /\.[^/.]+$/, '' );
				acc[ `${ asset }-${ name }` ] = path.join( __dirname, 'includes', 'blocks', asset, file );
			} );
	}
	return acc;
}, {} );

const editor = path.join( __dirname, 'src', 'js', 'editor' );
const templatePicker = path.join( __dirname, 'src', 'js', 'template-picker' );

const style = [ path.join( __dirname, 'src', 'scss' ) ];
const woocommerce = path.join( __dirname, 'src', 'scss', 'woocommerce' );
const woocommerceParts = {
	'woocommerce-shop': path.join( woocommerce, 'shop' ),
	'woocommerce-checkout': path.join( woocommerce, 'checkout' ),
};

const webpackConfig = getBaseWebpackConfig( {
	entry: { editor, 'template-picker': templatePicker, ...blocks, style, woocommerce, ...woocommerceParts },
	output: {
		path: path.join( __dirname, 'dist' ),
	},
} );

// Copy built CSS files to the root of the theme. See: https://stackoverflow.com/questions/30312715/run-command-after-webpack-build
webpackConfig.plugins.push( {
	apply: compiler => {
		compiler.hooks.afterEmit.tap( 'AfterEmitPlugin', () => {
			exec( 'cp ./dist/*.css ./', ( err, stdout, stderr ) => {
				if ( err ) {
					process.stderr.write( err );
				}
				if ( stdout ) {
					process.stdout.write( stdout );
				}
				if ( stderr ) {
					process.stderr.write( stderr );
				}
			} );
		} );
	},
} );

const scriptModulesConfig = getBaseWebpackConfig( {
	entry: {
		'subtitle-block-entity-actions': path.join( __dirname, 'includes', 'blocks', 'subtitle-block', 'script-modules', 'entity-actions' ),
	},
	experiments: { outputModule: true },
	output: {
		path: path.join( __dirname, 'dist' ),
		filename: '[name].js',
		module: true,
		chunkFormat: 'module',
		library: { type: 'module' },
	},
} );

/**
 * A script module can't import WordPress scripts, so the shared plugin rejects them in
 * one. Read them from the globals they set, as WordPress does in its own editor modules.
 * The shared plugin still decides which packages have a global and which are bundled.
 */
const dependencyExtraction = scriptModulesConfig.plugins.find( plugin => plugin.constructor.name === 'DependencyExtractionWebpackPlugin' );
scriptModulesConfig.externalsType = 'window';
scriptModulesConfig.externals = ( data, callback ) => dependencyExtraction.externalizeWpDeps( data, callback );
// Only writes the asset file with the version.
scriptModulesConfig.plugins = [ new dependencyExtraction.constructor( { useDefaults: false } ) ];

module.exports = [ webpackConfig, scriptModulesConfig ];
