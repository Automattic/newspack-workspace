/**
 * Internal dependencies
 */
import {
	canUseDarkPalette,
	getDarkWrapperProps,
	getLightColors,
	getPresetSlug,
	hasLightOnlyText,
	hasLightOnlyTextGradient,
	isDarkSurfacePin,
	isPinned,
	setDarkColor,
	setLightBackground,
	setLightText,
	toCssValue,
	updateDarkColors,
} from './block-colors';

const GROUP = 'core/group';
const GRADIENT = 'linear-gradient(90deg,#000 0%,#fff 100%)';

describe( 'getPresetSlug', () => {
	it.each( [
		[ 'var:preset|color|accent-2', 'color', 'accent-2' ],
		[ 'var(--wp--preset--color--accent-2)', 'color', 'accent-2' ],
		[ 'var:preset|gradient|dusk', 'gradient', 'dusk' ],
		[ 'var:preset|gradient|dusk', 'color', undefined ],
		[ '#ff0000', 'color', undefined ],
		[ undefined, 'color', undefined ],
	] )( 'reads %s as %s', ( value, type, slug ) => {
		expect( getPresetSlug( value, type ) ).toBe( slug );
	} );
} );

describe( 'getLightColors', () => {
	it( 'reads palette and custom colors', () => {
		expect( getLightColors( { textColor: 'contrast', style: { color: { background: '#fff8e1' } } } ) ).toEqual( {
			text: 'var:preset|color|contrast',
			background: '#fff8e1',
			gradient: undefined,
		} );
	} );

	it( 'reads a gradient from each place it can be stored', () => {
		expect( getLightColors( { gradient: 'dusk' } ).gradient ).toBe( 'var:preset|gradient|dusk' );
		expect( getLightColors( { style: { color: { gradient: GRADIENT } } } ).gradient ).toBe( GRADIENT );
		expect( getLightColors( { style: { background: { gradient: GRADIENT } } } ).gradient ).toBe( GRADIENT );
	} );

	it( 'leaves out a gradient clipped to the text', () => {
		expect( getLightColors( { style: { background: { gradient: GRADIENT, backgroundClip: 'text' } } } ).gradient ).toBeUndefined();
	} );
} );

describe( 'updateDarkColors', () => {
	it( 'returns undefined when nothing is left', () => {
		expect( updateDarkColors( { text: '#fff' }, { text: undefined } ) ).toBeUndefined();
		expect( updateDarkColors( undefined, { keepLight: false } ) ).toBeUndefined();
	} );

	it( 'keeps the other colors', () => {
		expect( updateDarkColors( { text: '#fff' }, { background: '#000' } ) ).toEqual( { text: '#fff', background: '#000' } );
	} );
} );

describe( 'isPinned', () => {
	beforeEach( () => {
		window.newspackBlockThemeDarkMode = { lightPalette: { 'base-2': '#f0f0f0' } };
	} );

	afterEach( () => {
		delete window.newspackBlockThemeDarkMode;
	} );

	it.each( [
		[ 'no colors', {}, false ],
		[ 'a palette background already in the markup', { backgroundColor: 'base-2' }, false ],
		[ 'a palette background with the flag', { backgroundColor: 'base-2', newspackDark: { keepLight: true } }, true ],
		[ 'the flag with no background', { newspackDark: { keepLight: true } }, false ],
		[ 'a custom background', { style: { color: { background: '#fff8e1' } } }, true ],
		[ 'a palette reference in the custom slot', { style: { color: { background: 'var:preset|color|base-2' } } }, false ],
		[ 'a color from core default palette', { backgroundColor: 'pale-pink' }, true ],
		[
			'a palette color with a fallback',
			{ style: { color: { background: 'var(--wp--preset--color--base-2, var(--other-theme-light, #f7f7f7))' } } },
			false,
		],
		[
			'a missing palette color that falls back to another',
			{ style: { color: { background: 'var(--wp--preset--color--missing, var(--wp--preset--color--base-2, #f7f7f7))' } } },
			false,
		],
		[
			'a missing palette color with a see-through fallback',
			{ style: { color: { background: 'var(--wp--preset--color--missing, transparent)' } } },
			false,
		],
		[ 'the accent text color', { style: { color: { background: 'var(--wp--preset--color--accent-contrast, #ffffff)' } } }, false ],
		[
			'a core default color with a palette fallback',
			{ style: { color: { background: 'var(--wp--preset--color--pale-pink, var(--wp--preset--color--base-2))' } } },
			true,
		],
		[ 'a missing palette color with a solid fallback', { style: { color: { background: 'var(--wp--preset--color--missing, #f7f7f7)' } } }, true ],
		[ 'a property with a see-through fallback', { style: { color: { background: 'var(--plugin-tint, transparent)' } } }, false ],
		[ 'a property with a solid fallback', { style: { color: { background: 'var(--plugin-fill, #fff3c4)' } } }, true ],
		[ 'a property without a fallback', { style: { color: { background: 'var(--plugin-fill)' } } }, true ],
		[ 'a see-through background', { style: { color: { background: '#00000022' } } }, false ],
		[ 'a see-through rgba background', { style: { color: { background: 'rgba(0, 0, 0, 0.1)' } } }, false ],
		[ 'a mostly opaque rgba background', { style: { color: { background: 'rgb(0 0 0 / 80%)' } } }, true ],
		[ 'a gradient', { style: { background: { gradient: GRADIENT } } }, true ],
		[ 'a text gradient', { style: { background: { gradient: GRADIENT, backgroundClip: 'text' } } }, false ],
		[ 'a background image', { style: { background: { backgroundImage: { url: 'a.jpg' } } } }, true ],
		[ 'a dark background', { style: { color: { background: '#fff8e1' } }, newspackDark: { background: '#222' } }, false ],
		[ 'a dark gradient', { style: { color: { background: '#fff8e1' } }, newspackDark: { gradient: GRADIENT } }, false ],
		[ 'a dark text color only', { style: { color: { background: '#fff8e1' } }, newspackDark: { text: '#eee' } }, true ],
		[ 'a custom text color', { style: { color: { text: '#b00' } } }, false ],
	] )( 'with %s', ( _name, attributes, expected ) => {
		expect( isPinned( GROUP, attributes ) ).toBe( expected );
	} );

	it( 'always pins Cover', () => {
		expect( isPinned( 'core/cover', {} ) ).toBe( true );
	} );
} );

