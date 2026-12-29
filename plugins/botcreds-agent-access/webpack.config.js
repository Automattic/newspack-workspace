const path = require( 'path' );
const getBaseWebpackConfig = require( 'newspack-scripts/config/getWebpackConfig' );
const { resolveSourceFile } = require( 'newspack-scripts/config/resolveSource' );

const entry = {
	admin: resolveSourceFile( path.join( __dirname, 'src', 'admin', 'index' ) ),
};

module.exports = getBaseWebpackConfig( { entry } );
