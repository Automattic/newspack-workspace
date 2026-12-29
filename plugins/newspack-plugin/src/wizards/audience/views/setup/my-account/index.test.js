/**
 * Audience > My Account tab: which groups show, and where each change is saved.
 */

import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import '@testing-library/jest-dom';
import MyAccount from './index';

jest.mock( '../../../../../../packages/components/src/with-wizard-screen', () => ( {
	__esModule: true,
	default: Component => props => (
		<>
			<p>{ props.subHeaderText }</p>
			{ props.headerActions }
			<Component { ...props } />
		</>
	),
} ) );

const AUDIENCE_MANAGEMENT = '/newspack/v1/wizard/newspack-audience/audience-management';
const CONTENT_GATING = '/newspack/v1/wizard/newspack-audience/content-gating';
const BILLING = '/newspack/v1/wizard/newspack-audience-donations/billing';
const NEWSLETTERS = '/newspack/v1/wizard/newspack-newsletters/settings';

const BILLING_SETTINGS = {
	footer: 'Tax ID 123',
	cancel_message: '',
	cancel_message_default: 'Thanks for your support.',
	giving_summary: true,
	statements: true,
};
const NEWSLETTERS_SETTINGS = {
	settings: {
		newspack_newsletters_public_posts_slug: { key: 'newspack_newsletters_public_posts_slug', type: 'text', value: 'newsletter' },
		newspack_newsletters_my_account_layout: {
			key: 'newspack_newsletters_my_account_layout',
			description: 'Layout',
			type: 'toggle',
			group: 'my_account',
			value: 'list',
			help: "Grid shows each newsletter's image above its name. It works best when every newsletter has an image.",
			options: [
				{ name: 'List', value: 'list' },
				{ name: 'Grid', value: 'grid' },
			],
		},
		newspack_newsletters_my_account_title: {
			key: 'newspack_newsletters_my_account_title',
			description: 'Newsletters Page Title',
			type: 'text',
			group: 'my_account',
			value: 'Our newsletters',
		},
		newspack_newsletters_my_account_premium_cta_type: {
			key: 'newspack_newsletters_my_account_premium_cta_type',
			description: 'Subscribe Link Action',
			type: 'toggle',
			group: 'my_account',
			value: 'product',
			options: [
				{ name: 'Product', value: 'product' },
				{ name: 'Landing page', value: 'url' },
			],
		},
		newspack_newsletters_my_account_premium_cta_url: {
			key: 'newspack_newsletters_my_account_premium_cta_url',
			description: 'Subscribe Link URL',
			type: 'text',
			group: 'my_account',
			value: '',
			show_if: { newspack_newsletters_my_account_premium_cta_type: 'url' },
		},
	},
};

const SIGN_IN_MEDIA = { logo: null, image: { id: 34, url: 'https://example.test/image.jpg' } };

const responses = {
	[ CONTENT_GATING ]: { show_on_subscription_tab: false },
	[ BILLING ]: BILLING_SETTINGS,
	[ NEWSLETTERS ]: NEWSLETTERS_SETTINGS,
};

const setGlobals = ( overrides = {} ) => {
	global.newspackAudience = {
		can_use_reader_avatars: false,
		show_avatars: true,
		has_memberships: true,
		my_account_links_menus: [ { value: '7', label: 'Account links' } ],
		can_use_billing_documents: true,
		emails: { dependencies: { newspackNewsletters: true } },
		...overrides,
	};
};

const renderTab = ( props = {}, failingReads = {} ) => {
	const wizardApiFetch = jest.fn( ( { path, method, data } ) => {
		if ( ! method && failingReads[ path ] ) {
			return Promise.reject( { message: 'Server error' } );
		}
		if ( method === 'POST' ) {
			if ( path === BILLING ) {
				return Promise.resolve( { ...BILLING_SETTINGS, ...data } );
			}
			if ( path === AUDIENCE_MANAGEMENT ) {
				// The server answers with the whole config, including settings other tabs may be editing.
				return Promise.resolve( {
					config: { enabled: true, verify_new_reader_accounts: false, oauth_redirect_to_ras: true, ...data },
					sign_in_media: SIGN_IN_MEDIA,
				} );
			}
			if ( path === NEWSLETTERS ) {
				const settings = Object.fromEntries(
					Object.entries( NEWSLETTERS_SETTINGS.settings ).map( ( [ key, setting ] ) => [
						key,
						key in data ? { ...setting, value: data[ key ] } : setting,
					] )
				);
				return Promise.resolve( { settings } );
			}
			if ( path === CONTENT_GATING ) {
				return Promise.resolve( { ...responses[ CONTENT_GATING ], ...data } );
			}
			return Promise.resolve( responses[ path ] );
		}
		return Promise.resolve( responses[ path ] );
	} );
	const mergeConfig = jest.fn();
	const setSignInMedia = jest.fn();
	const allProps = {
		config: { enabled: true, my_account_avatar_upload: false, my_account_links_menu: '' },
		inFlight: false,
		error: false,
		wizardApiFetch,
		mergeConfig,
		signInMedia: { logo: null, image: null },
		setSignInMedia,
		...props,
	};
	render( <MyAccount { ...allProps } />, { wrapper: MemoryRouter } );
	return { wizardApiFetch, mergeConfig, setSignInMedia };
};

