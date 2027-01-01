/**
 * External dependencies
 */
import { act, render, screen } from '@testing-library/react';

/**
 * WordPress dependencies.
 */
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies.
 */
import AccessRuleOptionsNotices from './access-rule-options-notices';

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

const picker = {
	options: [
		{ value: 41, label: 'Pass - Week', notice: 'Matched by product.' },
		{ value: 42, label: 'Pass - Month', notice: 'Matched by product.' },
		{ value: 40, label: 'Pass' },
	],
	hasMore: false,
	isSearch: false,
	isSearching: false,
	didFail: false,
	didAnswer: true,
};

const subscriptionPicker = { ...picker, options: [ { value: 51, label: 'Member - Monthly', notice: 'Also this one.' } ] };

describe( 'a notice carried by an option', () => {
	it( 'shows once however many held options carry it, and only while one is held', () => {
		const { rerender } = render( <AccessRuleOptionsNotices slug="one_time_purchase" picker={ picker } value={ [ 41, '42' ] } /> );
		expect( screen.getAllByRole( 'note' ) ).toHaveLength( 1 );
		expect( screen.getByRole( 'note' ) ).toHaveTextContent( 'Matched by product.' );

		rerender( <AccessRuleOptionsNotices slug="one_time_purchase" picker={ picker } value={ [ 40 ] } /> );
		expect( screen.queryByRole( 'note' ) ).not.toBeInTheDocument();
	} );

	it( 'is spoken once per page, together with that of another picker', () => {
		jest.useFakeTimers();
		for ( let mounts = 0; mounts < 2; mounts++ ) {
			const { unmount } = render(
				<>
					<AccessRuleOptionsNotices slug="one_time_purchase" picker={ picker } value={ [ 41, 42 ] } />
					<AccessRuleOptionsNotices slug="subscription" picker={ subscriptionPicker } value={ [ 51 ] } />
				</>
			);
			act( () => jest.runAllTimers() );
			unmount();
		}
		jest.useRealTimers();

		expect( speak ).toHaveBeenCalledTimes( 1 );
		expect( speak ).toHaveBeenCalledWith( 'Matched by product. Also this one.', 'polite' );
	} );
} );
