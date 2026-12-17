/**
 * External dependencies
 */
import { render, screen, fireEvent } from '@testing-library/react';

jest.mock( '../../../../../../packages/components/src', () => ( {
	FormTokenField: ( { label, value, suggestions, onChange } ) => (
		<fieldset>
			<legend>{ label }</legend>
			<output data-testid="tokens">{ value.join( '|' ) }</output>
			{ suggestions.map( suggestion => (
				<button key={ suggestion } onClick={ () => onChange( [ ...value, suggestion ] ) }>
					{ `Add ${ suggestion }` }
				</button>
			) ) }
			<button onClick={ () => onChange( [] ) }>Clear</button>
		</fieldset>
	),
} ) );

window.newspackAudienceContentGates = {
	available_archive_rules: {
		post_type_archives: {
			name: 'Archive pages',
			default: [],
			options: [
				{ value: 'newspack_collection', label: 'Collections' },
				{ value: 'newspack_listing', label: 'Listings' },
			],
		},
	},
};
const ArchivePagesField = require( './archive-pages-field' ).default;

const setup = ( { rules = [], selectedPostTypes = [ 'post', 'newspack_collection' ] } = {} ) => {
	const onChange = jest.fn();
	render( <ArchivePagesField rules={ rules } onChange={ onChange } selectedPostTypes={ selectedPostTypes } /> );
	return onChange;
};

describe( 'ArchivePagesField', () => {
	it( 'renders nothing while no ticked post type has an archive page', () => {
		setup( { selectedPostTypes: [ 'post' ] } );
		expect( screen.queryByText( 'Archive pages' ) ).toBeNull();
	} );

	it( 'offers only the archive pages of ticked post types', () => {
		setup();
		expect( screen.getByRole( 'button', { name: 'Add Collections page' } ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'button', { name: 'Add Listings page' } ) ).toBeNull();
	} );

	it( 'keeps offering a stored archive page whose post type is not ticked, so it can be removed', () => {
		setup( { rules: [ { slug: 'post_type_archives', value: [ 'newspack_listing' ] } ] } );
		expect( screen.getByTestId( 'tokens' ) ).toHaveTextContent( /^Listings page$/ );
	} );

	it( 'shows only the stored choices the site offers', () => {
		setup( { rules: [ { slug: 'post_type_archives', value: [ 'newspack_collection', 'gone_cpt' ] } ] } );
		expect( screen.getByTestId( 'tokens' ) ).toHaveTextContent( /^Collections page$/ );
	} );

	it( 'stores a chosen archive page', () => {
		const onChange = setup();
		fireEvent.click( screen.getByRole( 'button', { name: 'Add Collections page' } ) );
		expect( onChange ).toHaveBeenCalledWith( [ { slug: 'post_type_archives', value: [ 'newspack_collection' ] } ] );
	} );

	it( 'keeps stored values it does not offer when the offered ones are cleared', () => {
		const onChange = setup( { rules: [ { slug: 'post_type_archives', value: [ 'gone_cpt', 'newspack_collection' ] } ] } );
		fireEvent.click( screen.getByRole( 'button', { name: 'Clear' } ) );
		expect( onChange ).toHaveBeenCalledWith( [ { slug: 'post_type_archives', value: [ 'gone_cpt' ] } ] );
	} );

	it( 'tells two archive pages with the same name apart by their post type', () => {
		const { options } = window.newspackAudienceContentGates.available_archive_rules.post_type_archives;
		window.newspackAudienceContentGates.available_archive_rules.post_type_archives.options = [
			...options,
			{ value: 'other_collection', label: 'Collections' },
		];
		const onChange = setup( { selectedPostTypes: [ 'newspack_collection', 'other_collection' ] } );
		fireEvent.click( screen.getByRole( 'button', { name: 'Add Collections page (other_collection)' } ) );
		expect( onChange ).toHaveBeenCalledWith( [ { slug: 'post_type_archives', value: [ 'other_collection' ] } ] );
		window.newspackAudienceContentGates.available_archive_rules.post_type_archives.options = options;
	} );

	it( 'ties the explanation to the field for assistive technology', () => {
		setup();
		expect( screen.getByRole( 'group', { name: 'Archive pages', description: /see the gate instead of the list/ } ) ).toBeInTheDocument();
	} );

	it( 'removes the rule once nothing is left in it', () => {
		const onChange = setup( { rules: [ { slug: 'post_type_archives', value: [ 'newspack_collection' ] } ] } );
		fireEvent.click( screen.getByRole( 'button', { name: 'Clear' } ) );
		expect( onChange ).toHaveBeenCalledWith( [] );
	} );
} );