describe( 'isPinned on a footer', () => {
	beforeEach( () => {
		window.newspackBlockThemeDarkMode = { darkSlugs: [ 'contrast', 'accent' ], lightPalette: { contrast: '#1e1e1e' } };
	} );

	afterEach( () => {
		delete window.newspackBlockThemeDarkMode;
	} );

	it.each( [
		[ 'a dark palette color', { className: 'is-footer', backgroundColor: 'contrast' }, true ],
		[
			'a dark palette color with a fallback',
			{ className: 'is-footer', style: { color: { background: 'var(--wp--preset--color--contrast, #111)' } } },
			true,
		],
		[ 'a dark palette reference', { className: 'alignfull is-footer', style: { color: { background: 'var:preset|color|accent' } } }, true ],
		[ 'a light palette color', { className: 'is-footer', backgroundColor: 'base-2' }, false ],
		[ 'a class that only starts the same', { className: 'is-footer-note', backgroundColor: 'contrast' }, false ],
		[ 'no footer class', { backgroundColor: 'contrast' }, false ],
		[ 'a dark background picked', { className: 'is-footer', backgroundColor: 'contrast', newspackDark: { background: '#333' } }, false ],
	] )( 'with %s', ( _name, attributes, expected ) => {
		expect( isPinned( GROUP, attributes ) ).toBe( expected );
	} );

	it( 'offers no dark palette button, since the Dark background is the way out', () => {
		expect( canUseDarkPalette( GROUP, { className: 'is-footer', backgroundColor: 'contrast' } ) ).toBe( false );
	} );
} );

describe( 'canUseDarkPalette', () => {
	it( 'is true only when the flag is what pins the block', () => {
		expect( canUseDarkPalette( GROUP, { backgroundColor: 'base-2', newspackDark: { keepLight: true } } ) ).toBe( true );
		expect( canUseDarkPalette( GROUP, { backgroundColor: 'base-2' } ) ).toBe( false );
		expect( canUseDarkPalette( GROUP, { style: { color: { background: '#fff8e1' } } } ) ).toBe( false );
	} );
} );

describe( 'hasLightOnlyText', () => {
	it( 'is true for a custom text color with no dark one', () => {
		const attributes = { style: { color: { text: '#b00' } } };
		expect( hasLightOnlyText( attributes ) ).toBe( true );
		expect( hasLightOnlyText( { ...attributes, newspackDark: { text: '#fbb' } } ) ).toBe( false );
		expect( hasLightOnlyText( { textColor: 'contrast' } ) ).toBe( false );
	} );
} );

describe( 'hasLightOnlyTextGradient', () => {
	it( 'is true for a text gradient with no dark one', () => {
		const style = { background: { gradient: GRADIENT, backgroundClip: 'text' } };
		expect( hasLightOnlyTextGradient( { style } ) ).toBe( true );
		expect( hasLightOnlyTextGradient( { style, newspackDark: { gradient: GRADIENT } } ) ).toBe( false );
		expect( hasLightOnlyTextGradient( { style: { background: { gradient: GRADIENT } } } ) ).toBe( false );
	} );
} );

