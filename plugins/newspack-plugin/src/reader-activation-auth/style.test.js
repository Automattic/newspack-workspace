/**
 * Pins compiled account drawer rules.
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

const MEDIA = /@media([^{]+)\{((?:[^{}]*\{[^{}]*\})*)\s*\}/g;

const mediaFor = selector =>
	[ ...css.matchAll( MEDIA ) ]
		.filter( ( [ , , body ] ) =>
			[ ...body.matchAll( /([^{}]+)\{[^{}]*\}/g ) ].some( ( [ , selectors ] ) => selectors.split( ',' ).some( s => s.trim() === selector ) )
		)
		.map( ( [ , query ] ) => query.trim() );

describe( 'Account drawer compiled rules', () => {
	it( 'hides the alert icon exactly where the drawer stops being full width', () => {
		const widthQueries = mediaFor(
			'.newspack-reader-account-drawer.newspack-ui__modal-container.newspack-ui__modal-container--drawer .newspack-ui__modal'
		);
		const iconQueries = mediaFor( '.newspack-reader-account-drawer .newspack-reader-account-drawer__alert .newspack-ui__notice > svg' );

		expect( widthQueries ).toHaveLength( 1 );
		expect( iconQueries ).toEqual( widthQueries );
	} );
} );
