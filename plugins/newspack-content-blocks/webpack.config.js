/**
 **** WARNING: No ES6 modules here. Not transpiled! ****
 */
/* eslint-disable @typescript-eslint/no-var-requires */

const path = require( 'path' );
const getBaseWebpackConfig = require( 'newspack-scripts/config/getWebpackConfig' );

const srcDir = path.join( __dirname, 'src' );

const webpackConfig = getBaseWebpackConfig( {
	entry: {
		// Block category setup and every block's editor script in one bundle.
		editor: [
			path.join( srcDir, 'setup', 'editor' ),
			path.join( srcDir, 'blocks', 'homepage-articles', 'editor' ),
			path.join( srcDir, 'blocks', 'carousel', 'editor' ),
			path.join( srcDir, 'blocks', 'content-loop', 'editor' ),
			path.join( srcDir, 'blocks', 'content-loop-item', 'editor' ),
			path.join( srcDir, 'blocks', 'content-loop-load-more', 'editor' ),
			path.join( srcDir, 'blocks', 'content-loop-sponsor', 'editor' ),
			path.join( srcDir, 'blocks', 'content-loop-category', 'editor' ),
			path.join( srcDir, 'blocks', 'content-loop-tag-labels', 'editor' ),
			path.join( srcDir, 'blocks', 'content-loop-sponsor-byline', 'editor' ),
		],
		'homepage-articles/view': path.join( srcDir, 'blocks', 'homepage-articles', 'view' ),
		'carousel/view': path.join( srcDir, 'blocks', 'carousel', 'view' ),
		'content-loop/view': path.join( srcDir, 'blocks', 'content-loop', 'view' ),
	},
} );

// Add rule to handle JSX files from newspack-icons.
webpackConfig.module.rules.push( {
	test: /\.jsx?$/,
	include: [ path.resolve( __dirname, 'node_modules/newspack-icons' ) ],
	use: {
		loader: 'babel-loader',
		options: {
			presets: [ '@babel/preset-env', [ '@babel/preset-react', { runtime: 'automatic' } ] ],
		},
	},
} );

module.exports = webpackConfig;
