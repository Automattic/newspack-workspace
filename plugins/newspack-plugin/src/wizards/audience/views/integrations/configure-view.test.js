/**
 * External dependencies
 */
import { act, fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
jest.mock( './webhook-endpoints', () => ( {
	WebhookEndpoints: ( { integrationId, endpoints } ) =>
		endpoints.length ? `Webhook endpoints of ${ integrationId }: ${ endpoints.map( ( { endpoint } ) => endpoint ).join( ', ' ) }` : null,
} ) );

import { ConfigureView, fallbackOperator, operatorOptionsForField, reconcileOperators, toggleField } from './configure-view';
import { useUnsavedChangesDialog } from '../../../../../packages/components/src';

const mockSetHeaderData = jest.fn();

jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( { setHeaderData: mockSetHeaderData } ),
} ) );
// The stub tags each picker list so the tests can count them, including the
// empty ones that should not render, and echoes `direction` and `gap` back,
// since those props are all that space a list's items.
jest.mock( '@wordpress/ui', () => ( {
	Badge: ( { children } ) => <span data-testid="badge">{ children }</span>,
	Stack: ( { children, direction, gap } ) => (
		<div data-testid="stack" data-direction={ direction } data-gap={ gap }>
			{ children }
		</div>
	),
} ) );
// Stub the components barrel: with @wordpress/data mocked, the real barrel eagerly loads @wordpress/rich-text, whose module-load combineReducers() call throws.
// Cover everything SettingsField imports so a future select/oauth/textarea fixture renders a stub, not `undefined`.
jest.mock( '@wordpress/components', () => ( {
	// Real inputs (not null stubs) so the per-direction section tests can assert
	// on picker visibility and drive the enable toggles. `help` renders as a
	// sibling node (as the real control does) so tests can assert on it.
	CheckboxControl: ( { label, help, checked, onChange } ) => (
		<>
			<input
				type="checkbox"
				aria-label={ typeof label === 'string' ? label : undefined }
				checked={ !! checked }
				onChange={ e => onChange( e.target.checked ) }
			/>
			{ help && <span>{ help }</span> }
		</>
	),
	ToggleControl: ( { label, checked, onChange } ) => (
		<input
			type="checkbox"
			aria-label={ typeof label === 'string' ? label : undefined }
			checked={ !! checked }
			onChange={ e => onChange( e.target.checked ) }
		/>
	),
	ExternalLink: ( { children } ) => children,
	Notice: ( { children, status, spokenMessage } ) => (
		<div role="alert" data-status={ status } data-spoken-message={ spokenMessage }>
			{ children }
		</div>
	),
	TextareaControl: ( { label, value, onChange } ) => (
		<textarea aria-label={ label } value={ value || '' } onChange={ e => onChange( e.target.value ) } />
	),
	// The inbound operator selector renders once a field is enabled; without a stub
	// here any test that renders an enabled incoming field hits an undefined element.
	// Core returns null when it has neither options nor children, which is the
	// premise the empty-container guards rest on.
	SelectControl: ( { label, value, onChange, options, children } ) =>
		options?.length || children ? <input aria-label={ label } value={ value || '' } onChange={ e => onChange( e.target.value ) } /> : null,
} ) );
jest.mock( '../../../../../packages/components/src', () => ( {
	Button: ( { children } ) => children,
	// Item flattens, so a collapsed group's contents stay reachable here while the real
	// component puts them behind hidden="until-found" and out of the tab order. Every
	// fixture has one group, which the call site renders untitled and permanently open;
	// a multi-group fixture needs a stub that collapses too.
	CollapsibleGroup: Object.assign( ( { children } ) => <div data-testid="collapsible-group">{ children }</div>, {
		Item: ( { children } ) => children,
	} ),
	// The view's three dividers differ only by props, so the stub tags them apart
	// and a test can assert on the one it means rather than on a spanning count.
	// Divider forwards anything undocumented to its `hr`, so the group divider
	// names itself and the other two are told apart by alignment.
	Divider: ( { alignment, ...props } ) => (
		<hr data-testid={ props[ 'data-testid' ] || ( 'full-width' === alignment ? 'section-divider' : 'toggle-divider' ) } />
	),
	SplitSection: {
		Root: ( { children } ) => children,
		Header: ( { title } ) => <h2>{ title }</h2>,
		Content: ( { children } ) => <div data-testid="split-section-content">{ children }</div>,
	},
	// Mirrors the real control: the Newspack wrapper renders its div whatever
	// happens, and core's select inside it renders nothing without options.
	SelectControl: ( { label, value, onChange, options, disabled } ) => (
		<div className="newspack-select-control">
			{ options?.length ? (
				<input aria-label={ label } value={ value || '' } disabled={ !! disabled } onChange={ e => onChange( e.target.value ) } />
			) : null }
		</div>
	),
	// Minimal controlled input so tests can drive the local draft by typing.
	TextControl: ( { label, value, onChange } ) => <input aria-label={ label } value={ value ?? '' } onChange={ e => onChange( e.target.value ) } />,
	useUnsavedChangesDialog: jest.fn( () => ( { confirmDialog: null, requestConfirm: jest.fn() } ) ),
} ) );
jest.mock(
	'../../../wizards-tab',
	() =>
		( { children } ) =>
			children
);
jest.mock( '../../../../../packages/components/src/wizard/store', () => ( {
	WIZARD_STORE_NAMESPACE: 'newspack/wizards',
} ) );

const INTEGRATION = {
	id: 'esp',
	name: 'Newsletter ESP',
	description: 'Syncs reader data with your ESP.',
	settings: [ { key: 'mailchimp_audience_id', type: 'text', label: 'Audience ID', value: '' } ],
};

const OTHER_INTEGRATION = {
	id: 'other',
	name: 'Other ESP',
	description: 'Syncs reader data with another ESP.',
	settings: [ { key: 'other_id', type: 'text', label: 'Other ID', value: '' } ],
};

const buildConfigureView = ( {
	integrations = { esp: INTEGRATION },
	inFlightChanges = {},
	saving = {},
	onSave = jest.fn( () => Promise.resolve() ),
	onDiscardChanges = jest.fn(),
	integrationId = 'esp',
} = {} ) => (
	<ConfigureView
		integrations={ integrations }
		loading={ false }
		inFlightChanges={ inFlightChanges }
		saving={ saving }
		onSave={ onSave }
		onDiscardChanges={ onDiscardChanges }
		match={ { params: { integrationId } } }
	/>
);

const renderConfigureView = props => render( buildConfigureView( props ) );

// The Save button lives in the wizard header, registered via setHeaderData.
// Pull the latest registered Save action closure so tests can invoke it.
const getLatestSaveAction = () => {
	const calls = mockSetHeaderData.mock.calls.filter( ( [ data ] ) => data.actions );
	return calls[ calls.length - 1 ][ 0 ].actions[ 0 ].action;
};

