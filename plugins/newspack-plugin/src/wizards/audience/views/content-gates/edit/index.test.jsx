/**
 * External dependencies
 */
import { render, screen, fireEvent, act, waitFor, within } from '@testing-library/react';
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
import { PREMIUM_NEWSLETTERS_WIZARD_SLUG } from '../../../../newsletters/views/premium-newsletters/consts';
import { WIZARD_STORE_NAMESPACE } from '../../../../../../packages/components/src/wizard/store';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

// The real hook, so a request's isFetching and error transitions run as they do in the browser.
// The editor leaves a refused request's promise unhandled, which Jest would report as a failure.
jest.mock( '../../../../hooks/use-wizard-api-fetch', () => {
	const actual = jest.requireActual( '../../../../hooks/use-wizard-api-fetch' );
	return {
		useWizardApiFetch: slug => {
			const hook = actual.useWizardApiFetch( slug );
			const wizardApiFetch = ( ...args ) => {
				const request = hook.wizardApiFetch( ...args );
				request?.catch?.( () => {} );
				return request;
			};
			return { ...hook, wizardApiFetch };
		},
	};
} );

// The editor's modules read this global as they load.
window.newspackAudienceContentGates = {
	presave_checks_enabled: false,
	default_gate_status: 'draft',
	available_access_rules: {},
	available_archive_rules: {
		post_type_archives: { name: 'Archive pages', default: [], options: [ { value: 'newspack_collection', label: 'Collections' } ] },
	},
	edit_gate_layout_url: 'https://example.test/wp-admin/post.php',
};
const Edit = require( './index' ).default;

// mock-prefixed so Jest's hoisted jest.mock factories may close over them.
const mockStoredRules = [ [ { slug: 'subscription', value: [ 50 ] } ] ];
const mockEditedRules = [ [ { slug: 'subscription', value: [ 51 ] } ] ];

jest.mock( './content-rules', () => ( { rules, onChange, postTypesExtra } ) => (
	<>
		<button onClick={ () => onChange( [ ...rules, { slug: 'category', value: [ '1' ] } ] ) }>Add a category</button>
		<button onClick={ () => onChange( rules.filter( rule => rule.slug !== 'post_types' ) ) }>Turn off Post types</button>
		<button onClick={ () => onChange( [ { slug: 'post_types', value: [ 'post', 'newspack_collection' ] } ] ) }>Include Collections</button>
		<button onClick={ () => onChange( [ { slug: 'post_types', value: [ 'post' ] } ] ) }>Untick Collections</button>
		{ postTypesExtra || null }
	</>
) );
jest.mock( './archive-pages-field', () => ( { rules, onChange } ) => {
	const stored = rules.find( rule => rule.slug === 'post_type_archives' )?.value ?? [];
	return (
		<button onClick={ () => onChange( [ { slug: 'post_type_archives', value: [ ...stored, 'newspack_collection' ] } ] ) }>
			Pick Collections
		</button>
	);
} );
jest.mock( './registration', () => () => null );
jest.mock( './custom-access', () => ( { customAccess, onChange } ) => (
	<>
		<output data-testid="access-rules">{ JSON.stringify( customAccess.access_rules ) }</output>
		<button onClick={ () => onChange( { ...customAccess, access_rules: mockEditedRules } ) }>Edit access rules</button>
	</>
) );

const STORED_GATE = {
	id: 7,
	title: 'Stored title',
	priority: 0,
	status: 'publish',
	content_rules: [ { slug: 'post_types', value: [ 'post' ] } ],
	content_rules_match: 'all',
	registration: { active: false, metering: { enabled: false, count: 1, period: 'month' }, access_rules: [] },
	custom_access: { active: true, metering: { enabled: false, count: 1, period: 'month' }, access_rules: mockStoredRules },
};

// A newsletter gate stored before the list settings existed: it lacks both keys.
const NEWSLETTER_GATE = {
	...STORED_GATE,
	id: 9,
	content_rules: [ { slug: 'newsletters', value: [] } ],
};
const NEWSLETTER_CONFIG = { auto_signup: true };

// The newsletter gate the store and the mocked server hand back. A test that needs a gate
// with settings already chosen swaps it with storeNewsletterGate().
let storedNewsletterGate = NEWSLETTER_GATE;

const REFUSAL = 'Invalid value for the Subscription access rule.';
let refuseSaves = false;

