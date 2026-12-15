import { initGroupMemberSearch, ANNOUNCE_DELAY_MS } from './group-member-search';

const renderPanel = () => {
	document.body.innerHTML = `
		<form class="newspack-my-account__group_subscription__search" role="search" data-status-template="Showing %1$d of %2$d members">
			<label for="members-search">Search by name or email</label>
			<div>
				<input type="search" id="members-search" aria-controls="members-table">
				<button type="submit" disabled>Search members</button>
			</div>
			<p class="screen-reader-text" data-search-status aria-live="polite"></p>
		</form>
		<table id="members-table">
			<tbody>
				<tr data-search-text="Jane Doe jane@example.test"><td><button class="remove">Remove</button></td></tr>
				<tr data-search-text="John Smith jsmith@example.test"><td></td></tr>
				<tr data-search-text="José Lima jose@lima.test"><td></td></tr>
			</tbody>
		</table>
		<p data-search-empty hidden>No members match your search.</p>
	`;
	initGroupMemberSearch( document );
	const form = document.querySelector( 'form' );
	const input = document.getElementById( 'members-search' );
	const type = value => {
		input.value = value;
		input.dispatchEvent( new Event( 'input', { bubbles: true } ) );
	};
	// What the browser does when Enter is pressed in the field.
	const pressEnter = () => {
		form.requestSubmit();
		jest.runOnlyPendingTimers();
	};
	const clickSearch = () => {
		form.querySelector( 'button[type="submit"]' ).click();
		jest.runOnlyPendingTimers();
	};
	const visibleRows = () => [ ...document.querySelectorAll( 'tbody tr' ) ].filter( row => ! row.hidden ).map( row => row.dataset.searchText );
	const status = () => document.querySelector( '[data-search-status]' ).textContent;
	return { type, pressEnter, clickSearch, visibleRows, status };
};

describe( 'group member search', () => {
	beforeEach( () => jest.useFakeTimers() );
	afterEach( () => jest.useRealTimers() );

	it( 'enables the search button once the script has taken the form over', () => {
		renderPanel();

		expect( document.querySelector( 'button[type="submit"]' ).disabled ).toBe( false );
	} );

	it( 'leaves the list alone while typing', () => {
		const { type, visibleRows, status } = renderPanel();

		type( 'jane' );

		expect( visibleRows() ).toHaveLength( 3 );
		expect( status() ).toBe( '' );
	} );

	it( 'searches on Enter, by name or email, ignoring case and accents', () => {
		const { type, pressEnter, visibleRows, status } = renderPanel();

		type( 'JANE' );
		pressEnter();
		expect( visibleRows() ).toEqual( [ 'Jane Doe jane@example.test' ] );
		expect( status() ).toBe( 'Showing 1 of 3 members' );

		type( '@example.test' );
		pressEnter();
		expect( visibleRows() ).toEqual( [ 'Jane Doe jane@example.test', 'John Smith jsmith@example.test' ] );

		type( 'jose lima' );
		pressEnter();
		expect( visibleRows() ).toEqual( [ 'José Lima jose@lima.test' ] );
	} );

	it( 'searches when the search button is pressed', () => {
		const { type, clickSearch, visibleRows, status } = renderPanel();

		type( 'smith' );
		clickSearch();

		expect( visibleRows() ).toEqual( [ 'John Smith jsmith@example.test' ] );
		expect( status() ).toBe( 'Showing 1 of 3 members' );
	} );

	it( 'swaps the table for the no-results copy, and shows every row again once the field is cleared', () => {
		const { type, pressEnter, visibleRows, status } = renderPanel();
		const table = document.getElementById( 'members-table' );
		const empty = document.querySelector( '[data-search-empty]' );

		type( 'nobody' );
		pressEnter();
		expect( table.hidden ).toBe( true );
		expect( empty.hidden ).toBe( false );
		expect( status() ).toBe( 'Showing 0 of 3 members' );

		// Whitespace-only counts as cleared.
		type( '  ' );
		expect( visibleRows() ).toHaveLength( 3 );
		expect( table.hidden ).toBe( false );
		expect( empty.hidden ).toBe( true );
		expect( status() ).toBe( '' );
	} );

	it( 'announces a repeated search even when the count has not changed', () => {
		const { type, pressEnter, status } = renderPanel();

		type( 'jane' );
		pressEnter();
		expect( status() ).toBe( 'Showing 1 of 3 members' );

		// The live region empties as the search runs and refills a moment later, so screen
		// readers hear the same count again.
		document.querySelector( 'form' ).requestSubmit();
		expect( status() ).toBe( '' );
		jest.advanceTimersByTime( ANNOUNCE_DELAY_MS - 1 );
		expect( status() ).toBe( '' );
		jest.advanceTimersByTime( 1 );
		expect( status() ).toBe( 'Showing 1 of 3 members' );
	} );

	it( 'keeps the count for screen readers only, whether or not the search finds anyone', () => {
		const { type, pressEnter } = renderPanel();
		const statusElement = document.querySelector( '[data-search-status]' );

		type( 'jane' );
		pressEnter();
		expect( statusElement.classList.contains( 'screen-reader-text' ) ).toBe( true );

		type( 'nobody' );
		pressEnter();
		expect( statusElement.classList.contains( 'screen-reader-text' ) ).toBe( true );
	} );

	it( 'never announces a search the field was cleared before it could be read', () => {
		const { type, status } = renderPanel();

		type( 'jane' );
		document.querySelector( 'form' ).requestSubmit();
		type( '' );
		jest.runOnlyPendingTimers();

		expect( status() ).toBe( '' );
	} );

	it( 'hides filtered-out rows without detaching them, so their row actions stay wired', () => {
		const { type, pressEnter } = renderPanel();
		const janeRow = document.querySelector( '.remove' ).closest( 'tr' );

		type( 'smith' );
		pressEnter();

		expect( janeRow.hidden ).toBe( true );
		expect( janeRow.isConnected ).toBe( true );
	} );
} );