describe( 'ConfigureView unsaved-changes guard', () => {
	beforeEach( () => {
		mockSetHeaderData.mockClear();
		useUnsavedChangesDialog.mockClear();
		useUnsavedChangesDialog.mockReturnValue( { confirmDialog: null, requestConfirm: jest.fn() } );
	} );

	it( 'does not arm the guard with no draft and no save in flight', () => {
		renderConfigureView();
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: false } );
	} );

	it( 'arms the guard once the user edits a field', () => {
		renderConfigureView();
		fireEvent.change( screen.getByLabelText( 'Audience ID' ), { target: { value: 'abc123' } } );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: true } );
	} );

	it( 'does not arm the guard while a save is in flight, even with a draft', () => {
		renderConfigureView( { saving: { esp: true } } );
		fireEvent.change( screen.getByLabelText( 'Audience ID' ), { target: { value: 'abc123' } } );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: false } );
	} );

	it( 'disarms the guard when a field is edited back to its saved value', () => {
		renderConfigureView();
		const input = screen.getByLabelText( 'Audience ID' );
		fireEvent.change( input, { target: { value: 'abc123' } } );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: true } );
		fireEvent.change( input, { target: { value: '' } } );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: false } );
	} );

	// Reverting a seeded failed-save edit must clear the parent's retry buffer.
	it( 'discards the retry buffer when a seeded draft is reverted to its saved value', () => {
		const onDiscardChanges = jest.fn();
		const seeded = {
			esp: { ...INTEGRATION, settings: [ { key: 'mailchimp_audience_id', type: 'text', label: 'Audience ID', value: 'saved' } ] },
		};
		render(
			buildConfigureView( { integrations: seeded, inFlightChanges: { esp: { mailchimp_audience_id: 'failed-edit' } }, onDiscardChanges } )
		);
		expect( onDiscardChanges ).not.toHaveBeenCalled();
		fireEvent.change( screen.getByLabelText( 'Audience ID' ), { target: { value: 'saved' } } );
		expect( onDiscardChanges ).toHaveBeenCalledWith( 'esp' );
	} );

	// The "integration not found" branch renders no dialog, so the guard must
	// never arm there even if the retry buffer still has a stale entry.
	it( 'does not arm the guard when the integration is missing from the payload', () => {
		renderConfigureView( { integrations: {}, inFlightChanges: { esp: { mailchimp_audience_id: 'abc123' } } } );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: false } );
	} );

	it( 'renders the guard dialog element instead of dropping it', () => {
		useUnsavedChangesDialog.mockReturnValue( {
			confirmDialog: <div data-testid="guard-dialog" />,
			requestConfirm: jest.fn(),
		} );
		renderConfigureView( { inFlightChanges: { esp: { mailchimp_audience_id: 'abc123' } } } );
		expect( screen.getByTestId( 'guard-dialog' ) ).toBeInTheDocument();
	} );
} );

describe( 'ConfigureView webhooks section', () => {
	const webhooks = [ { endpoint: 'contact-updated', url: 'https://example.test/hook', methods: [ 'POST' ], description: '', example: '' } ];

	it( 'lists the webhook endpoints of an integration that has some', () => {
		renderConfigureView( { integrations: { esp: { ...INTEGRATION, webhooks } } } );

		expect( screen.getByRole( 'heading', { name: 'Webhooks' } ) ).toBeTruthy();
		expect( screen.getByText( 'Webhook endpoints of esp: contact-updated' ) ).toBeTruthy();
	} );

	it( 'has no Webhooks section for an integration without endpoints', () => {
		renderConfigureView( { integrations: { esp: { ...INTEGRATION, webhooks: [] } } } );

		expect( screen.queryByRole( 'heading', { name: 'Webhooks' } ) ).toBeNull();
	} );

	it( 'shows the endpoints of an integration with no setting to show', () => {
		renderConfigureView( { integrations: { esp: { ...INTEGRATION, settings: [ { key: 'token', type: 'hidden' } ], webhooks } } } );

		expect( screen.getByText( 'Webhook endpoints of esp: contact-updated' ) ).toBeTruthy();
	} );

	// What a reader a webhook creates is sent: a switch, and which email.
	const readerEmailSettings = ( enabled = true ) => [
		{ key: 'webhook_reader_email_enabled', type: 'checkbox', label: 'Email readers created by webhooks', value: enabled, default: true },
		{
			key: 'webhook_reader_email_template',
			type: 'select',
			label: 'Email to send',
			value: 'own-email',
			default: 'own-email',
			options: [
				{ value: 'own-email', label: 'Account created by ESP' },
				{ value: 'verification', label: 'Verification' },
			],
			condition: { field: 'webhook_reader_email_enabled', equals: true },
		},
	];
	const sectionOf = element => element.closest( '[data-testid="split-section-content"]' );

	it( 'puts the reader email settings in the Webhooks section, under the endpoints', () => {
		renderConfigureView( { integrations: { esp: { ...INTEGRATION, settings: readerEmailSettings(), webhooks } } } );

		const section = sectionOf( screen.getByLabelText( 'Email readers created by webhooks' ) );
		expect( section.textContent ).toContain( 'Webhook endpoints of esp: contact-updated' );
		expect( sectionOf( screen.getByLabelText( 'Email to send' ) ) ).toBe( section );
		expect( screen.getByTestId( 'webhook-settings-divider' ) ).toBeInTheDocument();
		// They are the integration's only settings, so there is no Settings section.
		expect( screen.queryByRole( 'heading', { name: 'Settings' } ) ).toBeNull();
	} );

	it( 'offers the email choice only while the email is on, and saves the switch', async () => {
		const onSave = jest.fn( () => Promise.resolve() );
		renderConfigureView( { integrations: { esp: { ...INTEGRATION, settings: readerEmailSettings(), webhooks } }, onSave } );

		expect( screen.getByLabelText( 'Email to send' ).value ).toBe( 'own-email' );
		fireEvent.click( screen.getByLabelText( 'Email readers created by webhooks' ) );
		expect( screen.queryByLabelText( 'Email to send' ) ).toBeNull();

		await act( async () => {
			getLatestSaveAction()();
		} );
		expect( onSave ).toHaveBeenCalledWith( 'esp', { webhook_reader_email_enabled: false } );
	} );

	it( 'saves the chosen email', async () => {
		const onSave = jest.fn( () => Promise.resolve() );
		renderConfigureView( { integrations: { esp: { ...INTEGRATION, settings: readerEmailSettings(), webhooks } }, onSave } );

		fireEvent.change( screen.getByLabelText( 'Email to send' ), { target: { value: 'verification' } } );
		await act( async () => {
			getLatestSaveAction()();
		} );
		expect( onSave ).toHaveBeenCalledWith( 'esp', { webhook_reader_email_template: 'verification' } );
	} );

	it( 'hides the email choice when the email is saved as off', () => {
		renderConfigureView( { integrations: { esp: { ...INTEGRATION, settings: readerEmailSettings( false ), webhooks } } } );

		expect( screen.getByLabelText( 'Email readers created by webhooks' ).checked ).toBe( false );
		expect( screen.queryByLabelText( 'Email to send' ) ).toBeNull();
	} );

	it( 'draws no divider when the Webhooks section has only endpoints', () => {
		renderConfigureView( { integrations: { esp: { ...INTEGRATION, webhooks } } } );

		expect( screen.queryByTestId( 'webhook-settings-divider' ) ).toBeNull();
	} );
} );

