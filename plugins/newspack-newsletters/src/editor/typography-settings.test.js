/**
 * Internal dependencies
 */
import { hideUnsupportedTypographySettings } from './typography-settings';

describe( 'hideUnsupportedTypographySettings', () => {
	it( 'turns off text shadow', () => {
		expect( hideUnsupportedTypographySettings( true, 'typography.textShadow' ) ).toBe( false );
	} );

	it.each( [ 'custom', 'default', 'theme' ] )( 'empties the %s font families', origin => {
		const fonts = [ { slug: 'inter', name: 'Inter' } ];
		expect( hideUnsupportedTypographySettings( fonts, `typography.fontFamilies.${ origin }` ) ).toEqual( [] );
	} );

	it( 'leaves other settings alone', () => {
		expect( hideUnsupportedTypographySettings( undefined, 'typography.fontSizes.theme' ) ).toBeUndefined();
		expect( hideUnsupportedTypographySettings( true, 'typography.lineHeight' ) ).toBe( true );
	} );
} );