const headerAction = label => ( select( WIZARD_STORE_NAMESPACE ).getHeaderData().actions ?? [] ).find( action => action.label === label );
const runHeaderAction = label => act( async () => headerAction( label ).action() );
const accessRules = () => JSON.parse( screen.getByTestId( 'access-rules' ).textContent );

// Stands in for the wizard's updateGatesData, which writes the saved gates back to the store.
const updateGatesData = gates =>
	dispatch( WIZARD_STORE_NAMESPACE ).updateWizardSettings( { slug: AUDIENCE_CONTENT_GATES_WIZARD_SLUG, path: [ 'gates' ], value: gates } );

const storeNewsletterGate = gate => {
	storedNewsletterGate = gate;
	dispatch( WIZARD_STORE_NAMESPACE ).setAPIDataForWizard( {
		slug: PREMIUM_NEWSLETTERS_WIZARD_SLUG,
		data: { gates: [ gate ], config: NEWSLETTER_CONFIG },
	} );
};

const renderNewsletterEdit = async () => {
	render(
		<MemoryRouter>
			<Edit
				match={ { params: { id: String( NEWSLETTER_GATE.id ) } } }
				updateGatesData={ updateGatesData }
				slug={ PREMIUM_NEWSLETTERS_WIZARD_SLUG }
				isNewsletter
			/>
		</MemoryRouter>
	);
	await waitFor( () => expect( headerAction( 'Save' ) ).toBeDefined() );
	await waitFor( () => expect( accessRules() ).toEqual( mockStoredRules ) );
};

const savedGate = () => apiFetch.mock.calls.map( ( [ request ] ) => request ).find( request => request.method === 'POST' ).data.gate;

const renderEdit = async () => {
	render( <Edit match={ { params: { id: String( STORED_GATE.id ) } } } updateGatesData={ updateGatesData } /> );
	await waitFor( () => expect( headerAction( 'Save' ) ).toBeDefined() );
	await waitFor( () => expect( accessRules() ).toEqual( mockStoredRules ) );
};

beforeEach( () => {
	// A save test reads the request it made, not one left by an earlier test.
	apiFetch.mockClear();
	apiFetch.mockImplementation( ( { method = 'GET', path, data } ) => {
		if ( method === 'GET' ) {
			return Promise.resolve(
				path.endsWith( PREMIUM_NEWSLETTERS_WIZARD_SLUG )
					? { gates: [ storedNewsletterGate ], config: NEWSLETTER_CONFIG }
					: { gates: [ STORED_GATE ], config: {} }
			);
		}
		if ( refuseSaves ) {
			return Promise.reject( {
				code: 'rest_invalid_param',
				message: 'Invalid parameter(s): gate',
				data: { status: 400, params: { gate: REFUSAL } },
			} );
		}
		return Promise.resolve( data.gate );
	} );
	refuseSaves = false;
	dispatch( WIZARD_STORE_NAMESPACE ).setAPIDataForWizard( {
		slug: AUDIENCE_CONTENT_GATES_WIZARD_SLUG,
		data: { gates: [ STORED_GATE ], config: {} },
	} );
	storeNewsletterGate( NEWSLETTER_GATE );
} );

describe( 'Content gate editor', () => {
	it( 'keeps the edits when the server refuses a save', async () => {
		refuseSaves = true;
		await renderEdit();

		await runHeaderAction( 'Rename' );
		fireEvent.change( screen.getByRole( 'textbox', { name: /gate name/i } ), { target: { value: 'Edited title' } } );
		fireEvent.click( screen.getByRole( 'button', { name: 'Edit access rules' } ) );

		await runHeaderAction( 'Save' );
		await act( async () => {} );

		expect( apiFetch ).toHaveBeenCalledWith( expect.objectContaining( { method: 'POST' } ) );
		expect( accessRules() ).toEqual( mockEditedRules );
		expect( screen.getByRole( 'textbox', { name: /gate name/i } ) ).toHaveValue( 'Edited title' );
	} );

	it( 'picks up the stored gate after a save succeeds', async () => {
		await renderEdit();

		// A status change saves the stored gate as it is, so the editor has to copy the response back.
		await runHeaderAction( 'Set to Inactive' );
		await act( async () => {} );

		expect( headerAction( 'Set to Active' ) ).toBeDefined();
	} );
} );