describe( 'setLightText', () => {
	it( 'stores a palette color as a slug and clears the custom one', () => {
		expect( setLightText( { style: { color: { text: '#b00' } } }, 'var:preset|color|accent' ) ).toEqual( {
			textColor: 'accent',
			style: undefined,
		} );
	} );

	it( 'stores a custom color in the style and keeps the rest of it', () => {
		expect( setLightText( { textColor: 'accent', style: { spacing: { margin: '1px' } } }, '#b00' ) ).toEqual( {
			textColor: undefined,
			style: { spacing: { margin: '1px' }, color: { text: '#b00' } },
		} );
	} );

	it( 'moves a link color that matches the text', () => {
		const style = { elements: { link: { color: { text: 'var:preset|color|accent' } } } };
		expect( setLightText( { textColor: 'accent', style }, '#b00' ).style.elements.link.color.text ).toBe( '#b00' );
		expect( setLightText( { textColor: 'contrast', style }, '#b00' ).style.elements ).toEqual( style.elements );
	} );
} );

describe( 'setLightBackground', () => {
	it( 'pins a block that gets a palette background', () => {
		expect( setLightBackground( {}, { background: 'var:preset|color|base-2' }, true ) ).toEqual( {
			backgroundColor: 'base-2',
			gradient: undefined,
			style: undefined,
			newspackDark: { keepLight: true },
		} );
	} );

	it( 'does not add the flag to a custom background', () => {
		const next = setLightBackground( { backgroundColor: 'base-2', newspackDark: { keepLight: true } }, { background: '#fff8e1' }, true );
		expect( next.newspackDark ).toBeUndefined();
		expect( next.backgroundColor ).toBeUndefined();
		expect( next.style ).toEqual( { color: { background: '#fff8e1' } } );
	} );

	it( 'does not add the flag when a dark background is set', () => {
		expect(
			setLightBackground( { newspackDark: { background: '#222' } }, { background: 'var:preset|color|base-2' }, true ).newspackDark
		).toEqual( {
			background: '#222',
		} );
	} );

	it( 'drops the flag with the background', () => {
		const next = setLightBackground(
			{ backgroundColor: 'base-2', newspackDark: { keepLight: true, text: '#eee' } },
			{ background: undefined },
			true
		);
		expect( next.newspackDark ).toEqual( { text: '#eee' } );
		expect( next.backgroundColor ).toBeUndefined();
	} );

	it( 'stores gradients where the block supports them', () => {
		expect( setLightBackground( {}, { gradient: GRADIENT }, true ).style ).toEqual( { background: { gradient: GRADIENT } } );
		expect( setLightBackground( {}, { gradient: GRADIENT }, false ).style ).toEqual( { color: { gradient: GRADIENT } } );
		expect( setLightBackground( {}, { gradient: 'var:preset|gradient|dusk' }, false ).gradient ).toBe( 'dusk' );
	} );

	it( 'swaps a color and a gradient on blocks that store both in color', () => {
		expect( setLightBackground( { backgroundColor: 'base-2' }, { gradient: GRADIENT }, false ).backgroundColor ).toBeUndefined();
		expect( setLightBackground( { gradient: 'dusk' }, { background: '#fff8e1' }, false ).gradient ).toBeUndefined();
	} );

	it( 'moves an older gradient and keeps the background class core relies on', () => {
		const next = setLightBackground(
			{ className: 'lead', style: { color: { gradient: GRADIENT } } },
			{ background: 'var:preset|color|base-2' },
			true
		);
		expect( next.style ).toEqual( { background: { gradient: GRADIENT } } );
		expect( next.className ).toBe( 'lead has-background' );
		expect( setLightBackground( { ...next }, { gradient: undefined }, true ).className ).toBe( 'lead' );
	} );

	it( 'leaves a text gradient alone', () => {
		const style = { background: { gradient: GRADIENT, backgroundClip: 'text' } };
		expect( setLightBackground( { style }, { background: '#fff8e1' }, true ).style ).toEqual( { ...style, color: { background: '#fff8e1' } } );
	} );
} );

