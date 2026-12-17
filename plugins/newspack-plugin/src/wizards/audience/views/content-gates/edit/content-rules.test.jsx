/**
 * External dependencies
 */
import { render, screen, fireEvent } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { useState } from '@wordpress/element';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( './content-rule', () => ( { slug, config, enabled, onToggle, children } ) => (
	<div data-testid="row">
		<input type="checkbox" aria-label={ config.name } checked={ !! enabled } onChange={ () => onToggle( slug ) } />
		{ config.description && <p>{ config.description }</p> }
		{ children }
	</div>
) );

// The module reads the offered rules as it loads; the extra rules are read per render.
window.newspackAudienceContentGates = {
	// In the order the server offers them: post types and taxonomies, then the include-only rules.
	available_content_rules: {
		post_types: { name: 'Post types', default: [] },
		category: { name: 'Categories', default: [] },
		published_age: { name: 'Publication date', default: {}, include_only: true },
		specific_posts: { name: 'Specific posts', default: [], include_only: true },
	},
	extra_content_rules: {},
};
const ContentRules = require( './content-rules' ).default;

const setup = ( { extra = {}, rules = [], postTypesExtra } = {} ) => {
	window.newspackAudienceContentGates.extra_content_rules = extra;
	const onChange = jest.fn();
	render( <ContentRules rules={ rules } onChange={ onChange } postTypesExtra={ postTypesExtra } /> );
	return onChange;
};

const rowNames = () => screen.getAllByTestId( 'row' ).map( row => row.querySelector( 'input' ).getAttribute( 'aria-label' ) );

const SECTIONS = { np_section: { name: 'Sections', endpoint: '/wp/v2/np_section', default: [] } };

describe( 'ContentRules', () => {
	it( 'shows the extra content inside the Post types row', () => {
		setup( { postTypesExtra: <span>archive-pages</span> } );
		const [ postTypesRow ] = screen.getAllByTestId( 'row' );
		expect( postTypesRow ).toHaveTextContent( 'archive-pages' );
		expect( screen.getAllByText( 'archive-pages' ) ).toHaveLength( 1 );
	} );

	it( 'adds no row when every rule is offered', () => {
		setup( { rules: [ { slug: 'category', value: [ '1' ] } ] } );
		expect( rowNames() ).toEqual( [ 'Post types', 'Categories', 'Publication date', 'Specific posts' ] );
	} );

	it( 'never adds a row for the newsletters rule', () => {
		setup( { rules: [ { slug: 'newsletters', value: [ 'list-1' ] } ] } );
		expect( rowNames() ).toEqual( [ 'Post types', 'Categories', 'Publication date', 'Specific posts' ] );
	} );

	it( 'shows a stored-only rule as a switched-on row after the taxonomy rules', () => {
		setup( { extra: SECTIONS, rules: [ { slug: 'np_section', value: [ '5' ] } ] } );
		expect( rowNames() ).toEqual( [ 'Post types', 'Categories', 'Sections', 'Publication date', 'Specific posts' ] );
		expect( screen.getByRole( 'checkbox', { name: 'Sections' } ) ).toBeChecked();
		expect( screen.getByText( 'Not available on new gates. Turning it off removes it once saved.' ) ).toBeInTheDocument();
	} );

	it( 'notes a rule whose taxonomy is no longer on the site', () => {
		setup( { extra: { gone: { name: 'gone', default: [], unavailable: true } }, rules: [ { slug: 'gone', value: [ '7' ] } ] } );
		expect( screen.getByText( 'This taxonomy is no longer on this site.' ) ).toBeInTheDocument();
	} );

	it( 'turns a stored-only rule off', () => {
		const onChange = setup( {
			extra: SECTIONS,
			rules: [
				{ slug: 'category', value: [ '1' ] },
				{ slug: 'np_section', value: [ '5' ] },
			],
		} );
		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Sections' } ) );
		expect( onChange ).toHaveBeenCalledWith( [ { slug: 'category', value: [ '1' ] } ] );
	} );

	it( 'keeps a stored-only row while it is off, and brings its values back when turned on again', () => {
		window.newspackAudienceContentGates.extra_content_rules = SECTIONS;
		const changes = [];
		const saved = [ { slug: 'np_section', value: [ '5' ], exclusion: true } ];
		const Harness = () => {
			const [ rules, setRules ] = useState( saved );
			return (
				<ContentRules
					rules={ rules }
					savedRules={ saved }
					onChange={ next => {
						changes.push( next );
						setRules( next );
					} }
				/>
			);
		};
		render( <Harness /> );

		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Sections' } ) );
		expect( screen.getByRole( 'checkbox', { name: 'Sections' } ) ).not.toBeChecked();

		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Sections' } ) );
		expect( changes.at( -1 ) ).toEqual( [ { slug: 'np_section', value: [ '5' ], exclusion: true } ] );
	} );

	it( 'keeps the row of a saved stored-only rule that is switched off when the rows mount', () => {
		window.newspackAudienceContentGates.extra_content_rules = SECTIONS;
		const onChange = jest.fn();
		render( <ContentRules rules={ [] } savedRules={ [ { slug: 'np_section', value: [ '5' ] } ] } onChange={ onChange } /> );

		expect( screen.getByRole( 'checkbox', { name: 'Sections' } ) ).not.toBeChecked();
		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Sections' } ) );
		expect( onChange ).toHaveBeenCalledWith( [ { slug: 'np_section', value: [ '5' ] } ] );
	} );

	it( 'puts a stored-only rule back where it was saved', () => {
		window.newspackAudienceContentGates.extra_content_rules = SECTIONS;
		const saved = [
			{ slug: 'category', value: [ '1' ] },
			{ slug: 'np_section', value: [ '5' ] },
			{ slug: 'specific_posts', value: [ '2' ] },
		];
		const onChange = jest.fn();
		render( <ContentRules rules={ [ saved[ 0 ], saved[ 2 ] ] } savedRules={ saved } onChange={ onChange } /> );

		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Sections' } ) );
		expect( onChange ).toHaveBeenCalledWith( saved );
	} );

	it( 'adds no row for a stored-only rule in the newsletter editor, which has no toggles', () => {
		window.newspackAudienceContentGates.extra_content_rules = SECTIONS;
		render( <ContentRules rules={ [ { slug: 'np_section', value: [ '5' ] } ] } onChange={ jest.fn() } isNewsletter /> );
		expect( rowNames() ).not.toContain( 'Sections' );
	} );

	it( 'adds a row for a stored-only rule that arrives after the first render', () => {
		window.newspackAudienceContentGates.extra_content_rules = SECTIONS;
		const { rerender } = render( <ContentRules rules={ [] } onChange={ jest.fn() } /> );
		expect( rowNames() ).not.toContain( 'Sections' );

		rerender( <ContentRules rules={ [ { slug: 'np_section', value: [ '5' ] } ] } onChange={ jest.fn() } /> );
		expect( rowNames() ).toContain( 'Sections' );
	} );
} );