describe( 'ConfigureView draft seeding', () => {
	beforeEach( () => {
		mockSetHeaderData.mockClear();
		useUnsavedChangesDialog.mockClear();
		useUnsavedChangesDialog.mockReturnValue( { confirmDialog: null, requestConfirm: jest.fn() } );
	} );

	// Returning to an integration whose last save failed re-shows the edit with
	// the guard armed, so the user can retry.
	it( 'seeds the draft from the retry buffer', () => {
		renderConfigureView( { inFlightChanges: { esp: { mailchimp_audience_id: 'abc123' } } } );
		expect( screen.getByLabelText( 'Audience ID' ).value ).toBe( 'abc123' );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: true } );
	} );

	it( 'starts with a clean draft when the retry buffer is empty', () => {
		renderConfigureView();
		expect( screen.getByLabelText( 'Audience ID' ).value ).toBe( '' );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: false } );
	} );
} );

describe( 'ConfigureView save wiring', () => {
	beforeEach( () => {
		mockSetHeaderData.mockClear();
		useUnsavedChangesDialog.mockClear();
		useUnsavedChangesDialog.mockReturnValue( { confirmDialog: null, requestConfirm: jest.fn() } );
	} );

	// Server value for the field once a save of `value` has landed.
	const savedIntegrations = value => ( {
		esp: { ...INTEGRATION, settings: [ { key: 'mailchimp_audience_id', type: 'text', label: 'Audience ID', value } ] },
	} );

	it( 'reconciles the draft once the parent reflects the saved value', async () => {
		const onSave = jest.fn( () => Promise.resolve() );
		const { rerender } = renderConfigureView( { onSave } );
		fireEvent.change( screen.getByLabelText( 'Audience ID' ), { target: { value: 'abc123' } } );
		await act( async () => {
			getLatestSaveAction()();
		} );
		expect( onSave ).toHaveBeenCalledWith( 'esp', { mailchimp_audience_id: 'abc123' } );
		rerender( buildConfigureView( { integrations: savedIntegrations( 'abc123' ), onSave } ) );
		expect( screen.getByLabelText( 'Audience ID' ).value ).toBe( 'abc123' );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: false } );
	} );

	it( 'keeps the draft when the save fails', async () => {
		const onSave = jest.fn( () => Promise.reject( new Error( 'nope' ) ) );
		renderConfigureView( { onSave } );
		fireEvent.change( screen.getByLabelText( 'Audience ID' ), { target: { value: 'abc123' } } );
		await act( async () => {
			getLatestSaveAction()();
		} );
		expect( onSave ).toHaveBeenCalledWith( 'esp', { mailchimp_audience_id: 'abc123' } );
		expect( screen.getByLabelText( 'Audience ID' ).value ).toBe( 'abc123' );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: true } );
	} );

	// Guards the draftRef: the header Save action is only re-registered when
	// hasPending transitions, so a second edit made while already dirty does not
	// re-run that effect. Reading draftRef.current (not a captured draft) is what
	// makes Save submit the latest edit.
	it( 'saves the latest draft after multiple edits', async () => {
		const onSave = jest.fn( () => Promise.resolve() );
		renderConfigureView( { onSave } );
		fireEvent.change( screen.getByLabelText( 'Audience ID' ), { target: { value: 'abc' } } );
		fireEvent.change( screen.getByLabelText( 'Audience ID' ), { target: { value: 'abcd' } } );
		await act( async () => {
			getLatestSaveAction()();
		} );
		expect( onSave ).toHaveBeenCalledWith( 'esp', { mailchimp_audience_id: 'abcd' } );
	} );

	// Fields stay editable during an in-flight save; a successful save must clear
	// only the submitted values, not edits typed while the request was pending.
	it( 'preserves edits typed while a save is in flight', async () => {
		let resolveSave;
		const onSave = jest.fn(
			() =>
				new Promise( resolve => {
					resolveSave = resolve;
				} )
		);
		const { rerender } = renderConfigureView( { onSave } );
		fireEvent.change( screen.getByLabelText( 'Audience ID' ), { target: { value: 'abc123' } } );
		act( () => {
			getLatestSaveAction()();
		} );
		fireEvent.change( screen.getByLabelText( 'Audience ID' ), { target: { value: 'abc123-more' } } );
		await act( async () => {
			resolveSave();
		} );
		// Parent reflects only the submitted 'abc123'; the later edit must survive.
		rerender( buildConfigureView( { integrations: savedIntegrations( 'abc123' ), onSave } ) );
		expect( screen.getByLabelText( 'Audience ID' ).value ).toBe( 'abc123-more' );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: true } );
	} );

	// After a save completes the mounted view must clear its draft even if the
	// instance that clicked Save has since remounted (the seeded instance owns no
	// success closure) — otherwise it shows a phantom "unsaved changes" state.
	it( 'clears a re-seeded draft once the server reflects the save', () => {
		const { rerender } = renderConfigureView( {
			inFlightChanges: { esp: { mailchimp_audience_id: 'abc123' } },
			saving: { esp: true },
		} );
		expect( screen.getByLabelText( 'Audience ID' ).value ).toBe( 'abc123' );
		rerender( buildConfigureView( { integrations: savedIntegrations( 'abc123' ), inFlightChanges: {}, saving: {} } ) );
		expect( screen.getByLabelText( 'Audience ID' ).value ).toBe( 'abc123' );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: false } );
	} );

	// Metadata lists round-trip in canonical (not click) order, so the reconcile
	// must set-compare them or a saved field would stay stuck dirty.
	it( 'reconciles a metadata array even when the server reorders it', () => {
		const withOutbound = value => ( {
			esp: { ...INTEGRATION, settings: [ { key: 'outgoing_metadata_fields', type: 'metadata', label: 'Outbound', value } ] },
		} );
		const { rerender } = renderConfigureView( {
			integrations: withOutbound( [] ),
			inFlightChanges: { esp: { outgoing_metadata_fields: [ 'B', 'A' ] } },
		} );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: true } );
		rerender( buildConfigureView( { integrations: withOutbound( [ 'A', 'B' ] ) } ) );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: false } );
	} );

	// Inbound fields store a { key => operator } map. Reference equality would read a
	// net-zero edit (toggle a field on then off, or change an operator and change it
	// back) as pending, keeping Save and the unsaved-changes guard armed.
	const withInbound = value => ( {
		esp: { ...INTEGRATION, settings: [ { key: 'incoming_metadata_fields', type: 'metadata', label: 'Inbound', value } ] },
	} );

	it( 'treats an equivalent inbound operator map as unchanged', () => {
		renderConfigureView( {
			integrations: withInbound( { AMOUNT: 'range' } ),
			inFlightChanges: { esp: { incoming_metadata_fields: { AMOUNT: 'range' } } },
		} );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: false } );
	} );

	it( 'still flags a genuinely changed inbound operator map as pending', () => {
		renderConfigureView( {
			integrations: withInbound( { AMOUNT: 'default' } ),
			inFlightChanges: { esp: { incoming_metadata_fields: { AMOUNT: 'range' } } },
		} );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: true } );
	} );

	// A boolean checkbox draft round-trips from WP options as the string '1', so
	// the reconcile must coerce or the field would stay stuck dirty.
	it( 'reconciles a boolean checkbox against a string-typed server value', () => {
		const withCheckbox = value => ( {
			esp: { ...INTEGRATION, settings: [ { key: 'sync_delete', type: 'checkbox', label: 'Sync delete', value } ] },
		} );
		const { rerender } = renderConfigureView( {
			integrations: withCheckbox( false ),
			inFlightChanges: { esp: { sync_delete: true } },
		} );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: true } );
		rerender( buildConfigureView( { integrations: withCheckbox( '1' ) } ) );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: false } );
	} );

	// Cleared prefix submits '' but the backend forces 'NP_', so the saved value
	// never equals the submitted one — value-equality would leave it stuck dirty.
	it( 'reconciles a field the server normalizes away from the submitted value', () => {
		const withPrefix = value => ( {
			esp: { ...INTEGRATION, settings: [ { key: 'metadata_prefix', type: 'text', label: 'Prefix', value } ] },
		} );
		const { rerender } = renderConfigureView( {
			integrations: withPrefix( 'OLD_' ),
			inFlightChanges: { esp: { metadata_prefix: '' } },
		} );
		expect( screen.getByLabelText( 'Prefix' ).value ).toBe( '' );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: true } );
		rerender( buildConfigureView( { integrations: withPrefix( 'NP_' ) } ) );
		expect( screen.getByLabelText( 'Prefix' ).value ).toBe( 'NP_' );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: false } );
	} );

	// The control emits '5' but the sanitizer stores 5, so the saved value never
	// strict-equals the submitted one.
	it( 'reconciles a number field the server coerces to a numeric type', () => {
		const withNumber = value => ( {
			esp: { ...INTEGRATION, settings: [ { key: 'batch_size', type: 'number', label: 'Batch size', value } ] },
		} );
		const { rerender } = renderConfigureView( {
			integrations: withNumber( 1 ),
			inFlightChanges: { esp: { batch_size: '5' } },
		} );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: true } );
		rerender( buildConfigureView( { integrations: withNumber( 5 ) } ) );
		expect( screen.getByLabelText( 'Batch size' ).value ).toBe( '5' );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: false } );
	} );
} );

