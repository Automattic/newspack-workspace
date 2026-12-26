/**
 * Pins compiled Newspack UI rules that must keep reading the adapter's tokens.
 */

const path = require( 'path' );
const { execFileSync } = require( 'child_process' );

const COMPILE_SCRIPT = `
	const sass = require( 'sass' );
	const [ entry, loadPath ] = process.argv.slice( 1 );
	process.stdout.write(
		sass.compile( entry, { loadPaths: [ loadPath ], style: 'expanded', quietDeps: true, logger: sass.Logger.silent } ).css
	);
`;

const css = execFileSync(
	process.execPath,
	[ '-e', COMPILE_SCRIPT, path.resolve( __dirname, 'style.scss' ), path.resolve( __dirname, '../../node_modules' ) ],
	{ cwd: path.resolve( __dirname, '../..' ), encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }
).replace( /\/\*[\s\S]*?\*\//g, '' );

const FORCED_COLORS = /@media\s*\(forced-colors:\s*active\)\s*\{((?:[^{}]*\{[^{}]*\})*)\s*\}/g;
const forcedColorsCss = [ ...css.matchAll( FORCED_COLORS ) ].map( match => match[ 1 ] ).join( '\n' );
const baseCss = css.replace( FORCED_COLORS, '' );

const rulesFor = ( selector, source = css ) =>
	[ ...source.matchAll( /([^{}]+)\{([^{}]*)\}/g ) ]
		.filter( ( [ , selectors ] ) => selectors.split( ',' ).some( s => s.trim() === selector ) )
		.map( ( [ , , body ] ) => body );

const declarationsOf = ( selector, property, source = css ) =>
	rulesFor( selector, source ).flatMap( body =>
		[ ...body.matchAll( new RegExp( `(?:^|;|\\s)${ property }\\s*:\\s*([^;]+)`, 'g' ) ) ].map( match => match[ 1 ].trim() )
	);

describe( 'Newspack UI compiled rules', () => {
	const HEADING_WEIGHT = 'var(--newspack-ui-heading-font-weight, var(--newspack-ui-font-weight-strong))';

	it( 'modal headings read the theme heading weight', () => {
		[ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ].forEach( tag => {
			const weights = declarationsOf( `.newspack-ui__modal ${ tag }`, 'font-weight' );
			expect( weights.length ).toBeGreaterThan( 0 );
			weights.forEach( weight => expect( weight ).toBe( HEADING_WEIGHT ) );
		} );
	} );

	it( 'a closed dropdown menu takes no space on the page', () => {
		expect( declarationsOf( '.newspack-ui .newspack-ui__dropdown__content', 'display' ) ).toEqual( [ 'none' ] );
		expect( declarationsOf( '.newspack-ui .newspack-ui__dropdown.active .newspack-ui__dropdown__content', 'display' ) ).toEqual( [ 'block' ] );
	} );

	it( 'generic label and checkbox rules leave the switch to its own styles', () => {
		const GENERIC =
			/^\.newspack-ui (\.newspack-ui__input-card )?label(?=$|:)|label[^ ]*:has\(input\[type="?checkbox"?\]\)|^\.newspack-ui input\[type="?checkbox"?\]/;
		const generic = [ ...css.matchAll( /([^{}]+)\{[^{}]*\}/g ) ]
			.flatMap( ( [ , selectors ] ) => selectors.split( /,(?![^()]*\))/ ).map( selector => selector.trim() ) )
			.filter( selector => GENERIC.test( selector ) );
		expect( generic.some( selector => selector.includes( '.newspack-my-account' ) ) ).toBe( true );
		expect( generic.some( selector => selector.includes( '.newspack-ui__input-card label' ) ) ).toBe( true );
		generic.forEach( selector => expect( selector ).toMatch( /:where\(:not\(\.newspack-ui__switch(__input)?\)\)/ ) );
	} );

	it( 'the switch input covers its label, even where a theme forces a checkbox size', () => {
		const input = '.newspack-ui__switch .newspack-ui__switch__input[type=checkbox]';
		expect( declarationsOf( input, 'width' ) ).toEqual( [ '100% !important' ] );
		expect( declarationsOf( input, 'height' ) ).toEqual( [ '100% !important' ] );
	} );

	it( 'modal strong keeps the strong weight', () => {
		expect( declarationsOf( '.newspack-ui__modal strong', 'font-weight' ) ).toEqual( [ 'var(--newspack-ui-font-weight-strong)' ] );
	} );

	it( 'the inline sign-in heading reads the theme heading weight', () => {
		const weights = declarationsOf( '.woocommerce-account .newspack-reader-auth__inline-wrapper h2', 'font-weight' );
		expect( weights.length ).toBeGreaterThan( 0 );
		weights.forEach( weight => expect( weight ).toBe( HEADING_WEIGHT ) );
	} );

	it( 'the Google button overrides no button typography except wrapping', () => {
		const declarations = rulesFor( '.newspack-ui .newspack-ui__button--google-oauth' )
			.flatMap( body => body.split( ';' ) )
			.map( declaration => declaration.trim() )
			.filter( Boolean );
		expect( declarations ).toEqual( [ '--newspack-ui-button-white-space: nowrap' ] );
	} );

	it( 'the Google icon keeps its size when the button label wraps', () => {
		const iconRules = [ ...css.matchAll( /([^{}]+)\{([^{}]*)\}/g ) ]
			.filter( ( [ , selectors ] ) => selectors.trim().endsWith( '.newspack-ui__svg-icon--google' ) )
			.map( ( [ , , body ] ) => body );
		expect( iconRules.join( ';' ) ).toMatch( /flex-shrink:\s*0/ );
	} );

	it( 'helper text, inline errors and badges read the body font', () => {
		[ '.newspack-ui .newspack-ui__helper-text', '.newspack-ui .newspack-ui__inline-error', '.newspack-ui__badge' ].forEach( selector => {
			expect( declarationsOf( selector, 'font-family' ) ).toEqual( [ 'var(--newspack-ui-font-family-body)' ] );
		} );
	} );

	it( 'the link colour rule weighs less than the muted and disabled link modifiers', () => {
		const selectors = [ ...css.matchAll( /([^{}]+)\{([^{}]*)\}/g ) ]
			.filter( ( [ , , body ] ) => /(?:^|[;\s])color:\s*var\(--newspack-ui-color-link, inherit\)/.test( body ) )
			.flatMap( ( [ , rule ] ) => rule.split( ',' ).map( s => s.trim() ) );
		expect( selectors.length ).toBeGreaterThan( 0 );
		selectors.forEach( selector => {
			expect( selector ).toContain( 'a:where(.newspack-ui__link)' );
			expect( selector.replace( /:where\([^)]*\)/g, '' ) ).not.toContain( '.newspack-ui__link' );
		} );
	} );

	it( 'the meter fill reads the override, then the modifier tone, then the text color', () => {
		expect( declarationsOf( '.newspack-ui__meter__fill', 'background', baseCss ) ).toEqual( [
			'var(--newspack-ui-meter-color, var(--newspack-ui-meter-tone, var(--newspack-ui-color-text)))',
		] );
		expect( css.match( /--newspack-ui-meter-color\s*:/ ) ).toBeNull();
		expect( declarationsOf( '.newspack-ui__meter', '--newspack-ui-meter-tone' ) ).toEqual( [] );
	} );

	it( 'each meter modifier sets its tone', () => {
		[
			[ 'primary', 'mark' ],
			[ 'success', 'success' ],
			[ 'warning', 'warning-dot' ],
			[ 'error', 'error' ],
		].forEach( ( [ modifier, token ] ) => {
			expect( declarationsOf( `.newspack-ui__meter--${ modifier }`, '--newspack-ui-meter-tone' ) ).toEqual( [
				`var(--newspack-ui-color-${ token })`,
			] );
		} );
	} );

	it( 'the meter draws in system colors when colors are forced', () => {
		expect( declarationsOf( '.newspack-ui__meter', 'border', forcedColorsCss ) ).toEqual( [ '1px solid CanvasText' ] );
		expect( declarationsOf( '.newspack-ui__meter__fill', 'background', forcedColorsCss ) ).toEqual( [ 'CanvasText' ] );
		expect( declarationsOf( '.newspack-ui__meter__fill', 'forced-color-adjust', forcedColorsCss ) ).toEqual( [ 'none' ] );
	} );
} );