describe( 'A gate that excludes only posts', () => {
	it( 'opens on Choose specific content without changing the gate', async () => {
		const excludePosts = [ { slug: 'post_types', value: [ 'post' ], exclusion: true } ];
		const gate = { ...STORED_GATE, content_rules: excludePosts };
		// Stored from the first render, so opening the gate is what runs the editor's setup.
		apiFetch.mockImplementation( ( { method = 'GET', data } ) =>
			Promise.resolve( method === 'GET' ? { gates: [ gate ], config: {} } : data.gate )
		);
		dispatch( WIZARD_STORE_NAMESPACE ).setAPIDataForWizard( {
			slug: AUDIENCE_CONTENT_GATES_WIZARD_SLUG,
			data: { gates: [ gate ], config: {} },
		} );
		await renderEdit();
		expect( headerAction( 'Save' ).disabled ).toBe( true );

		await runHeaderAction( 'Rename' );
		fireEvent.change( screen.getByRole( 'textbox', { name: /gate name/i } ), { target: { value: 'Edited title' } } );
		await runHeaderAction( 'Save' );

		expect( savedGate().content_rules ).toEqual( excludePosts );
	} );
} );

describe( 'Archive rules', () => {
	const COLLECTIONS_POST_TYPES = { slug: 'post_types', value: [ 'post', 'newspack_collection' ] };
	const ARCHIVE_ONLY_GATE = {
		...STORED_GATE,
		content_rules: [],
		archive_rules: [ { slug: 'post_type_archives', value: [ 'newspack_collection' ] } ],
	};

	it( 'enables Save for a gate with archive rules and no content rules', async () => {
		await renderEdit();
		await act( async () => {
			dispatch( WIZARD_STORE_NAMESPACE ).setAPIDataForWizard( {
				slug: AUDIENCE_CONTENT_GATES_WIZARD_SLUG,
				data: { gates: [ ARCHIVE_ONLY_GATE ], config: {} },
			} );
		} );
		await runHeaderAction( 'Rename' );
		fireEvent.change( screen.getByRole( 'textbox', { name: /gate name/i } ), { target: { value: 'Edited title' } } );
		expect( headerAction( 'Save' ).disabled ).toBe( false );
	} );

	it( 'sends archive_rules in the save payload', async () => {
		await renderEdit();
		fireEvent.click( screen.getByRole( 'heading', { name: 'Choose specific content' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Include Collections' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Pick Collections' } ) );
		await runHeaderAction( 'Save' );

		expect( savedGate().archive_rules ).toEqual( [ { slug: 'post_type_archives', value: [ 'newspack_collection' ] } ] );
	} );

	it( 'keeps unsaved archive pages through a switch to Restrict all posts and back', async () => {
		await renderEdit();
		fireEvent.click( screen.getByRole( 'heading', { name: 'Choose specific content' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Include Collections' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Pick Collections' } ) );
		fireEvent.click( screen.getByRole( 'heading', { name: 'Restrict all posts' } ) );
		fireEvent.click( screen.getByRole( 'heading', { name: 'Choose specific content' } ) );
		await runHeaderAction( 'Save' );

		expect( savedGate().archive_rules ).toEqual( [ { slug: 'post_type_archives', value: [ 'newspack_collection' ] } ] );
	} );

	it( 'forgets the previous gate’s archive pages when the editor resets to a blank gate', async () => {
		const archiveGate = {
			...STORED_GATE,
			content_rules: [ COLLECTIONS_POST_TYPES ],
			archive_rules: [ { slug: 'post_type_archives', value: [ 'newspack_collection' ] } ],
		};
		apiFetch.mockImplementation( ( { method = 'GET', data } ) =>
			Promise.resolve( method === 'GET' ? { gates: [ archiveGate ], config: {} } : data.gate )
		);
		dispatch( WIZARD_STORE_NAMESPACE ).setAPIDataForWizard( {
			slug: AUDIENCE_CONTENT_GATES_WIZARD_SLUG,
			data: { gates: [ archiveGate ], config: {} },
		} );
		const renderAt = params => (
			<MemoryRouter>
				<Edit match={ { params } } updateGatesData={ updateGatesData } />
			</MemoryRouter>
		);
		const { rerender } = render( renderAt( { id: String( archiveGate.id ) } ) );
		await waitFor( () => expect( screen.getByRole( 'button', { name: 'Pick Collections' } ) ).toBeInTheDocument() );

		// A gate ID that no longer exists, reached without leaving the editor, resets it to a blank gate.
		await act( async () => rerender( renderAt( { id: '99' } ) ) );
		await act( async () => rerender( renderAt( { id: 'new', type: 'all' } ) ) );
		fireEvent.click( screen.getByRole( 'heading', { name: 'Choose specific content' } ) );
		await runHeaderAction( 'Save' );

		expect( savedGate().archive_rules ).toEqual( [] );
	} );

	it( 'keeps unsaved archive pages when Choose specific content is clicked again', async () => {
		await renderEdit();
		fireEvent.click( screen.getByRole( 'heading', { name: 'Choose specific content' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Include Collections' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Pick Collections' } ) );
		fireEvent.click( screen.getByRole( 'heading', { name: 'Choose specific content' } ) );
		await runHeaderAction( 'Save' );

		expect( savedGate().archive_rules ).toEqual( [ { slug: 'post_type_archives', value: [ 'newspack_collection' ] } ] );
	} );

	describe( 'on a gate that restricts Collections and their archive page', () => {
		// gone_cpt stands for an archive the site no longer offers, such as a module switched off.
		const ALL_POSTS_AND_ARCHIVE_GATE = {
			...STORED_GATE,
			content_rules: [ COLLECTIONS_POST_TYPES ],
			archive_rules: [ { slug: 'post_type_archives', value: [ 'newspack_collection', 'gone_cpt' ] } ],
		};
		const renderArchiveGate = async () => {
			await renderEdit();
			await act( async () => {
				dispatch( WIZARD_STORE_NAMESPACE ).setAPIDataForWizard( {
					slug: AUDIENCE_CONTENT_GATES_WIZARD_SLUG,
					data: { gates: [ ALL_POSTS_AND_ARCHIVE_GATE ], config: {} },
				} );
			} );
		};

		it( 'opens on Choose specific content, where the archive page is offered', async () => {
			await renderArchiveGate();
			expect( screen.getByRole( 'button', { name: 'Pick Collections' } ) ).toBeInTheDocument();
		} );

		it( 'leaves every archive page out of the save once Restrict all posts is chosen', async () => {
			await renderArchiveGate();
			fireEvent.click( screen.getByRole( 'heading', { name: 'Restrict all posts' } ) );
			await runHeaderAction( 'Save' );

			expect( savedGate().archive_rules ).toEqual( [] );
		} );

		it( 'restores the archive page on switching back to Choose specific content', async () => {
			await renderArchiveGate();
			fireEvent.click( screen.getByRole( 'heading', { name: 'Restrict all posts' } ) );
			fireEvent.click( screen.getByRole( 'heading', { name: 'Choose specific content' } ) );

			// Nothing left to save means the form matches the stored gate again.
			expect( headerAction( 'Save' ).disabled ).toBe( true );
		} );
	} );

	it( 'drops the archive page when its post type is unticked, keeping values the site no longer offers', async () => {
		const dormantGate = { ...STORED_GATE, archive_rules: [ { slug: 'post_type_archives', value: [ 'gone_cpt' ] } ] };
		dispatch( WIZARD_STORE_NAMESPACE ).setAPIDataForWizard( {
			slug: AUDIENCE_CONTENT_GATES_WIZARD_SLUG,
			data: { gates: [ dormantGate ], config: {} },
		} );
		apiFetch.mockImplementation( ( { method = 'GET', data } ) =>
			Promise.resolve( method === 'GET' ? { gates: [ dormantGate ], config: {} } : data.gate )
		);
		await renderEdit();
		fireEvent.click( screen.getByRole( 'heading', { name: 'Choose specific content' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Include Collections' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Pick Collections' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Untick Collections' } ) );
		expect( screen.queryByRole( 'button', { name: 'Pick Collections' } ) ).toBeNull();
		await runHeaderAction( 'Save' );

		expect( savedGate().archive_rules ).toEqual( [ { slug: 'post_type_archives', value: [ 'gone_cpt' ] } ] );
	} );

	it( 'keeps an archive page stored without its post type through an unrelated rule change', async () => {
		await renderEdit();
		await act( async () => {
			dispatch( WIZARD_STORE_NAMESPACE ).setAPIDataForWizard( {
				slug: AUDIENCE_CONTENT_GATES_WIZARD_SLUG,
				data: {
					gates: [ { ...STORED_GATE, archive_rules: [ { slug: 'post_type_archives', value: [ 'newspack_collection' ] } ] } ],
					config: {},
				},
			} );
		} );
		expect( screen.getByRole( 'button', { name: 'Pick Collections' } ) ).toBeInTheDocument();
		fireEvent.click( screen.getByRole( 'button', { name: 'Add a category' } ) );
		await runHeaderAction( 'Rename' );
		fireEvent.change( screen.getByRole( 'textbox', { name: /gate name/i } ), { target: { value: 'Edited title' } } );
		await runHeaderAction( 'Save' );

		expect( savedGate().archive_rules ).toEqual( [ { slug: 'post_type_archives', value: [ 'newspack_collection' ] } ] );
	} );

	it( 'keeps archive pages on a gate without a Post types rule when another rule is edited', async () => {
		await renderEdit();
		await act( async () => {
			dispatch( WIZARD_STORE_NAMESPACE ).setAPIDataForWizard( {
				slug: AUDIENCE_CONTENT_GATES_WIZARD_SLUG,
				data: { gates: [ ARCHIVE_ONLY_GATE ], config: {} },
			} );
		} );
		fireEvent.click( screen.getByRole( 'button', { name: 'Add a category' } ) );
		await runHeaderAction( 'Save' );

		expect( savedGate().archive_rules ).toEqual( [ { slug: 'post_type_archives', value: [ 'newspack_collection' ] } ] );
	} );

	it( 'drops a stored archive page when the Post types rule is turned off', async () => {
		await renderEdit();
		await act( async () => {
			dispatch( WIZARD_STORE_NAMESPACE ).setAPIDataForWizard( {
				slug: AUDIENCE_CONTENT_GATES_WIZARD_SLUG,
				data: {
					gates: [ { ...STORED_GATE, archive_rules: [ { slug: 'post_type_archives', value: [ 'newspack_collection', 'gone_cpt' ] } ] } ],
					config: {},
				},
			} );
		} );
		fireEvent.click( screen.getByRole( 'button', { name: 'Turn off Post types' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Add a category' } ) );
		await runHeaderAction( 'Save' );

		expect( savedGate().archive_rules ).toEqual( [ { slug: 'post_type_archives', value: [ 'gone_cpt' ] } ] );
	} );

	it( 'opens a gate with an archive choice the site no longer offers without changing it', async () => {
		const unofferedRules = [ { slug: 'post_type_archives', value: [ 'gone_cpt' ] } ];
		const dormantGate = { ...STORED_GATE, archive_rules: unofferedRules };
		// Stored from the first render, so opening the gate is what runs the editor's setup.
		apiFetch.mockImplementation( ( { method = 'GET', data } ) =>
			Promise.resolve( method === 'GET' ? { gates: [ dormantGate ], config: {} } : data.gate )
		);
		dispatch( WIZARD_STORE_NAMESPACE ).setAPIDataForWizard( {
			slug: AUDIENCE_CONTENT_GATES_WIZARD_SLUG,
			data: { gates: [ dormantGate ], config: {} },
		} );
		await renderEdit();
		expect( screen.queryByRole( 'button', { name: 'Pick Collections' } ) ).toBeNull();
		expect( headerAction( 'Save' ).disabled ).toBe( true );

		await runHeaderAction( 'Rename' );
		fireEvent.change( screen.getByRole( 'textbox', { name: /gate name/i } ), { target: { value: 'Edited title' } } );
		await runHeaderAction( 'Save' );

		expect( savedGate().archive_rules ).toEqual( unofferedRules );
	} );

	describe( 'with pre-save checks on', () => {
		beforeEach( () => {
			window.newspackAudienceContentGates.presave_checks_enabled = true;
		} );
		afterEach( () => {
			window.newspackAudienceContentGates.presave_checks_enabled = false;
		} );

		it( 'lists unsaved archive pages in the confirmation summary', async () => {
			await renderEdit();
			fireEvent.click( screen.getByRole( 'heading', { name: 'Choose specific content' } ) );
			fireEvent.click( screen.getByRole( 'button', { name: 'Include Collections' } ) );
			fireEvent.click( screen.getByRole( 'button', { name: 'Pick Collections' } ) );
			await runHeaderAction( 'Save' );

			const panel = within( screen.getByRole( 'dialog' ) );
			expect( panel.getByText( 'Archive pages include:' ).closest( 'p' ) ).toHaveTextContent( 'Archive pages include: Collections' );
		} );
	} );
} );

describe( 'Premium newsletter list settings', () => {
	it( 'shows both settings in their own step, outside the Paid Access card', async () => {
		await renderNewsletterEdit();

		expect( screen.getByRole( 'heading', { name: 'How should readers join these lists?' } ) ).toBeInTheDocument();
		const signUpCard = screen.getByRole( 'heading', { name: 'Sign-up and visibility' } ).closest( '.newspack-card--core' );
		expect( signUpCard ).toContainElement( screen.getByRole( 'radio', { name: 'Default (on)' } ) );
		expect( signUpCard ).toContainElement( screen.getByRole( 'checkbox', { name: 'Hide from readers' } ) );
		const paidAccessCard = screen.getByRole( 'heading', { name: 'Paid Access' } ).closest( '.newspack-card--core' );
		expect( paidAccessCard ).not.toContainElement( screen.getByRole( 'checkbox', { name: 'Hide from readers' } ) );
	} );

	it( 'leaves the step out while paid access is off, since no list is gated without it', async () => {
		await renderNewsletterEdit();
		expect( screen.getByRole( 'heading', { name: 'How should readers join these lists?' } ) ).toBeInTheDocument();

		fireEvent.click( screen.getByRole( 'checkbox', { name: /Paid Access/ } ) );

		expect( screen.queryByRole( 'heading', { name: 'How should readers join these lists?' } ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'checkbox', { name: 'Hide from readers' } ) ).not.toBeInTheDocument();
	} );

	it( 'saves a gate stored without the settings as using the site setting and showing its lists', async () => {
		await renderNewsletterEdit();

		fireEvent.click( screen.getByRole( 'button', { name: 'Edit access rules' } ) );
		await runHeaderAction( 'Save' );

		expect( savedGate() ).toEqual( expect.objectContaining( { auto_signup: 'default', hide_lists: false } ) );
	} );

	it( 'saves the auto-signup mode the editor picks', async () => {
		await renderNewsletterEdit();

		fireEvent.click( screen.getByRole( 'radio', { name: 'On' } ) );
		await runHeaderAction( 'Save' );

		expect( savedGate() ).toEqual( expect.objectContaining( { auto_signup: 'on', hide_lists: false } ) );
	} );

	it( 'saves the lists as shown when auto-signup is switched off', async () => {
		storeNewsletterGate( { ...NEWSLETTER_GATE, auto_signup: 'on', hide_lists: true } );
		await renderNewsletterEdit();

		fireEvent.click( screen.getByRole( 'radio', { name: 'Off' } ) );
		await runHeaderAction( 'Save' );

		expect( savedGate() ).toEqual( expect.objectContaining( { auto_signup: 'off', hide_lists: false } ) );
	} );

	it( 'saves the hiding choice, and counts it as a change that can be saved', async () => {
		await renderNewsletterEdit();
		expect( headerAction( 'Save' ).disabled ).toBe( true );

		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Hide from readers' } ) );
		expect( headerAction( 'Save' ).disabled ).toBe( false );
		await runHeaderAction( 'Save' );

		expect( savedGate() ).toEqual( expect.objectContaining( { auto_signup: 'default', hide_lists: true } ) );
	} );

	it( 'keeps the settings a stored gate already has, and saves them unchanged', async () => {
		// A gate whose settings are not the defaults, so a load that reset them would show.
		storeNewsletterGate( { ...NEWSLETTER_GATE, auto_signup: 'on', hide_lists: true } );
		await renderNewsletterEdit();

		expect( screen.getByRole( 'radio', { name: 'On' } ) ).toBeChecked();
		expect( screen.getByRole( 'checkbox', { name: 'Hide from readers' } ) ).toBeChecked();

		await runHeaderAction( 'Rename' );
		fireEvent.change( screen.getByRole( 'textbox', { name: /premium newsletter name/i } ), { target: { value: 'Edited title' } } );
		await runHeaderAction( 'Save' );

		// Only the title changed, so the save must carry the stored settings through.
		expect( savedGate() ).toEqual( expect.objectContaining( { title: 'Edited title', auto_signup: 'on', hide_lists: true } ) );
	} );

	it( 'leaves both settings and both keys out of a content gate', async () => {
		await renderEdit();

		expect( screen.queryByRole( 'heading', { name: 'How should readers join these lists?' } ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'checkbox', { name: 'Hide from readers' } ) ).not.toBeInTheDocument();

		await runHeaderAction( 'Rename' );
		fireEvent.change( screen.getByRole( 'textbox', { name: /gate name/i } ), { target: { value: 'Edited title' } } );
		await runHeaderAction( 'Save' );

		expect( savedGate() ).not.toHaveProperty( 'auto_signup' );
		expect( savedGate() ).not.toHaveProperty( 'hide_lists' );
	} );
} );