describe( 'ConfigureView per-id remount', () => {
	beforeEach( () => {
		mockSetHeaderData.mockClear();
		useUnsavedChangesDialog.mockClear();
		useUnsavedChangesDialog.mockReturnValue( { confirmDialog: null, requestConfirm: jest.fn() } );
	} );

	// Both #/settings/esp and #/settings/other match one Route, so React reuses
	// the instance across an id change. Keying the inner view by id remounts it,
	// resetting the draft — esp's edit must not bleed into other.
	it( 'resets the draft when the integration id changes', () => {
		const integrations = { esp: INTEGRATION, other: OTHER_INTEGRATION };
		const { rerender } = renderConfigureView( { integrations, integrationId: 'esp' } );
		fireEvent.change( screen.getByLabelText( 'Audience ID' ), { target: { value: 'abc123' } } );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: true } );

		rerender( buildConfigureView( { integrations, integrationId: 'other' } ) );
		expect( screen.getByLabelText( 'Other ID' ).value ).toBe( '' );
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: false } );
	} );
} );

describe( 'incoming-field operators', () => {
	it( 'offers text/number for plain fields and single/multi for enumerated', () => {
		expect( operatorOptionsForField( { has_options: false } ).map( o => o.value ) ).toEqual( [ 'default', 'range' ] );
		expect( operatorOptionsForField( { has_options: true } ).map( o => o.value ) ).toEqual( [ 'default', 'list__in' ] );
	} );

	it( 'constrains operator options by value_type', () => {
		expect( operatorOptionsForField( { value_type: 'number' } ).map( o => o.value ) ).toEqual( [ 'range' ] );
		// Date fields carry the full shape once so the publisher-facing labels are
		// pinned alongside the values.
		expect( operatorOptionsForField( { value_type: 'date' } ) ).toEqual( [
			{ label: 'Date range', value: 'date_range' },
			{ label: 'Text', value: 'default' },
		] );
		expect( operatorOptionsForField( { value_type: 'datetime' } ).map( o => o.value ) ).toEqual( [ 'date_range', 'default' ] );
		expect( operatorOptionsForField( { value_type: 'boolean' } ).map( o => o.value ) ).toEqual( [ 'default' ] );
		expect( operatorOptionsForField( { value_type: 'multiselect' } ).map( o => o.value ) ).toEqual( [ 'list__in' ] );
		expect( operatorOptionsForField( { value_type: 'select' } ).map( o => o.value ) ).toEqual( [ 'default', 'list__in' ] );
		expect( operatorOptionsForField( { value_type: 'string', has_options: false } ).map( o => o.value ) ).toEqual( [ 'default', 'range' ] );
		expect( operatorOptionsForField( { value_type: 'string', has_options: true } ).map( o => o.value ) ).toEqual( [ 'default', 'list__in' ] );
	} );

	it( 'falls back to the operator the save-time repair will store', () => {
		// The rendered select and reconcileOperators share this helper, so a
		// stored out-of-set operator (a leftover 'list__in' on a now-date field)
		// can never display Date range while the next save writes Text — which
		// would both contradict the publisher and make the displayed option
		// unselectable, since choosing what is already shown fires no onChange.
		expect( fallbackOperator( operatorOptionsForField( { value_type: 'date' } ) ) ).toBe( 'default' );
		expect( fallbackOperator( operatorOptionsForField( { value_type: 'number' } ) ) ).toBe( 'range' );
	} );

	it( 'leaves an already-stored Text operator on a date field alone', () => {
		// Text stays valid for date fields, so reconcileOperators must not rewrite a
		// field the publisher enabled before the date range operator existed.
		const map = { last_gift_date: 'default' };
		const options = [ { value: 'last_gift_date', value_type: 'date' } ];
		expect( reconcileOperators( map, options ) ).toBe( map );
	} );

	it( 'repairs an out-of-set operator on a date field to Text, not Date range', () => {
		// 'range' was choosable for these fields before value types existed.
		// Falling back to the first offered option would silently opt the field
		// into date-range matching — and pull-time value rewriting — on an
		// unrelated save; exact matching is the repair that changes nothing.
		const map = { last_gift_date: 'range' };
		const options = [ { value: 'last_gift_date', value_type: 'date' } ];
		expect( reconcileOperators( map, options ) ).toEqual( { last_gift_date: 'default' } );
	} );

	it( 'toggles a field in/out of the operator map using the field default', () => {
		const option = { value: 'AMOUNT', has_options: false, matching_function: 'default' };
		expect( toggleField( {}, option, true ) ).toEqual( { AMOUNT: 'default' } );
		expect( toggleField( { AMOUNT: 'range' }, option, false ) ).toEqual( {} );
	} );

	it( 'reconciles a stored operator that is invalid for the declared value_type', () => {
		const options = [ { value: 'AMOUNT', value_type: 'number', matching_function: 'range', has_options: false } ];
		expect( reconcileOperators( { AMOUNT: 'default' }, options ) ).toEqual( { AMOUNT: 'range' } );
	} );

	it( 'returns the same map when every stored operator is already valid', () => {
		const options = [ { value: 'AMOUNT', value_type: 'number', has_options: false } ];
		const map = { AMOUNT: 'range' };
		// Identity is the signal the save path uses to skip an unnecessary write.
		expect( reconcileOperators( map, options ) ).toBe( map );
	} );

	it( 'never enables a field that is absent from the map', () => {
		const options = [ { value: 'AMOUNT', value_type: 'number', has_options: false } ];
		expect( reconcileOperators( {}, options ) ).toEqual( {} );
	} );

	it( 'preserves sibling fields on toggle-off and propagates the field default operator', () => {
		expect(
			toggleField(
				{
					AMOUNT: 'range',
					NAME: 'default',
				},
				{ value: 'AMOUNT', has_options: false, matching_function: 'range' },
				false
			)
		).toEqual( { NAME: 'default' } );
		expect( toggleField( {}, { value: 'FAVS', has_options: true, matching_function: 'list__in' }, true ) ).toEqual( { FAVS: 'list__in' } );
	} );
} );

