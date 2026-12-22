/**
 **** WARNING: No ES6 modules here. Not transpiled! ****
 */
/* eslint-disable import/no-nodejs-modules, @typescript-eslint/no-var-requires */

/**
 * External dependencies
 */
const fs = require( 'fs' );
const DependencyExtractionWebpackPlugin = require( '@wordpress/dependency-extraction-webpack-plugin' );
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

const webpackConfig = getBaseWebpackConfig( {
	entry: { editor, 'template-picker': templatePicker, ...blocks, style },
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

/**
 * Map a package to the global its WordPress script sets. A script module can't import
 * those scripts, so WordPress builds its own editor modules against the globals too.
 */
const getWordPressGlobal = request => {
	if ( request.startsWith( '@wordpress/' ) ) {
		return [ 'wp', request.replace( '@wordpress/', '' ).replace( /-([a-z])/g, ( _, letter ) => letter.toUpperCase() ) ];
	}
	return /^react\/jsx-(dev-)?runtime$/.test( request ) ? 'ReactJSXRuntime' : undefined;
};

const scriptModulesConfig = {
	...getBaseWebpackConfig( {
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
		externalsType: 'window',
		externals: ( { request }, callback ) => callback( null, getWordPressGlobal( request ) ),
	} ),
	// Only for the asset file with the version. The plugin's defaults reject WordPress scripts in a module.
	plugins: [ new DependencyExtractionWebpackPlugin( { useDefaults: false } ) ],
};

module.exports = [ webpackConfig, scriptModulesConfig ];
