/**
 * The field turns the email provider's send lists into the audiences the endpoint
 * stores, and the token field tells its tokens apart by label alone.
 */

/**
 * External dependencies
 */
import { act, render, screen } from '@testing-library/react';

const mockApiFetch = jest.fn();
jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: ( { path } ) => mockApiFetch( path ),
} ) );

// Stands in for the token field, whose package cannot load in this jsdom env.
let mockFieldProps;
jest.mock( '../../../../../packages/components/src', () => ( {
	AutocompleteTokenField: props => {
		mockFieldProps = props;
		return null;
	},
} ) );

jest.mock( '@wordpress/components', () => ( { Notice: ( { children } ) => children } ) );
jest.mock( '@wordpress/ui', () => ( { Stack: ( { children } ) => children } ) );

/**
 * Internal dependencies
 */
const PaidAudiencesField = require( './paid-audiences-field' ).default;

const list = ( id, name, props ) => ( { provider: 'mailchimp', type: 'list', entity_type: 'audience', id, name, ...props } );
const segment = ( id, parentId, props ) => ( {
	provider: 'mailchimp',
	type: 'sublist',
	entity_type: 'segment',
	id,
	parent_id: parentId,
	name: 'Members',
	...props,
} );

/**
 * Answer the send lists route.
 *
 * @param {Object[]|Error} lists    Lists matching the search, or the provider's error.
 * @param {Object[]|Error} sublists Sublists matching the search, or the provider's error.
 */
const mockProvider = ( lists, sublists ) => {
	const answer = result => ( result instanceof Error ? Promise.reject( result ) : Promise.resolve( result ) );
	mockApiFetch.mockImplementation( path => {
		if ( path.includes( 'ids' ) ) {
			return answer( [ list( 'main', 'Main &amp; more' ), list( 'other', 'Other' ) ] );
		}
		return answer( path.includes( 'type=sublist' ) ? sublists : lists );
	} );
};

const search = async () => {
	let suggestions;
	await act( async () => {
		suggestions = await mockFieldProps.fetchSuggestions( 'members' );
	} );
	return suggestions;
};

const searchLabels = async () => ( await search() ).map( ( { label } ) => label );

describe( 'PaidAudiencesField', () => {
	it( 'stores each kind of audience as newsletters record it, and says what it is', async () => {
		const onChange = jest.fn();
		// Constant Contact and Campaign Monitor call a segment a list, and answer both searches alike.
		const flatSegment = segment( '8', undefined, { provider: 'constant_contact', type: 'list' } );
		mockProvider(
			[ list( 'main', 'Members' ), flatSegment ],
			[ segment( '7', 'main' ), segment( '9', undefined, { provider: 'active_campaign', name: 'Donors' } ), flatSegment ]
		);
		render( <PaidAudiencesField audiences={ [] } onChange={ onChange } /> );
		mockFieldProps.onChange( await search() );

		expect( onChange ).toHaveBeenCalledWith( [
			{ provider: 'mailchimp', list_id: 'main', sublist_id: '', label: 'Members (whole list)' },
			{ provider: 'constant_contact', list_id: '8', sublist_id: '', label: 'Members (segment)' },
			{ provider: 'mailchimp', list_id: 'main', sublist_id: '7', label: 'Members (segment in Main & more)' },
			{ provider: 'active_campaign', list_id: '', sublist_id: '9', label: 'Donors (segment)' },
		] );
	} );

	it( 'never gives two audiences one label, even in separate searches', async () => {
		render( <PaidAudiencesField audiences={ [] } onChange={ () => {} } /> );
		mockProvider( [], [ segment( '1', 'main' ) ] );
		expect( await searchLabels() ).toEqual( [ 'Members (segment in Main & more)' ] );
		mockProvider( [], [ segment( '2', 'main' ), segment( '3', 'other' ) ] );
		expect( await searchLabels() ).toEqual( [ 'Members (segment in Main & more) #2', 'Members (segment in Other)' ] );
	} );

	it( 'keeps the saved label of an audience renamed since, so the token field still finds it', async () => {
		const saved = { provider: 'mailchimp', list_id: 'main', sublist_id: '1', label: 'Old name' };
		// Reopened after a cancelled removal, the settings arrive after the first render.
		const { rerender } = render( <PaidAudiencesField audiences={ [] } onChange={ () => {} } /> );
		rerender( <PaidAudiencesField audiences={ [ saved ] } onChange={ () => {} } /> );
		mockProvider( [], [ segment( '1', 'main' ) ] );
		expect( await searchLabels() ).toEqual( [ 'Old name' ] );
	} );

	it( 'offers segments when no list matches, but never lists alone when segments could not be searched', async () => {
		render( <PaidAudiencesField audiences={ [] } onChange={ () => {} } /> );
		const failure = new Error( 'Nothing is returned' );

		mockProvider( failure, [ segment( '1', 'main' ) ] );
		expect( await search() ).toHaveLength( 1 );
		expect( screen.queryByText( /Could not load/ ) ).not.toBeInTheDocument();

		mockProvider( [ list( 'main', 'Members' ) ], failure );
		expect( await search() ).toEqual( [] );
		expect( screen.getByText( /Could not load/ ) ).toBeInTheDocument();
	} );
} );