describe( 'incoming-field operator labels', () => {
	beforeEach( () => {
		mockSetHeaderData.mockClear();
		useUnsavedChangesDialog.mockClear();
		useUnsavedChangesDialog.mockReturnValue( { confirmDialog: null, requestConfirm: jest.fn() } );
	} );

	// The operator selects hide their labels, so nothing on screen changes if they
	// go back to sharing one name. Only an assertion catches that.
	it( 'names each enabled operator select after its own field', () => {
		renderConfigureView( {
			integrations: {
				esp: {
					...INTEGRATION,
					settings: [
						{
							key: 'incoming_metadata_fields',
							type: 'metadata',
							label: 'Inbound',
							value: { VIP: 'default', DONOR: 'default' },
							options: [
								{ value: 'VIP', label: 'VIP', value_type: 'string', matching_function: 'default', has_options: true },
								{ value: 'DONOR', label: 'Donor', value_type: 'string', matching_function: 'default', has_options: true },
							],
						},
					],
				},
			},
		} );
		expect( screen.getByLabelText( 'Segment VIP as' ) ).toBeTruthy();
		expect( screen.getByLabelText( 'Segment Donor as' ) ).toBeTruthy();
	} );
} );

describe( 'incoming-field operator reconciliation on save', () => {
	beforeEach( () => {
		mockSetHeaderData.mockClear();
		useUnsavedChangesDialog.mockClear();
		useUnsavedChangesDialog.mockReturnValue( { confirmDialog: null, requestConfirm: jest.fn() } );
	} );

	const withInboundOptions = storedOperator => ( {
		esp: {
			...INTEGRATION,
			settings: [
				{ key: 'mailchimp_audience_id', type: 'text', label: 'Audience ID', value: '' },
				{
					key: 'incoming_metadata_fields',
					type: 'metadata',
					label: 'Inbound',
					value: { AMOUNT: storedOperator },
					options: [ { value: 'AMOUNT', label: 'Amount', value_type: 'number', matching_function: 'range', has_options: false } ],
				},
			],
		},
	} );

	describe( 'access rule warning', () => {
		const withAccessRuleField = isAccessRule => ( {
			esp: {
				...INTEGRATION,
				settings: [
					{
						key: 'incoming_metadata_fields',
						type: 'metadata',
						label: 'Inbound',
						value: { AMOUNT: 'range' },
						options: [
							{
								value: 'AMOUNT',
								label: 'Amount',
								value_type: 'number',
								matching_function: 'range',
								has_options: false,
								is_access_rule: isAccessRule,
							},
						],
					},
				],
			},
		} );

		it( 'warns on an enabled inbound field that content gates can use', () => {
			renderConfigureView( { integrations: withAccessRuleField( true ) } );
			expect( screen.getByRole( 'alert' ) ).toHaveTextContent( /Content gates can use this field/ );
			expect( screen.getByRole( 'alert' ) ).toHaveAttribute( 'data-status', 'warning' );
			// Standing configuration, so it is not announced on every visit.
			expect( screen.getByRole( 'alert' ) ).toHaveAttribute( 'data-spoken-message', '' );
		} );

		it( 'says nothing on a field content gates cannot use', () => {
			renderConfigureView( { integrations: withAccessRuleField( false ) } );
			expect( screen.queryByRole( 'alert' ) ).toBeNull();
		} );
	} );

	// The row displays the only valid option ('Number'), but a single-option select
	// can never fire onChange to persist it. Folding the repair into a save the user
	// already asked for keeps the stored operator in step with the label.
	it( 'folds a reconciled operator map into the save payload', async () => {
		const onSave = jest.fn( () => Promise.resolve() );
		renderConfigureView( { integrations: withInboundOptions( 'default' ), onSave } );
		fireEvent.change( screen.getByLabelText( 'Audience ID' ), { target: { value: 'abc123' } } );
		await act( async () => {
			getLatestSaveAction()();
		} );
		expect( onSave ).toHaveBeenCalledWith( 'esp', {
			mailchimp_audience_id: 'abc123',
			incoming_metadata_fields: { AMOUNT: 'range' },
		} );
	} );

	it( 'leaves the payload alone when the stored operator is already valid', async () => {
		const onSave = jest.fn( () => Promise.resolve() );
		renderConfigureView( { integrations: withInboundOptions( 'range' ), onSave } );
		fireEvent.change( screen.getByLabelText( 'Audience ID' ), { target: { value: 'abc123' } } );
		await act( async () => {
			getLatestSaveAction()();
		} );
		expect( onSave ).toHaveBeenCalledWith( 'esp', { mailchimp_audience_id: 'abc123' } );
	} );
} );

