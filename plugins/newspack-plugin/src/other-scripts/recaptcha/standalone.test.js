/**
 * The reCAPTCHA client must start on any page that protects a form, whatever else the page loads.
 * Built into the shared `commons` chunk, its bundle waits for `commons.js` before it runs, and on a
 * page without that file the client never starts and every submission is refused.
 */
const [ webpackConfig ] = require( '../../../webpack.config' );

describe( 'reCAPTCHA client build', () => {
	it( 'keeps the client entry out of the shared commons chunk', () => {
		const clientEntry = 'other-scripts/recaptcha';
		const commonsChunks = webpackConfig.optimization.splitChunks.cacheGroups.commons.chunks;

		// The exclusion matches by entry name, so a renamed entry would slip back into commons.
		expect( webpackConfig.entry ).toHaveProperty( [ clientEntry ] );
		expect( commonsChunks( { name: clientEntry, canBeInitial: () => true } ) ).toBe( false );
	} );
} );
