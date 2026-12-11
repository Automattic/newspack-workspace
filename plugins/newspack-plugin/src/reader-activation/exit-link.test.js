import setupExitLink, { STORY_STORAGE_KEY } from './exit-link';

const renderExitLink = () => {
	document.body.innerHTML = `<a class="newspack-my-account__home-link" href="${ window.location.origin }/" data-story-label="Continue reading">Go to homepage</a>`;
	return document.querySelector( 'a' );
};

const visit = ( path, role ) => {
	window.history.pushState( {}, '', path );
	setupExitLink( role );
};

describe( 'My Account exit link', () => {
	beforeEach( () => {
		window.sessionStorage.clear();
		document.body.innerHTML = '';
	} );

	it( 'returns the reader to the story they opened My Account from', () => {
		visit( '/2026/12/a-story/#comments', 'story' );
		const link = renderExitLink();
		visit( '/my-account/subscriptions/', 'keep' );

		expect( link.textContent ).toBe( 'Continue reading' );
		expect( link.href ).toBe( `${ window.location.origin }/2026/12/a-story/` );
	} );

	it( 'goes to the homepage when the page before My Account was not a story', () => {
		visit( '/2026/12/a-story/', 'story' );
		visit( '/section/politics/', 'forget' );
		const link = renderExitLink();
		visit( '/my-account/', 'keep' );

		expect( link.textContent ).toBe( 'Go to homepage' );
		expect( link.href ).toBe( `${ window.location.origin }/` );
	} );

	it( 'keeps the story while the reader moves between My Account pages', () => {
		visit( '/2026/12/a-story/', 'story' );
		visit( '/my-account/', 'keep' );
		const link = renderExitLink();
		visit( '/my-account/groups/', 'keep' );

		expect( link.href ).toBe( `${ window.location.origin }/2026/12/a-story/` );
	} );

	it( 'goes to the homepage when no story was read in this tab', () => {
		const link = renderExitLink();
		visit( '/my-account/', 'keep' );

		expect( link.textContent ).toBe( 'Go to homepage' );
	} );

	it.each( [ [ 'https://elsewhere.test/a-story/' ], [ 'javascript:alert(1)' ] ] )(
		'ignores a remembered story that is not a page on this site: %s',
		storedUrl => {
			window.sessionStorage.setItem( STORY_STORAGE_KEY, storedUrl );
			const link = renderExitLink();
			visit( '/my-account/', 'keep' );

			expect( link.textContent ).toBe( 'Go to homepage' );
			expect( link.href ).toBe( `${ window.location.origin }/` );
		}
	);
} );