describe( 'ConfigureView per-direction sections', () => {
	beforeEach( () => {
		mockSetHeaderData.mockClear();
		useUnsavedChangesDialog.mockClear();
		useUnsavedChangesDialog.mockReturnValue( { confirmDialog: null, requestConfirm: jest.fn() } );
	} );

	// A bidirectional integration as the capability-aware backend declares it:
	// each direction carries its enable toggle alongside its metadata field.
	const bidirectionalIntegration = () => ( {
		esp: {
			...INTEGRATION,
			settings: [
				{ key: 'mailchimp_audience_id', type: 'text', label: 'Audience ID', value: '' },
				{ key: 'outgoing_sync_enabled', type: 'checkbox', label: 'Enable outbound sync', value: true },
				{
					key: 'outgoing_metadata_fields',
					type: 'metadata',
					label: 'Outgoing metadata fields',
					value: [ 'Full Name' ],
					grouped_options: [ { section: 'Basic', fields: [ 'Full Name', 'Signup Date' ] } ],
				},
				{ key: 'incoming_sync_enabled', type: 'checkbox', label: 'Enable inbound sync', value: true },
				{
					key: 'incoming_metadata_fields',
					type: 'metadata',
					label: 'Incoming metadata fields',
					value: { vip: 'default' },
					options: [ { value: 'vip', label: 'VIP', matching_function: 'default', has_options: false } ],
				},
			],
		},
	} );

	// The backend omits a direction's fields when the integration lacks the
	// capability, so the view must simply not render that section.
	it( 'renders no direction sections for an integration that declares neither', () => {
		renderConfigureView();
		expect( screen.queryByLabelText( 'Enable outbound sync' ) ).toBeNull();
		expect( screen.queryByLabelText( 'Enable inbound sync' ) ).toBeNull();
		expect( screen.queryByLabelText( 'Full Name' ) ).toBeNull();
		expect( screen.queryByLabelText( 'VIP' ) ).toBeNull();
	} );

	it( 'renders both sections with their toggles and pickers when enabled', () => {
		renderConfigureView( { integrations: bidirectionalIntegration() } );
		expect( screen.getByLabelText( 'Enable outbound sync' ).checked ).toBe( true );
		expect( screen.getByLabelText( 'Enable inbound sync' ).checked ).toBe( true );
		expect( screen.getByLabelText( 'Full Name' ).checked ).toBe( true );
		expect( screen.getByLabelText( 'Signup Date' ).checked ).toBe( false );
		expect( screen.getByLabelText( 'VIP' ).checked ).toBe( true );
	} );

	it( 'hides only the outbound picker when outbound sync is toggled off and submits just the toggle', async () => {
		const onSave = jest.fn( () => Promise.resolve() );
		renderConfigureView( { integrations: bidirectionalIntegration(), onSave } );

		fireEvent.click( screen.getByLabelText( 'Enable outbound sync' ) );
		expect( screen.queryByLabelText( 'Full Name' ) ).toBeNull();
		expect( screen.getByLabelText( 'VIP' ) ).toBeInTheDocument();

		await act( async () => {
			getLatestSaveAction()();
		} );
		// The field selection is not part of the payload: pausing must not
		// rewrite (or clear) the stored outgoing_metadata_fields option.
		expect( onSave ).toHaveBeenCalledWith( 'esp', { outgoing_sync_enabled: false } );
	} );

	it( 'restores the inbound selection after toggling the direction off and back on', () => {
		renderConfigureView( { integrations: bidirectionalIntegration() } );

		const toggle = () => screen.getByLabelText( 'Enable inbound sync' );
		fireEvent.click( toggle() );
		expect( screen.queryByLabelText( 'VIP' ) ).toBeNull();
		expect( screen.getByLabelText( 'Full Name' ) ).toBeInTheDocument();
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: true } );

		fireEvent.click( toggle() );
		expect( screen.getByLabelText( 'VIP' ).checked ).toBe( true );
		// A net-zero toggle leaves nothing pending.
		expect( useUnsavedChangesDialog ).toHaveBeenLastCalledWith( { when: false } );
	} );

	// Payloads predating the toggles (or an integration that opted out of them)
	// must keep rendering the pickers unconditionally.
	it( 'renders pickers without toggles for a payload lacking the toggle fields', () => {
		const integrations = bidirectionalIntegration();
		integrations.esp.settings = integrations.esp.settings.filter( f => ! f.key.endsWith( '_sync_enabled' ) );
		renderConfigureView( { integrations } );
		expect( screen.queryByLabelText( 'Enable outbound sync' ) ).toBeNull();
		expect( screen.queryByLabelText( 'Enable inbound sync' ) ).toBeNull();
		expect( screen.getByLabelText( 'Full Name' ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'VIP' ) ).toBeInTheDocument();
	} );

	// The push-pipeline settings (metadata prefix, account-deletion sync) render
	// inside the Outbound section and follow the outbound pause the same way the
	// outgoing picker does.
	it( 'renders push settings in the Outbound section and hides them while paused', () => {
		const integrations = bidirectionalIntegration();
		integrations.esp.settings = [
			{ key: 'sync_account_deletion', type: 'checkbox', label: 'Sync account deletion', value: true },
			{
				key: 'account_deletion_handling',
				type: 'select',
				label: 'Deletion handling',
				value: 'flag',
				options: [
					{ value: 'flag', label: 'Flag' },
					{ value: 'delete', label: 'Delete' },
				],
				condition: { field: 'sync_account_deletion', equals: true },
			},
			{ key: 'metadata_prefix', type: 'text', label: 'Metadata field prefix', value: 'NP_' },
			...integrations.esp.settings,
		];
		renderConfigureView( { integrations } );
		expect( screen.getByLabelText( 'Sync account deletion' ).checked ).toBe( true );
		expect( screen.getByLabelText( 'Deletion handling' ) ).toBeInTheDocument();

		// Document order pins the placement: own settings first, then the Inbound
		// picker, then the push settings inside the Outbound section.
		const order = screen
			.getAllByLabelText( /^(Audience ID|VIP|Sync account deletion|Metadata field prefix)$/ )
			.map( el => el.getAttribute( 'aria-label' ) );
		expect( order ).toEqual( [ 'Audience ID', 'VIP', 'Sync account deletion', 'Metadata field prefix' ] );

		fireEvent.click( screen.getByLabelText( 'Enable outbound sync' ) );
		expect( screen.queryByLabelText( 'Sync account deletion' ) ).toBeNull();
		expect( screen.queryByLabelText( 'Deletion handling' ) ).toBeNull();
		expect( screen.queryByLabelText( 'Metadata field prefix' ) ).toBeNull();
		// The integration's own settings stay put.
		expect( screen.getByLabelText( 'Audience ID' ) ).toBeInTheDocument();

		fireEvent.click( screen.getByLabelText( 'Enable outbound sync' ) );
		expect( screen.getByLabelText( 'Sync account deletion' ).checked ).toBe( true );
		expect( screen.getByLabelText( 'Metadata field prefix' ).value ).toBe( 'NP_' );
	} );

	// With push-group settings but no picker (a partial third-party override),
	// the Outbound section still renders its toggle and settings.
	it( 'renders the Outbound section for push settings without a picker', () => {
		const integrations = bidirectionalIntegration();
		integrations.esp.settings = [
			{ key: 'metadata_prefix', type: 'text', label: 'Metadata field prefix', value: 'NP_' },
			...integrations.esp.settings.filter( f => f.key !== 'outgoing_metadata_fields' ),
		];
		renderConfigureView( { integrations } );
		expect( screen.getByLabelText( 'Metadata field prefix' ) ).toBeInTheDocument();

		fireEvent.click( screen.getByLabelText( 'Enable outbound sync' ) );
		expect( screen.queryByLabelText( 'Metadata field prefix' ) ).toBeNull();
	} );

	// A toggle whose paired metadata field is missing (a third-party
	// get_settings_fields() override) must stay visible and editable rather
	// than shipping a field the view can neither display nor save.
	it( 'falls an orphaned direction toggle through to the generic Settings group', async () => {
		const onSave = jest.fn( () => Promise.resolve() );
		const integrations = bidirectionalIntegration();
		integrations.esp.settings = integrations.esp.settings.filter( f => f.key !== 'outgoing_metadata_fields' );
		renderConfigureView( { integrations, onSave } );

		// No Outbound section without the picker field, but the toggle survives.
		expect( screen.queryByLabelText( 'Full Name' ) ).toBeNull();
		const toggle = screen.getByLabelText( 'Enable outbound sync' );
		expect( toggle.checked ).toBe( true );

		fireEvent.click( toggle );
		await act( async () => {
			getLatestSaveAction()();
		} );
		expect( onSave ).toHaveBeenCalledWith( 'esp', { outgoing_sync_enabled: false } );
	} );

	// The divider under a section toggle only separates it from the content
	// below, so a direction with nothing to show must not render one.
	it( 'renders a toggle divider per enabled section, and none once both are paused', () => {
		renderConfigureView( { integrations: bidirectionalIntegration() } );
		expect( screen.queryAllByTestId( 'toggle-divider' ) ).toHaveLength( 2 );

		fireEvent.click( screen.getByLabelText( 'Enable outbound sync' ) );
		fireEvent.click( screen.getByLabelText( 'Enable inbound sync' ) );
		expect( screen.queryAllByTestId( 'toggle-divider' ) ).toHaveLength( 0 );
	} );

	// An enabled Outbound section that declares a settings field but has no
	// picker, and hides that field behind an unsatisfied condition, still
	// renders the section — with nothing under the toggle to divide.
	it( 'renders no outbound toggle divider when every outbound settings field is hidden', () => {
		renderConfigureView( {
			integrations: {
				esp: {
					...INTEGRATION,
					settings: [
						{ key: 'mailchimp_audience_id', type: 'text', label: 'Audience ID', value: '' },
						{ key: 'outgoing_sync_enabled', type: 'checkbox', label: 'Enable outbound sync', value: true },
						{
							key: 'account_deletion_handling',
							type: 'text',
							label: 'How to sync deletion',
							value: 'flag',
							condition: { field: 'mailchimp_audience_id', equals: 'never-matches' },
						},
					],
				},
			},
		} );
		expect( screen.getByLabelText( 'Enable outbound sync' ).checked ).toBe( true );
		expect( screen.queryByLabelText( 'How to sync deletion' ) ).toBeNull();
		expect( screen.queryAllByTestId( 'toggle-divider' ) ).toHaveLength( 0 );
	} );

	it( 'renders no section for a legacy payload whose pickers have no options', () => {
		renderConfigureView( {
			integrations: {
				esp: {
					...INTEGRATION,
					settings: [
						{ key: 'incoming_metadata_fields', type: 'metadata', label: 'Incoming', value: {}, options: [] },
						{ key: 'outgoing_metadata_fields', type: 'metadata', label: 'Outgoing', value: [], grouped_options: [] },
					],
				},
			},
		} );
		expect( screen.queryByText( 'Inbound' ) ).toBeNull();
		expect( screen.queryByText( 'Outbound' ) ).toBeNull();
		expect( screen.queryAllByTestId( 'section-divider' ) ).toHaveLength( 0 );
	} );

	// get_list_options() turns an ESP error into an empty array, so an expired
	// key leaves the inbound field declared but with nothing to pick from.
	it( 'keeps the inbound toggle but drops its list when the ESP returns no fields', () => {
		renderConfigureView( {
			integrations: {
				esp: {
					...INTEGRATION,
					settings: [
						{ key: 'incoming_sync_enabled', type: 'checkbox', label: 'Enable inbound sync', value: true },
						{ key: 'incoming_metadata_fields', type: 'metadata', label: 'Incoming metadata fields', value: {}, options: [] },
					],
				},
			},
		} );
		expect( screen.getByLabelText( 'Enable inbound sync' ).checked ).toBe( true );
		expect( screen.queryAllByTestId( 'toggle-divider' ) ).toHaveLength( 0 );
		// The section renders, but an empty picker list does not.
		expect( screen.queryAllByTestId( 'split-section-content' ) ).toHaveLength( 1 );
		expect( screen.queryAllByTestId( 'stack' ) ).toHaveLength( 0 );
	} );

	const outboundIntegration = groupedOptions => ( {
		esp: {
			...INTEGRATION,
			settings: [
				{ key: 'outgoing_sync_enabled', type: 'checkbox', label: 'Enable outbound sync', value: true },
				{ key: 'metadata_prefix', type: 'text', label: 'Metadata prefix', value: 'NP_' },
				{
					key: 'outgoing_metadata_fields',
					type: 'metadata',
					label: 'Outgoing metadata fields',
					value: [],
					grouped_options: groupedOptions,
				},
			],
		},
	} );

	it( 'divides the outbound settings from the field groups only when both are present', () => {
		const { unmount } = renderConfigureView( {
			integrations: outboundIntegration( [ { section: 'Basic', fields: [ 'Full Name' ] } ] ),
		} );
		expect( screen.getByLabelText( 'Metadata prefix' ).value ).toBe( 'NP_' );
		expect( screen.getByLabelText( 'Full Name' ) ).toBeTruthy();
		expect( screen.queryAllByTestId( 'group-divider' ) ).toHaveLength( 1 );
		unmount();

		const { unmount: unmountEmpty } = renderConfigureView( { integrations: outboundIntegration( [] ) } );
		expect( screen.getByLabelText( 'Metadata prefix' ).value ).toBe( 'NP_' );
		expect( screen.queryByTestId( 'collapsible-group' ) ).toBeNull();
		expect( screen.queryAllByTestId( 'group-divider' ) ).toHaveLength( 0 );
		unmountEmpty();

		// With no settings field above them, the toggle's own divider already
		// separates the groups from what precedes them.
		renderConfigureView( { integrations: bidirectionalIntegration() } );
		expect( screen.getByTestId( 'collapsible-group' ) ).toBeTruthy();
		expect( screen.queryAllByTestId( 'group-divider' ) ).toHaveLength( 0 );
	} );

	// Every section a metadata class declares is skipped when it contributes no
	// available field, so the grouped list can come back empty.
	it( 'renders no outbound group container or divider when the field declares no groups', () => {
		renderConfigureView( {
			integrations: {
				esp: {
					...INTEGRATION,
					settings: [
						{ key: 'outgoing_sync_enabled', type: 'checkbox', label: 'Enable outbound sync', value: true },
						{ key: 'outgoing_metadata_fields', type: 'metadata', label: 'Outgoing metadata fields', value: [], grouped_options: [] },
					],
				},
			},
		} );
		expect( screen.getByLabelText( 'Enable outbound sync' ).checked ).toBe( true );
		expect( screen.queryAllByTestId( 'toggle-divider' ) ).toHaveLength( 0 );
		expect( screen.queryAllByTestId( 'group-divider' ) ).toHaveLength( 0 );
		// CollapsibleGroup would render its wrapper around no items at all, so the
		// guard has to skip the component rather than let it print an empty box.
		expect( screen.queryByTestId( 'collapsible-group' ) ).toBeNull();
	} );

	it( 'drops the Settings section when its only field has no options to offer', () => {
		const withAudienceOptions = options => ( {
			esp: {
				...INTEGRATION,
				settings: [ { key: 'mailchimp_audience_id', type: 'select', label: 'Audience', value: '', options } ],
			},
		} );

		const { unmount } = renderConfigureView( { integrations: withAudienceOptions( [ { value: 'a', label: 'Readers' } ] ) } );
		expect( screen.getByText( 'Settings' ) ).toBeTruthy();
		expect( screen.getByLabelText( 'Audience' ) ).toBeTruthy();
		unmount();

		renderConfigureView( { integrations: withAudienceOptions( [] ) } );
		expect( screen.queryByText( 'Settings' ) ).toBeNull();
		expect( screen.queryByLabelText( 'Audience' ) ).toBeNull();
	} );

	// A master list the ESP failed to return is the one setting the Enable flow
	// tells publishers to come here and fill, so it has to survive an empty list.
	it( 'keeps a required field and its section when the list comes back empty', () => {
		renderConfigureView( {
			integrations: {
				esp: {
					...INTEGRATION,
					settings: [ { key: 'mailchimp_audience_id', type: 'select', label: 'Audience', value: '', required: true, options: [] } ],
				},
			},
		} );
		expect( screen.getByText( 'Settings' ) ).toBeTruthy();
		expect( screen.getByLabelText( 'Audience' ) ).toBeTruthy();
	} );

	// The controls carry no margins, so the picker lists supply their own vertical
	// rhythm and a wrong prop here is invisible.
	it( 'stacks every picker list vertically at its own gap', () => {
		renderConfigureView( { integrations: bidirectionalIntegration() } );
		const stacks = screen.getAllByTestId( 'stack' ).map( el => [ el.dataset.direction, el.dataset.gap ] );
		expect( stacks ).toEqual( [
			[ 'column', 'sm' ],
			[ 'column', 'sm' ],
		] );
	} );
} );

