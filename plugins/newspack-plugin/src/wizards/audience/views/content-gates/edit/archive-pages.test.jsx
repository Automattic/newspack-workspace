/**
 * The archive pages field and the stored-only rules in the editor, with the real rows and fields
 * around them. The editor tests in index.test.jsx replace these, so they can't see a field or row
 * that never reaches the screen.
 */

/**
 * External dependencies
 */
import { render, screen, fireEvent, act, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { dispatch, select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { AUDIENCE_CONTENT_GATES_WIZARD_SLUG } from '../consts';
import { WIZARD_STORE_NAMESPACE } from '../../../../../../packages/components/src/wizard/store';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( './registration', () => () => null );
jest.mock( './custom-access', () => () => null );

// The editor's modules read this global as they load.
window.newspackAudienceContentGates = {
	presave_checks_enabled: false,
	default_gate_status: 'draft',
	available_access_rules: {},
	available_content_rules: {
		post_types: {
			name: 'Post types',
			default: [ 'post' ],
			options: [
				{ value: 'post', label: 'Posts' },
				{ value: 'newspack_collection', label: 'Collections' },
			],
		},
		category: { name: 'Categories', default: [] },
		specific_posts: { name: 'Specific posts', default: [], include_only: true },
	},
	extra_content_rules: { np_section: { name: 'Sections', default: [], endpoint: '/wp/v2/np_section' } },
	available_archive_rules: {
		post_type_archives: { name: 'Archive pages', default: [], options: [ { value: 'newspack_collection', label: 'Collections' } ] },
	},
	edit_gate_layout_url: 'https://example.test/wp-admin/post.php',
};
const Edit = require( './index' ).default;

const COLLECTIONS_PAGE = [ { slug: 'post_type_archives', value: [ 'newspack_collection' ] } ];
const CATEGORY_RULE = { slug: 'category', value: [ '3' ] };
const SECTION_RULE = { slug: 'np_section', value: [ '5' ] };
const GATE = {
	id: 7,
	title: 'Stored title',
	priority: 0,
	status: 'publish',
	content_rules: [ CATEGORY_RULE ],
	content_rules_match: 'all',
	archive_rules: [],
	registration: { active: true, metering: { enabled: false, count: 1, period: 'month' }, access_rules: [] },
	custom_access: { active: false, metering: { enabled: false, count: 1, period: 'month' }, access_rules: [] },
};

const headerAction = label => ( select( WIZARD_STORE_NAMESPACE ).getHeaderData().actions ?? [] ).find( action => action.label === label );
const archiveToken = () => screen.queryByText( 'Collections page' );
const rowToggle = name => screen.getByRole( 'checkbox', { name } );

const openGate = async gate => {
	apiFetch.mockClear();
	apiFetch.mockImplementation( ( { method = 'GET', path, data } ) => {
		if ( method !== 'GET' ) {
			return Promise.resolve( data.gate );
		}
		return Promise.resolve( path.includes( 'wizard' ) ? { gates: [ gate ], config: {} } : [] );
	} );
	dispatch( WIZARD_STORE_NAMESPACE ).setAPIDataForWizard( {
		slug: AUDIENCE_CONTENT_GATES_WIZARD_SLUG,
		data: { gates: [ gate ], config: {} },
	} );
	render(
		<MemoryRouter>
			<Edit match={ { params: { id: String( gate.id ) } } } updateGatesData={ () => {} } />
		</MemoryRouter>
	);
	await waitFor( () => expect( headerAction( 'Save' ) ).toBeDefined() );
	await act( async () => {} );
};

// jsdom has no layout, and the field scrolls the suggestion it selects into view.
beforeAll( () => {
	window.Element.prototype.scrollIntoView = jest.fn();
} );
afterAll( () => {
	delete window.Element.prototype.scrollIntoView;
} );

const save = async () => {
	await act( async () => headerAction( 'Save' ).action() );
	return apiFetch.mock.calls.map( ( [ request ] ) => request ).find( request => request.method === 'POST' ).data.gate;
};

describe( 'Archive pages in the gate editor', () => {
	it( 'shows a stored archive page on a gate without a Post types rule, and removes it', async () => {
		await openGate( { ...GATE, archive_rules: COLLECTIONS_PAGE } );
		expect( archiveToken() ).toBeInTheDocument();

		fireEvent.click( screen.getByRole( 'button', { name: 'Remove item' } ) );
		const gate = await save();

		expect( gate.archive_rules ).toEqual( [] );
		expect( gate.content_rules ).toEqual( [ CATEGORY_RULE ] );
	} );

	it( 'drops the archive page when the Post types rule switches to Exclude', async () => {
		await openGate( {
			...GATE,
			content_rules: [ { slug: 'post_types', value: [ 'post', 'newspack_collection' ] } ],
			archive_rules: COLLECTIONS_PAGE,
		} );
		expect( archiveToken() ).toBeInTheDocument();

		fireEvent.click( screen.getByRole( 'radio', { name: 'Exclude' } ) );

		expect( archiveToken() ).not.toBeInTheDocument();
		expect( ( await save() ).archive_rules ).toEqual( [] );
	} );

	it( 'picks the match when a name is typed and entered', async () => {
		await openGate( { ...GATE, content_rules: [ { slug: 'post_types', value: [ 'post', 'newspack_collection' ] } ] } );
		const input = screen.getByRole( 'combobox', { name: 'Archive pages' } );

		fireEvent.focus( input );
		fireEvent.change( input, { target: { value: 'coll' } } );
		fireEvent.keyDown( input, { key: 'Enter', code: 'Enter', keyCode: 13 } );

		expect( ( await save() ).archive_rules ).toEqual( COLLECTIONS_PAGE );
	} );
} );

describe( 'Stored-only rules in the gate editor', () => {
	it( 'keeps the row of a rule that is switched off, and restores its value and place', async () => {
		await openGate( { ...GATE, content_rules: [ SECTION_RULE, CATEGORY_RULE ] } );

		fireEvent.click( rowToggle( 'Sections' ) );
		expect( rowToggle( 'Sections' ) ).not.toBeChecked();

		fireEvent.click( rowToggle( 'Sections' ) );
		// A form that matches the stored gate again has nothing to save.
		expect( headerAction( 'Save' ).disabled ).toBe( true );
	} );
} );
