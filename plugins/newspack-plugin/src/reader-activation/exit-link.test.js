import setupExitLink, { STORY_STORAGE_KEY } from './exit-link';

const origin = window.location.origin;
const storyA = `${ origin }/2026/12/a-story/`;
const storyB = `${ origin }/2026/12/another-story/`;

const renderExitLink = () => {
	document.body.innerHTML = `<a class="newspack-my-account__home-link" href="${ origin }/" data-story-label="Continue reading">Go to homepage</a>`;
	return document.querySelector( 'a' );
};

describe( 'My Account exit link', () => {
	let pageshowHandlers;

	const visit = ( path, role, storyUrl ) => {
		window.history.pushState( {}, '', path );
		setupExitLink( role, storyUrl );
		return pageshowHandlers[ pageshowHandlers.length - 1 ];
	};

	beforeEach( () => {
		window.sessionStorage.clear();
		document.body.innerHTML = '';
		pageshowHandlers = [];
		jest.spyOn( window, 'addEventListener' ).mockImplementation( ( type, handler ) => {
			if ( 'pageshow' === type ) {
				pageshowHandlers.push( handler );
			}
		} );
	} );

	afterEach( () => {
		jest.restoreAllMocks();
	} );

	it( 'returns the reader to the story they opened My Account from', () => {
		visit( '/2026/12/a-story/', 'story', storyA );
		const link = renderExitLink();
		visit( '/my-account/subscriptions/', 'keep' );

		expect( link.textContent ).toBe( 'Continue reading' );
		expect( link.href ).toBe( storyA );
	} );

	it( 'returns to the story without the query arguments it was opened with', () => {
		visit( '/2026/12/a-story/?checkout=1&type=donate&utm_source=x&np_auth_link_result=1', 'story', storyA );
		const link = renderExitLink();
		visit( '/my-account/', 'keep' );

		expect( window.sessionStorage.getItem( STORY_STORAGE_KEY ) ).toBe( storyA );
		expect( link.href ).toBe( storyA );
	} );

	it( 'goes to the homepage when the page before My Account was not a story', () => {
		visit( '/2026/12/a-story/', 'story', storyA );
		visit( '/section/politics/', 'forget' );
		const link = renderExitLink();
		visit( '/my-account/', 'keep' );

		expect( link.textContent ).toBe( 'Go to homepage' );
		expect( link.href ).toBe( `${ origin }/` );
	} );

	it( 'keeps the story while the reader moves between My Account pages', () => {
		visit( '/2026/12/a-story/', 'story', storyA );
		visit( '/my-account/', 'keep' );
		const link = renderExitLink();
		visit( '/my-account/groups/', 'keep' );

		expect( link.href ).toBe( storyA );
	} );

	it( 'returns to the story the reader went back to through the back/forward cache', () => {
		const restoreStoryA = visit( '/2026/12/a-story/', 'story', storyA );
		visit( '/2026/12/another-story/', 'story', storyB );
		restoreStoryA( { persisted: true } );
		const link = renderExitLink();
		visit( '/my-account/', 'keep' );

		expect( link.href ).toBe( storyA );
	} );

	it( 'keeps the remembered story when a story names an address on another site', () => {
		visit( '/2026/12/a-story/', 'story', storyA );
		visit( '/2026/12/another-story/', 'story', 'https://hub.example.test/2026/12/another-story/' );
		const link = renderExitLink();
		visit( '/my-account/', 'keep' );

		expect( link.href ).toBe( storyA );
	} );

	it( 'goes back to the homepage when My Account is restored after a page that is not a story', () => {
		visit( '/2026/12/a-story/', 'story', storyA );
		const link = renderExitLink();
		const restoreAccount = visit( '/my-account/', 'keep' );
		visit( '/section/politics/', 'forget' );
		restoreAccount( { persisted: true } );

		expect( link.textContent ).toBe( 'Go to homepage' );
		expect( link.href ).toBe( `${ origin }/` );
	} );

	it.each( [ [ 'https://elsewhere.test/a-story/' ], [ 'javascript:alert(1)' ] ] )(
		'ignores a remembered story that is not a page on this site: %s',
		storedUrl => {
			window.sessionStorage.setItem( STORY_STORAGE_KEY, storedUrl );
			const link = renderExitLink();
			visit( '/my-account/', 'keep' );

			expect( link.textContent ).toBe( 'Go to homepage' );
			expect( link.href ).toBe( `${ origin }/` );
		}
	);

	it( 'keeps the icon when it changes the label', () => {
		document.body.innerHTML = `<a class="newspack-my-account__home-link" href="${ origin }/" data-story-label="Continue reading"><svg></svg><span class="newspack-my-account__home-link-label">Back to homepage</span></a>`;
		const link = document.querySelector( 'a' );
		visit( '/2026/12/a-story/', 'story', storyA );
		visit( '/my-account/', 'keep' );

		expect( link.querySelector( 'svg' ) ).not.toBeNull();
		expect( link.textContent ).toBe( 'Continue reading' );
		expect( link.href ).toBe( storyA );
	} );
} );