describe( 'ConfigureView outbound field details', () => {
	beforeEach( () => {
		mockSetHeaderData.mockClear();
		useUnsavedChangesDialog.mockClear();
		useUnsavedChangesDialog.mockReturnValue( { confirmDialog: null, requestConfirm: jest.fn() } );
	} );

	// No toggle fields, matching a payload predating outgoing_sync_enabled: the
	// picker still renders unconditionally (see the "payload lacking the toggle
	// fields" case above), which keeps this fixture minimal.
	const withFieldDetails = () => ( {
		esp: {
			...INTEGRATION,
			settings: [
				{
					key: 'outgoing_metadata_fields',
					type: 'metadata',
					label: 'Outgoing metadata fields',
					value: [],
					grouped_options: [
						{
							section: 'Identity',
							fields: [ 'User Role', 'First name', 'Membership Tier', 'Undetailed Field' ],
							field_details: {
								'User Role': { status: 'new', description: 'WordPress role of the reader.' },
								'First name': { status: 'existing', description: "Reader's first name." },
								'Membership Tier': { status: 'updated', description: 'Current membership tier of the reader.' },
							},
						},
						{
							section: 'Legacy',
							fields: [ 'Account' ],
							field_details: {
								Account: { status: 'legacy', description: 'WordPress user account ID.' },
							},
						},
					],
				},
			],
		},
	} );

	it( "renders a field's description as CheckboxControl help text", () => {
		renderConfigureView( { integrations: withFieldDetails() } );
		expect( screen.getByText( 'WordPress role of the reader.' ) ).toBeInTheDocument();
		expect( screen.getByText( "Reader's first name." ) ).toBeInTheDocument();
	} );

	it( 'renders a New badge for new and updated fields', () => {
		renderConfigureView( { integrations: withFieldDetails() } );
		const badges = screen.getAllByTestId( 'badge' );
		expect( badges ).toHaveLength( 2 );
		badges.forEach( badge => expect( badge ).toHaveTextContent( 'New' ) );
		// The badges sit on User Role's and Membership Tier's rows, not First name's.
		expect( screen.getByLabelText( 'User Role' ).parentElement ).toContainElement( badges[ 0 ] );
		expect( screen.getByLabelText( 'Membership Tier' ).parentElement ).toContainElement( badges[ 1 ] );
	} );

	it( 'renders no badge for existing or legacy fields', () => {
		renderConfigureView( { integrations: withFieldDetails() } );
		// Only User Role ('new') and Membership Tier ('updated') get badges;
		// existing/legacy rows get none.
		expect( screen.getAllByTestId( 'badge' ) ).toHaveLength( 2 );
		for ( const label of [ 'First name', 'Account' ] ) {
			const checkbox = screen.getByLabelText( label );
			expect( checkbox ).toBeInTheDocument();
			expect( checkbox.parentElement.querySelector( '[data-testid="badge"]' ) ).toBeNull();
		}
	} );

	it( 'renders a field with no field_details entry with no help text and no badge', () => {
		renderConfigureView( { integrations: withFieldDetails() } );
		const checkbox = screen.getByLabelText( 'Undetailed Field' );
		expect( checkbox ).toBeInTheDocument();
		expect( checkbox.parentElement.querySelector( '[data-testid="badge"]' ) ).toBeNull();
	} );
} );