// Notices and snackbars also echo into the a11y-speak live regions.
const VISIBLE = { ignore: '.a11y-speak-region, script, style' };

const save = async () => {
	await act( async () => {
		fireEvent.click( screen.getByRole( 'button', { name: 'Save' } ) );
	} );
};

describe( 'Audience > My Account tab', () => {
	beforeEach( () => setGlobals() );

	it( 'shows every group the site supports', async () => {
		renderTab();
		await waitFor( () => expect( screen.getByLabelText( 'Invoice and Statement Footer' ) ).toHaveValue( 'Tax ID 123' ) );
		[ 'Sign In', 'Navigation', 'Newsletters Page', 'Subscriptions', 'Donations', 'Invoices and Statements' ].forEach( heading =>
			expect( screen.getByRole( 'heading', { name: heading } ) ).toBeInTheDocument()
		);
		expect( screen.getByRole( 'combobox', { name: 'Extra Links' } ) ).toHaveValue( '' );
		expect( screen.getByLabelText( 'Newsletters Page Title' ) ).toHaveValue( 'Our newsletters' );
		expect( screen.getByLabelText( 'Cancellation Message' ) ).toHaveAttribute( 'placeholder', 'Thanks for your support.' );
		expect( screen.queryByRole( 'heading', { name: 'Profile' } ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Save' } ) ).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	describe( 'Saved Stories', () => {
		const KEY = 'my_account_saved_stories_';

		it( 'shows only where the page can appear', async () => {
			renderTab();
			await waitFor( () => expect( screen.getByLabelText( 'Newsletters Page Title' ) ).toBeInTheDocument() );
			expect( screen.queryByRole( 'heading', { name: 'Saved Stories' } ) ).not.toBeInTheDocument();
		} );

		it( 'follows the Newsletters page and starts from the defaults', async () => {
			setGlobals( { has_saved_stories_page: true } );
			renderTab();
			await waitFor( () => expect( screen.getByLabelText( 'Invoice and Statement Footer' ) ).toBeInTheDocument() );
			const headings = screen.getAllByRole( 'heading' ).map( heading => heading.textContent );
			expect( headings[ headings.indexOf( 'Newsletters Page' ) + 1 ] ).toBe( 'Saved Stories' );
			expect( screen.getByRole( 'radio', { name: 'Right' } ) ).toBeChecked();
			expect( screen.getByRole( 'radio', { name: 'Small' } ) ).toBeChecked();
			expect( screen.getByRole( 'checkbox', { name: 'Show Excerpt' } ) ).not.toBeChecked();
			expect( screen.getByRole( 'checkbox', { name: 'Show Author' } ) ).not.toBeChecked();
			expect( screen.getByLabelText( 'Page Name' ) ).toHaveValue( '' );
			expect( screen.getByLabelText( 'Page Name' ) ).toHaveAttribute( 'placeholder', 'Saved stories' );
			expect( screen.getByLabelText( 'Button Label' ) ).toHaveAttribute( 'placeholder', 'Save' );
			expect( screen.getByLabelText( 'Button Label After Saving' ) ).toHaveAttribute( 'placeholder', 'Saved' );
			expect( screen.getByLabelText( 'Empty Page Button Label' ) ).toHaveAttribute( 'placeholder', 'Start reading' );
			expect( screen.getByLabelText( 'Empty Page Button URL' ) ).toHaveAccessibleDescription( 'Leave empty to send readers to the homepage.' );
		} );

		it( 'saves only what changed', async () => {
			setGlobals( { has_saved_stories_page: true } );
			const { wizardApiFetch } = renderTab();
			await waitFor( () => expect( screen.getByRole( 'radio', { name: 'Large' } ) ).toBeEnabled() );
			fireEvent.click( screen.getByRole( 'radio', { name: 'Large' } ) );
			fireEvent.click( screen.getByRole( 'checkbox', { name: 'Show Author' } ) );
			fireEvent.change( screen.getByLabelText( 'Page Name' ), { target: { value: 'Bookmarks' } } );
			fireEvent.change( screen.getByLabelText( 'Button Label' ), { target: { value: 'Bookmark' } } );
			fireEvent.change( screen.getByLabelText( 'Button Label After Saving' ), { target: { value: 'Bookmarked' } } );
			fireEvent.change( screen.getByLabelText( 'Empty Page Button URL' ), { target: { value: '/latest/' } } );
			await save();
			expect( wizardApiFetch ).toHaveBeenCalledWith( {
				path: AUDIENCE_MANAGEMENT,
				method: 'POST',
				quiet: true,
				data: {
					[ KEY + 'image_size' ]: 'large',
					[ KEY + 'author' ]: true,
					[ KEY + 'name' ]: 'Bookmarks',
					[ KEY + 'save_label' ]: 'Bookmark',
					[ KEY + 'saved_label' ]: 'Bookmarked',
					[ KEY + 'button_url' ]: '/latest/',
				},
			} );
		} );

		it( 'disables the avatar choice while Show Author is off, and keeps it', async () => {
			setGlobals( { has_saved_stories_page: true } );
			renderTab( { config: { enabled: true, [ KEY + 'author' ]: true, [ KEY + 'author_avatar' ]: true } } );
			await waitFor( () => expect( screen.getByRole( 'checkbox', { name: 'Show Author' } ) ).toBeEnabled() );
			fireEvent.click( screen.getByRole( 'checkbox', { name: 'Show Author' } ) );
			expect( screen.getByRole( 'checkbox', { name: 'Show Author Avatar' } ) ).toBeDisabled();
			expect( screen.getByRole( 'checkbox', { name: 'Show Author Avatar' } ) ).toHaveAccessibleDescription( 'Turn on Show Author first.' );
			fireEvent.click( screen.getByRole( 'checkbox', { name: 'Show Author' } ) );
			expect( screen.getByRole( 'checkbox', { name: 'Show Author Avatar' } ) ).toBeEnabled();
			expect( screen.getByRole( 'checkbox', { name: 'Show Author Avatar' } ) ).toBeChecked();
		} );

		it( 'says how to turn avatars on when the site shows none', async () => {
			setGlobals( { has_saved_stories_page: true, show_avatars: false } );
			renderTab( { config: { enabled: true, [ KEY + 'author' ]: true, [ KEY + 'author_avatar' ]: true } } );
			await waitFor( () => expect( screen.getByRole( 'checkbox', { name: 'Show Author' } ) ).toBeEnabled() );
			const checkbox = screen.getByRole( 'checkbox', { name: 'Show Author Avatar' } );
			expect( checkbox ).toBeDisabled();
			expect( checkbox ).not.toBeChecked();
			expect( checkbox ).toHaveAccessibleDescription( 'Turn on Show Avatars in Settings > Discussion to use this.' );
		} );
	} );

	it( 'shows profile photos where readers can use them', async () => {
		setGlobals( { can_use_reader_avatars: true } );
		renderTab();
		await waitFor( () => expect( screen.getByRole( 'heading', { name: 'Profile' } ) ).toBeInTheDocument() );
		expect( screen.getByRole( 'checkbox', { name: 'Reader Profile Photos' } ) ).toBeEnabled();
	} );

	it( 'disables profile photos until Show Avatars is on', async () => {
		setGlobals( { can_use_reader_avatars: true, show_avatars: false } );
		renderTab( { config: { enabled: true, my_account_avatar_upload: true } } );
		await waitFor( () => expect( screen.getByRole( 'checkbox', { name: 'Reader Profile Photos' } ) ).toBeDisabled() );
		expect( screen.getByRole( 'checkbox', { name: 'Reader Profile Photos' } ) ).not.toBeChecked();
		expect( screen.getByRole( 'checkbox', { name: 'Reader Profile Photos' } ) ).toHaveAccessibleDescription(
			"Readers can upload a photo to use wherever the site shows their avatar. While this is off, readers' photos are kept but hidden. Review uploads under Reader photos in the Media Library. Turn on Show Avatars in Settings > Discussion to use this."
		);
	} );

	it( 'skips the groups whose source is unavailable, and their requests', async () => {
		setGlobals( { has_memberships: false, can_use_billing_documents: false, emails: { dependencies: { newspackNewsletters: false } } } );
		const { wizardApiFetch } = renderTab();
		await waitFor( () => expect( screen.getByRole( 'heading', { name: 'Navigation' } ) ).toBeInTheDocument() );
		expect( wizardApiFetch ).not.toHaveBeenCalled();
		[ 'Newsletters Page', 'Subscriptions', 'Donations', 'Invoices and Statements' ].forEach( heading =>
			expect( screen.queryByRole( 'heading', { name: heading } ) ).not.toBeInTheDocument()
		);
	} );

	it( 'shows dependent newsletters fields only for the choice that needs them', async () => {
		renderTab();
		await waitFor( () => expect( screen.getByLabelText( 'Newsletters Page Title' ) ).toBeInTheDocument() );
		expect( screen.queryByLabelText( 'Subscribe Link URL' ) ).not.toBeInTheDocument();
		fireEvent.click( screen.getByRole( 'radio', { name: 'Landing page' } ) );
		expect( screen.getByLabelText( 'Subscribe Link URL' ) ).toBeInTheDocument();
	} );

	it( 'saves each change through the route that owns it, sending only what changed', async () => {
		const { wizardApiFetch, mergeConfig } = renderTab();
		await waitFor( () => expect( screen.getByLabelText( 'Invoice and Statement Footer' ) ).toHaveValue( 'Tax ID 123' ) );

		fireEvent.change( screen.getByRole( 'combobox', { name: 'Extra Links' } ), { target: { value: '7' } } );
		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Show Memberships Without a Subscription' } ) );
		fireEvent.change( screen.getByLabelText( 'Cancellation Message' ), { target: { value: 'Sorry to see you go.' } } );
		fireEvent.change( screen.getByLabelText( 'Newsletters Page Title' ), { target: { value: 'Pick your newsletters' } } );
		expect( screen.getByRole( 'button', { name: 'Save' } ) ).not.toHaveAttribute( 'aria-disabled' );

		await save();

		expect( wizardApiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( { path: AUDIENCE_MANAGEMENT, method: 'POST', data: { my_account_links_menu: '7' } } )
		);
		// Only the keys this tab sent go back into the shared config, so unsaved edits on the Configuration tab survive.
		expect( mergeConfig ).toHaveBeenCalledWith( { my_account_links_menu: '7' } );
		expect( wizardApiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( { path: CONTENT_GATING, method: 'POST', data: { show_on_subscription_tab: true } } )
		);
		expect( wizardApiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( { path: BILLING, method: 'POST', data: { cancel_message: 'Sorry to see you go.' } } )
		);
		expect( wizardApiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				path: NEWSLETTERS,
				method: 'POST',
				data: { newspack_newsletters_my_account_title: 'Pick your newsletters' },
			} )
		);
		expect( await screen.findByText( 'Settings saved.', VISIBLE ) ).toBeInTheDocument();
	} );

	it( 'shows alerts by default, and saves turning them off behind Save', async () => {
		const { wizardApiFetch, mergeConfig } = renderTab();
		const alerts = await screen.findByRole( 'checkbox', { name: 'Show Alerts' } );
		expect( alerts ).toBeChecked();
		expect( alerts ).toHaveAccessibleDescription(
			'When a payment fails or is due, or a card is about to expire, readers see a notice with a button to fix it. It sits at the top of every My Account page.'
		);

		fireEvent.click( alerts );
		expect( wizardApiFetch ).not.toHaveBeenCalledWith( expect.objectContaining( { method: 'POST' } ) );
		await save();

		expect( wizardApiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( { path: AUDIENCE_MANAGEMENT, method: 'POST', data: { my_account_alerts: false } } )
		);
		expect( mergeConfig ).toHaveBeenCalledWith( { my_account_alerts: false } );
	} );

	it( 'shows alerts as saved off', async () => {
		renderTab( { config: { enabled: true, my_account_alerts: false } } );
		expect( await screen.findByRole( 'checkbox', { name: 'Show Alerts' } ) ).not.toBeChecked();
	} );

	it( 'leaves the Overview off by default, and saves turning it on behind Save', async () => {
		const { wizardApiFetch, mergeConfig } = renderTab();
		const overview = await screen.findByRole( 'checkbox', { name: 'Show Overview' } );
		expect( overview ).not.toBeChecked();
		expect( overview ).toHaveAccessibleDescription(
			'My Account opens on a summary of each reader’s subscriptions, donations and newsletters. Account settings move to the end of the menu. The Overview shows payment problems even when Show Alerts is off.'
		);

		fireEvent.click( overview );
		expect( overview ).toBeChecked();
		expect( wizardApiFetch ).not.toHaveBeenCalledWith( expect.objectContaining( { method: 'POST' } ) );
		await save();

		expect( wizardApiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( { path: AUDIENCE_MANAGEMENT, method: 'POST', data: { my_account_overview: true } } )
		);
		expect( mergeConfig ).toHaveBeenCalledWith( { my_account_overview: true } );
		expect( await screen.findByText( 'Settings saved.', VISIBLE ) ).toBeInTheDocument();
	} );

	it( 'shows the Overview as saved on', async () => {
		renderTab( { config: { enabled: true, my_account_overview: true } } );
		expect( await screen.findByRole( 'checkbox', { name: 'Show Overview' } ) ).toBeChecked();
	} );

	it( 'turns the giving summary off with the tab’s single save', async () => {
		const { wizardApiFetch } = renderTab();
		const checkbox = await screen.findByRole( 'checkbox', { name: 'Show Giving Summary' } );
		await waitFor( () => expect( checkbox ).toBeChecked() );

		fireEvent.click( checkbox );
		expect( checkbox ).not.toBeChecked();
		await save();

		const posts = wizardApiFetch.mock.calls.filter( ( [ args ] ) => args.method === 'POST' );
		expect( posts ).toHaveLength( 1 );
		expect( posts[ 0 ][ 0 ] ).toEqual( expect.objectContaining( { path: BILLING, data: { giving_summary: false } } ) );
		expect( await screen.findByText( 'Settings saved.', VISIBLE ) ).toBeInTheDocument();
		expect( screen.getByRole( 'checkbox', { name: 'Show Giving Summary' } ) ).not.toBeChecked();
	} );

	it( 'turns donation statements off with the tab’s single save', async () => {
		const { wizardApiFetch } = renderTab();
		const checkbox = await screen.findByRole( 'checkbox', { name: 'Donation Statements' } );
		await waitFor( () => expect( checkbox ).toBeChecked() );

		fireEvent.click( checkbox );
		expect( checkbox ).not.toBeChecked();
		await save();

		const posts = wizardApiFetch.mock.calls.filter( ( [ args ] ) => args.method === 'POST' );
		expect( posts ).toHaveLength( 1 );
		expect( posts[ 0 ][ 0 ] ).toEqual( expect.objectContaining( { path: BILLING, data: { statements: false } } ) );
		expect( await screen.findByText( 'Settings saved.', VISIBLE ) ).toBeInTheDocument();
		expect( screen.getByRole( 'checkbox', { name: 'Donation Statements' } ) ).not.toBeChecked();
		expect( screen.getByRole( 'checkbox', { name: 'Show Giving Summary' } ) ).toBeChecked();
	} );

	it( 'leaves untouched sources alone', async () => {
		const { wizardApiFetch, mergeConfig } = renderTab();
		await waitFor( () => expect( screen.getByLabelText( 'Invoice and Statement Footer' ) ).toHaveValue( 'Tax ID 123' ) );

		fireEvent.change( screen.getByLabelText( 'Invoice and Statement Footer' ), { target: { value: 'Tax ID 456' } } );
		await save();

		expect( mergeConfig ).not.toHaveBeenCalled();
		const posts = wizardApiFetch.mock.calls.filter( ( [ args ] ) => args.method === 'POST' );
		expect( posts ).toHaveLength( 1 );
		expect( posts[ 0 ][ 0 ] ).toEqual( expect.objectContaining( { path: BILLING, data: { footer: 'Tax ID 456' } } ) );
		await waitFor( () => expect( screen.getByRole( 'button', { name: 'Save' } ) ).toHaveAttribute( 'aria-disabled', 'true' ) );
	} );

	it( 'sends one save request at a time, so concurrent option writes cannot drop each other', async () => {
		const { wizardApiFetch } = renderTab();
		await waitFor( () => expect( screen.getByLabelText( 'Invoice and Statement Footer' ) ).toHaveValue( 'Tax ID 123' ) );
		let finishBilling;
		wizardApiFetch.mockImplementationOnce( () => new Promise( resolve => ( finishBilling = resolve ) ) );

		fireEvent.change( screen.getByLabelText( 'Invoice and Statement Footer' ), { target: { value: 'Tax ID 456' } } );
		fireEvent.change( screen.getByLabelText( 'Newsletters Page Title' ), { target: { value: 'Pick your newsletters' } } );
		await save();

		const postedPaths = () => wizardApiFetch.mock.calls.filter( ( [ args ] ) => args.method === 'POST' ).map( ( [ args ] ) => args.path );
		expect( postedPaths() ).toEqual( [ BILLING ] );
		await act( async () => finishBilling( { ...BILLING_SETTINGS, footer: 'Tax ID 456' } ) );
		await waitFor( () => expect( postedPaths() ).toEqual( [ BILLING, NEWSLETTERS ] ) );
	} );

	it( 'keeps the edit and names the section when the only save fails', async () => {
		const { wizardApiFetch } = renderTab();
		await waitFor( () => expect( screen.getByLabelText( 'Invoice and Statement Footer' ) ).toHaveValue( 'Tax ID 123' ) );
		wizardApiFetch.mockImplementationOnce( () => Promise.reject( { message: 'The footer is too long.' } ) );

		fireEvent.change( screen.getByLabelText( 'Invoice and Statement Footer' ), { target: { value: 'Tax ID 456' } } );
		await save();

		expect( screen.getByText( 'Couldn’t save “Invoices and Statements”. The footer is too long. Try again.', VISIBLE ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'Invoice and Statement Footer' ) ).toHaveValue( 'Tax ID 456' );
		expect( screen.queryByText( 'Settings saved.', VISIBLE ) ).not.toBeInTheDocument();
	} );

	it( 'saves what it can when one section fails, and says which one did not save', async () => {
		const { wizardApiFetch } = renderTab();
		await waitFor( () => expect( screen.getByLabelText( 'Invoice and Statement Footer' ) ).toHaveValue( 'Tax ID 123' ) );
		wizardApiFetch.mockImplementationOnce( () => Promise.reject( { message: 'The message is too long.' } ) );

		fireEvent.change( screen.getByLabelText( 'Cancellation Message' ), { target: { value: 'Sorry to see you go.' } } );
		fireEvent.change( screen.getByLabelText( 'Newsletters Page Title' ), { target: { value: 'Pick your newsletters' } } );
		await save();

		const postedPaths = wizardApiFetch.mock.calls.filter( ( [ args ] ) => args.method === 'POST' ).map( ( [ args ] ) => args.path );
		expect( postedPaths ).toEqual( [ BILLING, NEWSLETTERS ] );
		expect(
			screen.getByText( 'Couldn’t save “Donations”. The message is too long. Your other changes were saved. Try again.', VISIBLE )
		).toBeInTheDocument();
		expect( screen.getByLabelText( 'Cancellation Message' ) ).toHaveValue( 'Sorry to see you go.' );
		expect( screen.getByLabelText( 'Newsletters Page Title' ) ).toHaveValue( 'Pick your newsletters' );
		expect( screen.getByRole( 'button', { name: 'Save' } ) ).not.toHaveAttribute( 'aria-disabled' );
		expect( screen.queryByText( 'Settings saved.', VISIBLE ) ).not.toBeInTheDocument();
	} );

	it( 'ends the server reason with a full stop before the retry line', async () => {
		const { wizardApiFetch } = renderTab();
		await waitFor( () => expect( screen.getByLabelText( 'Invoice and Statement Footer' ) ).toHaveValue( 'Tax ID 123' ) );
		wizardApiFetch.mockImplementationOnce( () => Promise.reject( { message: 'Invalid parameter(s): footer' } ) );

		fireEvent.change( screen.getByLabelText( 'Invoice and Statement Footer' ), { target: { value: 'Tax ID 456' } } );
		await save();

		expect(
			screen.getByText( 'Couldn’t save “Invoices and Statements”. Invalid parameter(s): footer. Try again.', VISIBLE )
		).toBeInTheDocument();
	} );

	it.each( [
		[ 'ends in a non-Latin full stop', 'フッターが長すぎます。', 'フッターが長すぎます。' ],
		[ 'ends in a stop inside a closing quote', 'Invalid value “footer.”', 'Invalid value “footer.”' ],
	] )( 'leaves a server reason that %s as it is', async ( name, reason, expected ) => {
		const { wizardApiFetch } = renderTab();
		await waitFor( () => expect( screen.getByLabelText( 'Invoice and Statement Footer' ) ).toHaveValue( 'Tax ID 123' ) );
		wizardApiFetch.mockImplementationOnce( () => Promise.reject( { message: reason } ) );

		fireEvent.change( screen.getByLabelText( 'Invoice and Statement Footer' ), { target: { value: 'Tax ID 456' } } );
		await save();

		expect( screen.getByText( `Couldn’t save “Invoices and Statements”. ${ expected } Try again.`, VISIBLE ) ).toBeInTheDocument();
	} );

	it( 'leaves out the server reason when more than one section fails', async () => {
		const { wizardApiFetch } = renderTab();
		await waitFor( () => expect( screen.getByLabelText( 'Invoice and Statement Footer' ) ).toHaveValue( 'Tax ID 123' ) );
		wizardApiFetch
			.mockImplementationOnce( () => Promise.reject( { message: 'Billing failed.' } ) )
			.mockImplementationOnce( () => Promise.reject( { message: 'Newsletters failed.' } ) );

		fireEvent.change( screen.getByLabelText( 'Invoice and Statement Footer' ), { target: { value: 'Tax ID 456' } } );
		fireEvent.change( screen.getByLabelText( 'Newsletters Page Title' ), { target: { value: 'Pick your newsletters' } } );
		await save();

		expect( screen.getByText( 'Couldn’t save “Newsletters Page” and “Invoices and Statements”. Try again.', VISIBLE ) ).toBeInTheDocument();
	} );

	it( 'says the reader settings could not be loaded instead of showing defaults', async () => {
		setGlobals( { can_use_reader_avatars: true } );
		renderTab( { config: {}, error: { message: 'Server error' } } );
		await waitFor( () => expect( screen.getByLabelText( 'Newsletters Page Title' ) ).toBeInTheDocument() );
		expect(
			screen.getByText( 'Couldn’t load “Sign In”, “Navigation”, and “Profile”. Reload the page to try again.', VISIBLE )
		).toBeInTheDocument();
		expect( screen.queryByRole( 'combobox', { name: 'Extra Links' } ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'checkbox', { name: 'Reader Profile Photos' } ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'radio', { name: 'Modal' } ) ).not.toBeInTheDocument();
	} );

	it( 'shows only its own save errors, not the wizard-wide error', async () => {
		renderTab( { error: { message: 'Could not save the Configuration tab.' } } );
		await waitFor( () => expect( screen.getByLabelText( 'Invoice and Statement Footer' ) ).toHaveValue( 'Tax ID 123' ) );
		expect( screen.queryByText( 'Could not save the Configuration tab.', VISIBLE ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'combobox', { name: 'Extra Links' } ) ).toBeInTheDocument();
		expect( screen.queryByText( /Couldn’t load/, VISIBLE ) ).not.toBeInTheDocument();
	} );

	it( 'says which section could not be loaded', async () => {
		const { wizardApiFetch } = renderTab( {}, { [ BILLING ]: 'fail' } );
		await waitFor( () => expect( screen.getByLabelText( 'Newsletters Page Title' ) ).toBeInTheDocument() );
		await waitFor( () =>
			expect(
				screen.getByText( 'Couldn’t load “Donations” and “Invoices and Statements”. Reload the page to try again.', VISIBLE )
			).toBeInTheDocument()
		);
		expect( wizardApiFetch ).toHaveBeenCalledWith( expect.objectContaining( { path: BILLING } ) );
		expect( screen.queryByRole( 'heading', { name: 'Donations' } ) ).not.toBeInTheDocument();
	} );
} );

