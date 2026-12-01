/* global newspackAudience */
/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { createPortal, Fragment, useEffect, useState } from '@wordpress/element';
import { CheckboxControl, Notice, SelectControl, Snackbar, TextareaControl } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { Button, Divider, SplitSection, useUnsavedChangesDialog, withWizardScreen } from '../../../../../../packages/components/src';
import WizardsTab from '../../../../wizards-tab';
import NewslettersPageFields from '../../../../newsletters/views/settings/my-account-fields';
import type { NewslettersSetting, NewslettersWizardData } from '../../../../newsletters/types';

const AUDIENCE_MANAGEMENT_PATH = '/newspack/v1/wizard/newspack-audience/audience-management';
const CONTENT_GATING_PATH = '/newspack/v1/wizard/newspack-audience/content-gating';
const BILLING_PATH = '/newspack/v1/wizard/newspack-audience-donations/billing';
const NEWSLETTERS_SETTINGS_PATH = '/newspack/v1/wizard/newspack-newsletters/settings';
const NEWSLETTERS_GROUP = 'my_account';

type ReaderActivationValues = {
	my_account_drawer: boolean;
	my_account_avatar_upload: boolean;
	my_account_links_menu: string;
};

type MembershipsValues = {
	show_on_subscription_tab: boolean;
};

type BillingValues = {
	footer: string;
	cancel_message: string;
};

type NewslettersValues = Record< string, string >;

const MyAccountScreen = withWizardScreen( ( { children }: { children?: React.ReactNode } ) => <>{ children }</> );

const toReaderActivationValues = ( config: Config ): ReaderActivationValues => ( {
	my_account_drawer: Boolean( config.my_account_drawer ),
	my_account_avatar_upload: Boolean( config.my_account_avatar_upload ),
	my_account_links_menu: config.my_account_links_menu || '',
} );

const toNewslettersValues = ( settings: NewslettersSetting[] ): NewslettersValues =>
	Object.fromEntries(
		settings.map( setting => [
			setting.key,
			setting.value === false || setting.value === null || setting.value === undefined ? '' : String( setting.value ),
		] )
	);

const pickNewslettersSettings = ( response?: NewslettersWizardData ): NewslettersSetting[] =>
	Object.values( response?.settings || {} ).filter( setting => setting.group === NEWSLETTERS_GROUP );

/**
 * The draft's fields whose value differs from the saved one.
 */
function changedFields< T extends object >( draft: Partial< T >, saved: T | null ): Partial< T > {
	if ( ! saved ) {
		return {};
	}
	return Object.fromEntries( Object.entries( draft ).filter( ( [ key, value ] ) => value !== saved[ key as keyof T ] ) ) as Partial< T >;
}

const hasFields = ( fields: object ) => Object.keys( fields ).length > 0;