describe( 'setDarkColor', () => {
	it( 'unpins the block when a dark background is set', () => {
		expect( setDarkColor( { backgroundColor: 'base-2', newspackDark: { keepLight: true } }, 'background', '#222' ) ).toEqual( {
			newspackDark: { background: '#222' },
		} );
	} );

	it( 'pins it again when the last dark background is cleared', () => {
		const attributes = { backgroundColor: 'base-2', newspackDark: { background: '#222', gradient: GRADIENT } };
		const next = setDarkColor( attributes, 'background' );
		expect( next ).toEqual( { newspackDark: { gradient: GRADIENT } } );
		expect( setDarkColor( { ...attributes, ...next }, 'gradient' ) ).toEqual( { newspackDark: { keepLight: true } } );
	} );

	it( 'leaves the flag alone when the text changes', () => {
		expect( setDarkColor( { backgroundColor: 'base-2' }, 'text', '#eee' ) ).toEqual( { newspackDark: { text: '#eee' } } );
		expect( setDarkColor( { backgroundColor: 'base-2', newspackDark: { keepLight: true } }, 'text', '#eee' ) ).toEqual( {
			newspackDark: { keepLight: true, text: '#eee' },
		} );
	} );
} );

describe( 'toCssValue', () => {
	it( 'resolves a palette color to its light value', () => {
		expect( toCssValue( 'var:preset|color|base' ) ).toBe( 'var(--newspack--light--base, var(--wp--preset--color--base))' );
		expect( toCssValue( 'var:preset|gradient|dusk' ) ).toBe( 'var(--wp--preset--gradient--dusk)' );
		expect( toCssValue( '#222' ) ).toBe( '#222' );
	} );
} );

describe( 'getDarkWrapperProps', () => {
	it( 'adds nothing to a block with no colors', () => {
		expect( getDarkWrapperProps( GROUP, {}, true ) ).toEqual( { className: '', style: {} } );
	} );

	it( 'marks a pinned block', () => {
		expect( getDarkWrapperProps( 'core/cover', {}, false ).className ).toBe( 'newspack-keep-light' );
	} );

	describe( 'on a footer', () => {
		beforeEach( () => {
			window.newspackBlockThemeDarkMode = { darkSlugs: [ 'contrast' ] };
		} );

		afterEach( () => {
			delete window.newspackBlockThemeDarkMode;
		} );

		it.each( [
			[ 'a dark palette color', { className: 'is-footer', backgroundColor: 'contrast' }, 'newspack-keep-light newspack-dark-surface' ],
			[ 'a custom color', { className: 'is-footer', style: { color: { background: '#123456' } } }, 'newspack-keep-light' ],
			[
				'a dark color and a gradient',
				{ className: 'is-footer', backgroundColor: 'contrast', style: { background: { gradient: GRADIENT } } },
				'newspack-keep-light',
			],
		] )( 'with %s', ( _name, attributes, className ) => {
			expect( getDarkWrapperProps( GROUP, attributes, true ).className ).toBe( className );
		} );
	} );

	it( 'writes each dark color as a class and a custom property', () => {
		expect( getDarkWrapperProps( GROUP, { newspackDark: { text: 'var:preset|color|base', background: '#222' } }, true ) ).toEqual( {
			className: 'has-newspack-dark-text has-newspack-dark-background',
			style: {
				'--newspack--dark--text': 'var(--newspack--light--base, var(--wp--preset--color--base))',
				'--newspack--dark--background': '#222',
			},
		} );
	} );
} );

describe( 'isDarkSurfacePin', () => {
	beforeEach( () => {
		window.newspackBlockThemeDarkMode = { darkSlugs: [ 'contrast' ] };
	} );

	afterEach( () => {
		delete window.newspackBlockThemeDarkMode;
	} );

	it.each( [
		[ 'a footer on a dark palette color', { className: 'is-footer', backgroundColor: 'contrast' }, true ],
		[
			'a footer on a dark color under a gradient',
			{ className: 'is-footer', backgroundColor: 'contrast', style: { background: { gradient: GRADIENT } } },
			false,
		],
		[ 'a footer on a custom color', { className: 'is-footer', style: { color: { background: '#123456' } } }, false ],
		[ 'a footer with a dark background', { className: 'is-footer', backgroundColor: 'contrast', newspackDark: { background: '#333' } }, false ],
	] )( 'with %s', ( _name, attributes, expected ) => {
		expect( isDarkSurfacePin( GROUP, attributes ) ).toBe( expected );
	} );

	it( 'reads the dark slugs it is given over the ones the page was loaded with', () => {
		const footer = { className: 'is-footer', backgroundColor: 'accent' };
		expect( isDarkSurfacePin( GROUP, footer ) ).toBe( false );
		expect( isDarkSurfacePin( GROUP, footer, [ 'accent' ] ) ).toBe( true );
		expect( isPinned( GROUP, footer, [ 'accent' ] ) ).toBe( true );
		expect( getDarkWrapperProps( GROUP, footer, true, [ 'accent' ] ).className ).toBe( 'newspack-keep-light newspack-dark-surface' );
	} );
} );