describe( 'Audience > My Account tab: Sign In', () => {
	const pageConfig = { enabled: true, sign_in_display: 'page', sign_in_logo: 0, sign_in_image: 12, sign_in_image_position: 'left' };
	const savedImage = { id: 12, url: 'https://example.test/saved.jpg' };

	beforeEach( () =>
		setGlobals( { has_memberships: false, can_use_billing_documents: false, emails: { dependencies: { newspackNewsletters: false } } } )
	);

	afterEach( () => {
		delete global.wp;
	} );

	const mockMediaLibrary = attachment => {
		global.wp = {
			media: () => {
				let onSelect;
				return {
					on: ( event, handler ) => {
						onSelect = handler;
					},
					open: () => onSelect(),
					state: () => ( { get: () => ( { first: () => ( { toJSON: () => attachment } ) } ) } ),
				};
			},
		};
	};

	it( 'offers the modal or the page, and no images while the modal is chosen', async () => {
		renderTab();
		expect( await screen.findByRole( 'radio', { name: 'Modal' } ) ).toBeChecked();
		expect( screen.getByRole( 'radio', { name: 'Page' } ) ).not.toBeChecked();
		expect( screen.queryByRole( 'button', { name: 'Upload Logo' } ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'button', { name: 'Upload Image' } ) ).not.toBeInTheDocument();
	} );

	it( 'offers a logo and an image for the page, and saves the choice behind Save', async () => {
		const { wizardApiFetch, mergeConfig, setSignInMedia } = renderTab();
		fireEvent.click( await screen.findByRole( 'radio', { name: 'Page' } ) );
		expect( screen.getByRole( 'button', { name: 'Upload Logo' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Upload Image' } ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'radio', { name: 'Left' } ) ).not.toBeInTheDocument();
		expect( wizardApiFetch ).not.toHaveBeenCalledWith( expect.objectContaining( { method: 'POST' } ) );

		await save();

		expect( wizardApiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( { path: AUDIENCE_MANAGEMENT, method: 'POST', data: { sign_in_display: 'page' } } )
		);
		expect( mergeConfig ).toHaveBeenCalledWith( { sign_in_display: 'page' } );
		expect( setSignInMedia ).toHaveBeenCalledWith( SIGN_IN_MEDIA );
		expect( await screen.findByText( 'Settings saved.', VISIBLE ) ).toBeInTheDocument();
	} );

	it( 'offers the image position once an image is set', async () => {
		renderTab( { config: pageConfig, signInMedia: { logo: null, image: savedImage } } );
		expect( await screen.findByRole( 'button', { name: 'Remove Image' } ) ).toBeInTheDocument();
		expect( screen.getByRole( 'radio', { name: 'Left' } ) ).toBeChecked();
		expect( screen.getByRole( 'radio', { name: 'Right' } ) ).not.toBeChecked();
	} );

	it( 'saves the chosen image and position together', async () => {
		mockMediaLibrary( { id: 34, url: 'https://example.test/image.jpg' } );
		const { wizardApiFetch, mergeConfig } = renderTab( { config: { ...pageConfig, sign_in_image: 0, sign_in_image_position: 'right' } } );
		fireEvent.click( await screen.findByRole( 'button', { name: 'Upload Image' } ) );
		expect( screen.getByRole( 'radio', { name: 'Right' } ) ).toBeChecked();
		fireEvent.click( screen.getByRole( 'radio', { name: 'Left' } ) );

		await save();

		const data = { sign_in_image: 34, sign_in_image_position: 'left' };
		expect( wizardApiFetch ).toHaveBeenCalledWith( expect.objectContaining( { path: AUDIENCE_MANAGEMENT, method: 'POST', data } ) );
		expect( mergeConfig ).toHaveBeenCalledWith( data );
	} );

	it( 'saves 0 and hides the image position when the image is removed', async () => {
		const { wizardApiFetch } = renderTab( { config: pageConfig, signInMedia: { logo: null, image: savedImage } } );
		fireEvent.click( await screen.findByRole( 'button', { name: 'Remove Image' } ) );
		expect( screen.queryByRole( 'radio', { name: 'Left' } ) ).not.toBeInTheDocument();

		await save();

		expect( wizardApiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( { path: AUDIENCE_MANAGEMENT, method: 'POST', data: { sign_in_image: 0 } } )
		);
	} );

	it( 'hides the image position when the saved image no longer exists, and sends nothing', async () => {
		renderTab( { config: pageConfig } );
		expect( await screen.findByRole( 'button', { name: 'Upload Image' } ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'radio', { name: 'Left' } ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'button', { name: 'Save' } ) ).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	it( 'sends nothing when a choice is changed back', async () => {
		renderTab();
		fireEvent.click( await screen.findByRole( 'radio', { name: 'Page' } ) );
		expect( screen.getByRole( 'button', { name: 'Save' } ) ).not.toHaveAttribute( 'aria-disabled' );
		fireEvent.click( screen.getByRole( 'radio', { name: 'Modal' } ) );
		expect( screen.getByRole( 'button', { name: 'Save' } ) ).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	it( 'names the section when its save fails', async () => {
		const { wizardApiFetch } = renderTab();
		fireEvent.click( await screen.findByRole( 'radio', { name: 'Page' } ) );
		wizardApiFetch.mockImplementationOnce( () => Promise.reject( { message: 'Server error.' } ) );

		await save();

		expect( screen.getByText( 'Couldn’t save “Sign In”. Server error. Try again.', VISIBLE ) ).toBeInTheDocument();
		expect( screen.getByRole( 'radio', { name: 'Page' } ) ).toBeChecked();
	} );
} );