export default function MyAccount( props: AudienceSetupSharedProps ) {
	const { config, mergeConfig, wizardApiFetch, inFlight, error } = props;

	const isBlockTheme = Boolean( newspackAudience.is_block_theme );
	const canUseReaderAvatars = Boolean( newspackAudience.can_use_reader_avatars );
	const showAvatars = Boolean( newspackAudience.show_avatars );
	const linksMenus = newspackAudience.my_account_links_menus || [];
	const hasMemberships = Boolean( newspackAudience.has_memberships );
	const canUseBillingDocuments = Boolean( newspackAudience.can_use_billing_documents );
	const hasNewsletters = Boolean( newspackAudience.emails?.dependencies?.newspackNewsletters );

	const readerActivationSaved = toReaderActivationValues( config );
	const [ readerActivationDraft, setReaderActivationDraft ] = useState< Partial< ReaderActivationValues > >( {} );

	const [ membershipsSaved, setMembershipsSaved ] = useState< MembershipsValues | null >( null );
	const [ membershipsDraft, setMembershipsDraft ] = useState< Partial< MembershipsValues > >( {} );

	const [ billingSaved, setBillingSaved ] = useState< BillingValues | null >( null );
	const [ billingDraft, setBillingDraft ] = useState< Partial< BillingValues > >( {} );
	const [ cancelMessageDefault, setCancelMessageDefault ] = useState( '' );

	const [ newslettersSettings, setNewslettersSettings ] = useState< NewslettersSetting[] >( [] );
	const [ newslettersSaved, setNewslettersSaved ] = useState< NewslettersValues | null >( null );
	const [ newslettersDraft, setNewslettersDraft ] = useState< NewslettersValues >( {} );

	const [ pending, setPending ] = useState( 0 );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ loadError, setLoadError ] = useState< WpFetchError | null >( null );
	const [ saveError, setSaveError ] = useState< WpFetchError | null >( null );
	const [ savedCount, setSavedCount ] = useState( 0 );

	const applyBilling = ( data: AudienceBillingData ) => {
		setBillingSaved( { footer: data.footer || '', cancel_message: data.cancel_message || '' } );
		setCancelMessageDefault( data.cancel_message_default || '' );
	};

	const applyNewsletters = ( response?: NewslettersWizardData ) => {
		const settings = pickNewslettersSettings( response );
		setNewslettersSettings( settings );
		setNewslettersSaved( settings.length ? toNewslettersValues( settings ) : null );
	};

	useEffect( () => {
		const load = ( path: string, apply: ( data: unknown ) => void ) => {
			setPending( count => count + 1 );
			wizardApiFetch( { path, quiet: true } )
				.then( apply )
				.catch( setLoadError )
				.finally( () => setPending( count => count - 1 ) );
		};
		if ( hasMemberships ) {
			load( CONTENT_GATING_PATH, data =>
				setMembershipsSaved( { show_on_subscription_tab: Boolean( ( data as ContentGatingViewConfig ).show_on_subscription_tab ) } )
			);
		}
		if ( canUseBillingDocuments ) {
			load( BILLING_PATH, data => applyBilling( data as AudienceBillingData ) );
		}
		if ( hasNewsletters ) {
			load( NEWSLETTERS_SETTINGS_PATH, data => applyNewsletters( data as NewslettersWizardData ) );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const readerActivation = { ...readerActivationSaved, ...readerActivationDraft };
	const memberships = membershipsSaved ? { ...membershipsSaved, ...membershipsDraft } : null;
	const billing = billingSaved ? { ...billingSaved, ...billingDraft } : null;
	const newsletters = newslettersSaved ? { ...newslettersSaved, ...newslettersDraft } : null;

	const readerActivationChanges = changedFields( readerActivationDraft, readerActivationSaved );
	const membershipsChanges = changedFields( membershipsDraft, membershipsSaved );
	const billingChanges = changedFields( billingDraft, billingSaved );
	const newslettersChanges = changedFields( newslettersDraft, newslettersSaved );

	const isDirty = [ readerActivationChanges, membershipsChanges, billingChanges, newslettersChanges ].some( hasFields );
	const isBusy = isSaving || inFlight || pending > 0;

	const save = async () => {
		setSaveError( null );
		setIsSaving( true );
		const failures: WpFetchError[] = [];
		const steps: ( () => Promise< void > )[] = [];
		if ( hasFields( readerActivationChanges ) ) {
			steps.push( async () => {
				const data = ( await wizardApiFetch( {
					path: AUDIENCE_MANAGEMENT_PATH,
					method: 'POST',
					quiet: true,
					data: readerActivationChanges,
				} ) ) as AudienceManagementResponse;
				mergeConfig( Object.fromEntries( Object.keys( readerActivationChanges ).map( key => [ key, data.config[ key as keyof Config ] ] ) ) );
				setReaderActivationDraft( {} );
			} );
		}
		if ( hasFields( membershipsChanges ) ) {
			steps.push( async () => {
				const data = await wizardApiFetch( { path: CONTENT_GATING_PATH, method: 'POST', quiet: true, data: membershipsChanges } );
				setMembershipsSaved( { show_on_subscription_tab: Boolean( ( data as ContentGatingViewConfig ).show_on_subscription_tab ) } );
				setMembershipsDraft( {} );
			} );
		}
		if ( hasFields( billingChanges ) ) {
			steps.push( async () => {
				const data = await wizardApiFetch( { path: BILLING_PATH, method: 'POST', quiet: true, data: billingChanges } );
				applyBilling( data as AudienceBillingData );
				setBillingDraft( {} );
			} );
		}
		if ( hasFields( newslettersChanges ) ) {
			steps.push( async () => {
				const data = await wizardApiFetch( { path: NEWSLETTERS_SETTINGS_PATH, method: 'POST', quiet: true, data: newslettersChanges } );
				applyNewsletters( data as NewslettersWizardData );
				setNewslettersDraft( {} );
			} );
		}
		// One request at a time: concurrent option writes race on the object cache's `notoptions` entry, and a lost write reads back as unsaved.
		for ( const step of steps ) {
			try {
				await step();
			} catch ( fetchError ) {
				failures.push( fetchError as WpFetchError );
			}
		}
		setIsSaving( false );
		const shownError = failures.find( failure => failure.message );
		if ( shownError ) {
			setSaveError( shownError );
		} else if ( ! failures.length ) {
			setSavedCount( count => count + 1 );
		}
	};

	const { confirmDialog } = useUnsavedChangesDialog( { when: isDirty && ! isSaving } );

	const headerActions = (
		<Button variant="primary" onClick={ save } isBusy={ isSaving } disabled={ isBusy || ! isDirty }>
			{ __( 'Save', 'newspack-plugin' ) }
		</Button>
	);

	const sections: { key: string; content: React.ReactNode }[] = [
		{
			key: 'navigation',
			content: (
				<SplitSection.Root>
					<SplitSection.Header
						title={ __( 'Navigation', 'newspack-plugin' ) }
						description={
							isBlockTheme
								? __( 'Add your own links to the My Account menu.', 'newspack-plugin' )
								: __( 'How readers open My Account, and the extra links it shows.', 'newspack-plugin' )
						}
					/>
					<SplitSection.Content>
						{ ! isBlockTheme && (
							<CheckboxControl
								__nextHasNoMarginBottom
								label={ __( 'Open in a Side Panel', 'newspack-plugin' ) }
								help={ __(
									'When signed-in readers select My Account, their account links open in a side panel instead of the My Account page.',
									'newspack-plugin'
								) }
								checked={ readerActivation.my_account_drawer }
								onChange={ value => setReaderActivationDraft( draft => ( { ...draft, my_account_drawer: value } ) ) }
								disabled={ isBusy }
							/>
						) }
						<SelectControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __( 'Extra Links', 'newspack-plugin' ) }
							help={ __( 'Pick a menu. Readers see its links above Sign out.', 'newspack-plugin' ) }
							value={
								linksMenus.some( menu => menu.value === readerActivation.my_account_links_menu )
									? readerActivation.my_account_links_menu
									: ''
							}
							options={ [ { value: '', label: __( 'None', 'newspack-plugin' ) }, ...linksMenus ] }
							onChange={ value => setReaderActivationDraft( draft => ( { ...draft, my_account_links_menu: value } ) ) }
							disabled={ isBusy }
						/>
					</SplitSection.Content>
				</SplitSection.Root>
			),
		},
	];

	if ( canUseReaderAvatars ) {
		sections.push( {
			key: 'profile',
			content: (
				<SplitSection.Root>
					<SplitSection.Header
						title={ __( 'Profile', 'newspack-plugin' ) }
						description={ __( 'Options for the Account settings page, where readers edit their name and email.', 'newspack-plugin' ) }
					/>
					<SplitSection.Content>
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __( 'Reader Profile Photos', 'newspack-plugin' ) }
							help={
								showAvatars
									? __(
											"Readers can upload a photo to use wherever the site shows their avatar. While this is off, readers' photos are kept but hidden. Review uploads under Reader photos in the Media Library.",
											'newspack-plugin'
									  )
									: __( 'Turn on Show Avatars in Settings > Discussion to use this.', 'newspack-plugin' )
							}
							checked={ showAvatars && readerActivation.my_account_avatar_upload }
							onChange={ value => setReaderActivationDraft( draft => ( { ...draft, my_account_avatar_upload: value } ) ) }
							disabled={ isBusy || ! showAvatars }
						/>
					</SplitSection.Content>
				</SplitSection.Root>
			),
		} );
	}

	if ( newsletters && newslettersSettings.length ) {
		sections.push( {
			key: 'newsletters',
			content: (
				<SplitSection.Root>
					<SplitSection.Header
						title={ __( 'Newsletters Page', 'newspack-plugin' ) }
						description={ __(
							'Optional. Change the wording readers see on this page and where its subscribe link goes.',
							'newspack-plugin'
						) }
					/>
					<SplitSection.Content>
						<NewslettersPageFields
							settings={ newslettersSettings }
							values={ newsletters }
							onChange={ ( key, value ) => setNewslettersDraft( draft => ( { ...draft, [ key ]: value } ) ) }
							disabled={ isBusy }
						/>
					</SplitSection.Content>
				</SplitSection.Root>
			),
		} );
	}

	if ( memberships ) {
		sections.push( {
			key: 'subscriptions',
			content: (
				<SplitSection.Root>
					<SplitSection.Header
						title={ __( 'Subscriptions', 'newspack-plugin' ) }
						description={ __( 'Readers review and manage their subscriptions here.', 'newspack-plugin' ) }
					/>
					<SplitSection.Content>
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __( 'Show Memberships Without a Subscription', 'newspack-plugin' ) }
							help={ __(
								'Lists memberships with no active subscription, so readers can still see details such as expiration dates.',
								'newspack-plugin'
							) }
							checked={ memberships.show_on_subscription_tab }
							onChange={ value => setMembershipsDraft( { show_on_subscription_tab: value } ) }
							disabled={ isBusy }
						/>
					</SplitSection.Content>
				</SplitSection.Root>
			),
		} );
	}

	if ( billing ) {
		sections.push(
			{
				key: 'donations',
				content: (
					<SplitSection.Root>
						<SplitSection.Header
							title={ __( 'Donations', 'newspack-plugin' ) }
							description={ __(
								'Readers see a thank-you message before they cancel a recurring donation. Replace the default with your own.',
								'newspack-plugin'
							) }
						/>
						<SplitSection.Content>
							<TextareaControl
								__nextHasNoMarginBottom
								label={ __( 'Cancellation Message', 'newspack-plugin' ) }
								help={ __( 'Plain text only. Leave empty to use the default message.', 'newspack-plugin' ) }
								placeholder={ cancelMessageDefault }
								value={ billing.cancel_message }
								onChange={ value => setBillingDraft( draft => ( { ...draft, cancel_message: value } ) ) }
								disabled={ isBusy }
								rows={ 3 }
							/>
						</SplitSection.Content>
					</SplitSection.Root>
				),
			},
			{
				key: 'invoices',
				content: (
					<SplitSection.Root>
						<SplitSection.Header
							title={ __( 'Invoices and Statements', 'newspack-plugin' ) }
							description={ __(
								'Readers can print an invoice for each donation and a statement of their donations for any year.',
								'newspack-plugin'
							) }
						/>
						<SplitSection.Content>
							<TextareaControl
								__nextHasNoMarginBottom
								label={ __( 'Invoice and Statement Footer', 'newspack-plugin' ) }
								help={ __(
									'Shown at the bottom of invoices and statements. Use it for details such as your tax ID, or a statement that no goods or services were provided in exchange for a donation.',
									'newspack-plugin'
								) }
								value={ billing.footer }
								onChange={ value => setBillingDraft( draft => ( { ...draft, footer: value } ) ) }
								disabled={ isBusy }
								rows={ 4 }
							/>
						</SplitSection.Content>
					</SplitSection.Root>
				),
			}
		);
	}

	const shownError = saveError || error || null;

	return (
		<MyAccountScreen
			{ ...props }
			subHeaderText={ __( 'Choose what signed-in readers see in My Account.', 'newspack-plugin' ) }
			headerActions={ headerActions }
		>
			{ confirmDialog }
			<WizardsTab isFetching={ isBusy }>
				{ loadError && (
					<Notice status="error" isDismissible={ false } politeness="polite">
						{ loadError.message || __( 'Something went wrong.', 'newspack-plugin' ) }
					</Notice>
				) }
				{ shownError && (
					<Notice status="error" isDismissible={ false }>
						{ shownError.message || __( 'Something went wrong.', 'newspack-plugin' ) }
					</Notice>
				) }
				{ sections.map( ( section, index ) => (
					<Fragment key={ section.key }>
						{ index > 0 && <Divider alignment="full-width" variant="tertiary" /> }
						{ section.content }
					</Fragment>
				) ) }
			</WizardsTab>
			{ savedCount > 0 &&
				createPortal(
					<div className="newspack-wizard__snackbar-list">
						<Snackbar key={ savedCount } onRemove={ () => setSavedCount( 0 ) }>
							{ __( 'Settings saved.', 'newspack-plugin' ) }
						</Snackbar>
					</div>,
					document.body
				) }
		</MyAccountScreen>
	);
}
