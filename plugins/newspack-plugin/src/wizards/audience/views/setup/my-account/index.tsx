/* global newspackAudience */
/**
 * WordPress dependencies
 */
import { __, _x, sprintf } from '@wordpress/i18n';
import { createPortal, Fragment, useEffect, useState } from '@wordpress/element';
import { CheckboxControl, Notice, SelectControl, Snackbar, TextControl, TextareaControl } from '@wordpress/components';
import { Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { Button, Divider, SplitSection, useUnsavedChangesDialog, withWizardScreen } from '../../../../../../packages/components/src';
import WizardsTab from '../../../../wizards-tab';
import { formatList } from '../../../../utils';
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
	gift_subscriptions: boolean;
	gift_subscriptions_description: string;
	gift_subscriptions_offer_coupon: string;
	my_account_alerts: boolean;
	my_account_overview: boolean;
};

type MembershipsValues = {
	show_on_subscription_tab: boolean;
};

type BillingValues = {
	footer: string;
	cancel_message: string;
	giving_summary: boolean;
	statements: boolean;
	donations_for_everyone: boolean;
};

type NewslettersValues = Record< string, string >;

type SectionKey = 'navigation' | 'profile' | 'newsletters' | 'subscriptions' | 'donations' | 'invoices';

const SECTION_ORDER: SectionKey[] = [ 'navigation', 'profile', 'newsletters', 'subscriptions', 'donations', 'invoices' ];

const FIELD_SECTIONS: Record< string, SectionKey > = {
	my_account_drawer: 'navigation',
	my_account_links_menu: 'navigation',
	my_account_alerts: 'navigation',
	my_account_overview: 'navigation',
	my_account_avatar_upload: 'profile',
	gift_subscriptions: 'subscriptions',
	gift_subscriptions_description: 'subscriptions',
	gift_subscriptions_offer_coupon: 'subscriptions',
	cancel_message: 'donations',
	giving_summary: 'donations',
	statements: 'donations',
	donations_for_everyone: 'donations',
	footer: 'invoices',
};

type SaveFailure = {
	sections: SectionKey[];
	someSaved: boolean;
	message?: string;
};

const MyAccountScreen = withWizardScreen( ( { children }: { children?: React.ReactNode } ) => <>{ children }</> );

const toReaderActivationValues = ( config: Config ): ReaderActivationValues => ( {
	my_account_drawer: Boolean( config.my_account_drawer ),
	my_account_avatar_upload: Boolean( config.my_account_avatar_upload ),
	my_account_links_menu: config.my_account_links_menu || '',
	gift_subscriptions: Boolean( config.gift_subscriptions ),
	gift_subscriptions_description: config.gift_subscriptions_description || '',
	gift_subscriptions_offer_coupon: config.gift_subscriptions_offer_coupon || '',
	my_account_alerts: Boolean( config.my_account_alerts ?? true ),
	my_account_overview: Boolean( config.my_account_overview ),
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
	const configFailed = Boolean( error ) && config.enabled === undefined;

	const isBlockTheme = Boolean( newspackAudience.is_block_theme );
	const canUseReaderAvatars = Boolean( newspackAudience.can_use_reader_avatars );
	const showAvatars = Boolean( newspackAudience.show_avatars );
	const linksMenus = newspackAudience.my_account_links_menus || [];
	const hasMemberships = Boolean( newspackAudience.has_memberships );
	const showGiftSubscriptions = Boolean( newspackAudience.is_platform_wc );
	const giftUnavailableReason = newspackAudience.gift_unavailable_reason || '';
	const giftDescriptionDefault = newspackAudience.gift_description_default || '';
	const giftOfferCoupons = newspackAudience.gift_offer_coupons || [];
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
	const [ loadFailures, setLoadFailures ] = useState< SectionKey[] >( [] );
	const [ saveFailure, setSaveFailure ] = useState< SaveFailure | null >( null );
	const [ savedCount, setSavedCount ] = useState( 0 );

	const applyBilling = ( data: AudienceBillingData ) => {
		setBillingSaved( {
			footer: data.footer || '',
			cancel_message: data.cancel_message || '',
			giving_summary: data.giving_summary !== false,
			statements: data.statements !== false,
			donations_for_everyone: Boolean( data.donations_for_everyone ),
		} );
		setCancelMessageDefault( data.cancel_message_default || '' );
	};

	const applyNewsletters = ( response?: NewslettersWizardData ) => {
		const settings = pickNewslettersSettings( response );
		setNewslettersSettings( settings );
		setNewslettersSaved( settings.length ? toNewslettersValues( settings ) : null );
	};

	useEffect( () => {
		const load = ( path: string, sectionKeys: SectionKey[], apply: ( data: unknown ) => void ) => {
			setPending( count => count + 1 );
			wizardApiFetch( { path, quiet: true } )
				.then( apply )
				.catch( () => setLoadFailures( failed => [ ...failed, ...sectionKeys ] ) )
				.finally( () => setPending( count => count - 1 ) );
		};
		if ( hasMemberships ) {
			load( CONTENT_GATING_PATH, [ 'subscriptions' ], data =>
				setMembershipsSaved( { show_on_subscription_tab: Boolean( ( data as ContentGatingViewConfig ).show_on_subscription_tab ) } )
			);
		}
		if ( canUseBillingDocuments ) {
			load( BILLING_PATH, [ 'donations', 'invoices' ], data => applyBilling( data as AudienceBillingData ) );
		}
		if ( hasNewsletters ) {
			load( NEWSLETTERS_SETTINGS_PATH, [ 'newsletters' ], data => applyNewsletters( data as NewslettersWizardData ) );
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

	const sectionsOf = ( fields: object ) => Object.keys( fields ).map( key => FIELD_SECTIONS[ key ] );

	const save = async () => {
		setSaveFailure( null );
		setIsSaving( true );
		const steps: { sections: SectionKey[]; run: () => Promise< void > }[] = [];
		if ( hasFields( readerActivationChanges ) ) {
			steps.push( {
				sections: sectionsOf( readerActivationChanges ),
				run: async () => {
					const data = ( await wizardApiFetch( {
						path: AUDIENCE_MANAGEMENT_PATH,
						method: 'POST',
						quiet: true,
						data: readerActivationChanges,
					} ) ) as AudienceManagementResponse;
					mergeConfig(
						Object.fromEntries( Object.keys( readerActivationChanges ).map( key => [ key, data.config[ key as keyof Config ] ] ) )
					);
					setReaderActivationDraft( {} );
				},
			} );
		}
		if ( hasFields( membershipsChanges ) ) {
			steps.push( {
				sections: [ 'subscriptions' ],
				run: async () => {
					const data = await wizardApiFetch( { path: CONTENT_GATING_PATH, method: 'POST', quiet: true, data: membershipsChanges } );
					setMembershipsSaved( { show_on_subscription_tab: Boolean( ( data as ContentGatingViewConfig ).show_on_subscription_tab ) } );
					setMembershipsDraft( {} );
				},
			} );
		}
		if ( hasFields( billingChanges ) ) {
			steps.push( {
				sections: sectionsOf( billingChanges ),
				run: async () => {
					const data = await wizardApiFetch( { path: BILLING_PATH, method: 'POST', quiet: true, data: billingChanges } );
					applyBilling( data as AudienceBillingData );
					setBillingDraft( {} );
				},
			} );
		}
		if ( hasFields( newslettersChanges ) ) {
			steps.push( {
				sections: [ 'newsletters' ],
				run: async () => {
					const data = await wizardApiFetch( { path: NEWSLETTERS_SETTINGS_PATH, method: 'POST', quiet: true, data: newslettersChanges } );
					applyNewsletters( data as NewslettersWizardData );
					setNewslettersDraft( {} );
				},
			} );
		}
		const failedSections: SectionKey[] = [];
		let failedSteps = 0;
		let message: string | undefined;
		// One request at a time: concurrent option writes race on the object cache's `notoptions` entry, and a lost write reads back as unsaved.
		for ( const step of steps ) {
			try {
				await step.run();
			} catch ( fetchError ) {
				failedSteps++;
				failedSections.push( ...step.sections );
				message = message || ( fetchError as WpFetchError )?.message;
			}
		}
		setIsSaving( false );
		if ( failedSteps ) {
			setSaveFailure( { sections: failedSections, someSaved: failedSteps < steps.length, message: 1 === failedSteps ? message : undefined } );
		} else {
			setSavedCount( count => count + 1 );
		}
	};

	const { confirmDialog } = useUnsavedChangesDialog( { when: isDirty && ! isSaving } );

	const headerActions = (
		<Button variant="primary" onClick={ save } isBusy={ isSaving } disabled={ isBusy || ! isDirty } accessibleWhenDisabled>
			{ __( 'Save', 'newspack-plugin' ) }
		</Button>
	);

	const sections: { key: string; content: React.ReactNode }[] = [];

	if ( ! configFailed ) {
		sections.push( {
			key: 'navigation',
			content: (
				<SplitSection.Root>
					<SplitSection.Header
						title={ __( 'Navigation', 'newspack-plugin' ) }
						description={
							isBlockTheme
								? __(
										'Choose which page My Account starts on, which links its menu shows and whether it alerts readers to payment problems.',
										'newspack-plugin'
								  )
								: __(
										'Choose how readers open My Account, which page it starts on, which links its menu shows and whether it alerts them to payment problems.',
										'newspack-plugin'
								  )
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
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __( 'Show Overview', 'newspack-plugin' ) }
							help={ __(
								'My Account opens on a summary of each reader’s subscriptions, donations and newsletters. Account settings move to the end of the menu. The Overview shows payment problems even when Show Alerts is off.',
								'newspack-plugin'
							) }
							checked={ readerActivation.my_account_overview }
							onChange={ value => setReaderActivationDraft( draft => ( { ...draft, my_account_overview: value } ) ) }
							disabled={ isBusy }
						/>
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
						<CheckboxControl
							__nextHasNoMarginBottom
							label={ __( 'Show Alerts', 'newspack-plugin' ) }
							help={ __(
								'When a payment fails or is due, or a card is about to expire, readers see a notice with a button to fix it. It sits at the top of every My Account page and the side panel.',
								'newspack-plugin'
							) }
							checked={ readerActivation.my_account_alerts }
							onChange={ value => setReaderActivationDraft( draft => ( { ...draft, my_account_alerts: value } ) ) }
							disabled={ isBusy }
						/>
					</SplitSection.Content>
				</SplitSection.Root>
			),
		} );
	}

	if ( canUseReaderAvatars && ! configFailed ) {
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
							help={ [
								__(
									"Readers can upload a photo to use wherever the site shows their avatar. While this is off, readers' photos are kept but hidden. Review uploads under Reader photos in the Media Library.",
									'newspack-plugin'
								),
								! showAvatars && __( 'Turn on Show Avatars in Settings > Discussion to use this.', 'newspack-plugin' ),
							]
								.filter( Boolean )
								.join( ' ' ) }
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
							'Optional. Change the layout and wording of the Newsletters page in My Account, and where its subscribe link goes.',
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

	if ( memberships || ( showGiftSubscriptions && ! configFailed ) ) {
		sections.push( {
			key: 'subscriptions',
			content: (
				<SplitSection.Root>
					<SplitSection.Header
						title={ __( 'Subscriptions', 'newspack-plugin' ) }
						description={ __( 'Readers manage their subscriptions on the Subscriptions page in My Account.', 'newspack-plugin' ) }
					/>
					<SplitSection.Content>
						{ showGiftSubscriptions && ! configFailed && (
							<CheckboxControl
								__nextHasNoMarginBottom
								label={ __( 'Gift Subscriptions', 'newspack-plugin' ) }
								help={
									giftUnavailableReason ||
									__(
										'Let readers buy one billing period of a plan for someone else. They pay once, and the gift doesn’t renew.',
										'newspack-plugin'
									)
								}
								checked={ ! giftUnavailableReason && readerActivation.gift_subscriptions }
								onChange={ value => setReaderActivationDraft( draft => ( { ...draft, gift_subscriptions: value } ) ) }
								disabled={ isBusy || Boolean( giftUnavailableReason ) }
							/>
						) }
						{ showGiftSubscriptions && ! configFailed && ! giftUnavailableReason && readerActivation.gift_subscriptions && (
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __( 'Gift Invitation', 'newspack-plugin' ) }
								help={ __(
									'Shown to readers under “Give a subscription” in My Account. Plain text only. Leave empty to use the default.',
									'newspack-plugin'
								) }
								placeholder={ giftDescriptionDefault }
								value={ readerActivation.gift_subscriptions_description }
								onChange={ value => setReaderActivationDraft( draft => ( { ...draft, gift_subscriptions_description: value } ) ) }
								disabled={ isBusy }
							/>
						) }
						{ showGiftSubscriptions && ! configFailed && ! giftUnavailableReason && readerActivation.gift_subscriptions && (
							<SelectControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __( 'Gift Ending Offer', 'newspack-plugin' ) }
								help={ __(
									'A coupon that helps recipients keep reading. They see its discount as their gift ends, and it applies when they subscribe.',
									'newspack-plugin'
								) }
								options={ [ { value: '', label: __( 'None', 'newspack-plugin' ) }, ...giftOfferCoupons ] }
								value={
									giftOfferCoupons.some( coupon => coupon.value === readerActivation.gift_subscriptions_offer_coupon )
										? readerActivation.gift_subscriptions_offer_coupon
										: ''
								}
								onChange={ value => setReaderActivationDraft( draft => ( { ...draft, gift_subscriptions_offer_coupon: value } ) ) }
								disabled={ isBusy }
							/>
						) }
						{ memberships && (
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
						) }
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
								'Show donors what they’ve given, and choose how you thank them before they cancel a recurring donation.',
								'newspack-plugin'
							) }
						/>
						<SplitSection.Content>
							<CheckboxControl
								__nextHasNoMarginBottom
								label={ __( 'Show Donations to Every Reader', 'newspack-plugin' ) }
								help={ __(
									'Readers who haven’t donated yet see the Donations page with a Donate button. When this is off, only donors see the page.',
									'newspack-plugin'
								) }
								checked={ billing.donations_for_everyone }
								onChange={ value => setBillingDraft( draft => ( { ...draft, donations_for_everyone: value } ) ) }
								disabled={ isBusy }
							/>
							<CheckboxControl
								__nextHasNoMarginBottom
								label={ __( 'Show Giving Summary', 'newspack-plugin' ) }
								help={ __( 'Shows donors their total giving at the top of the Donations page.', 'newspack-plugin' ) }
								checked={ billing.giving_summary }
								onChange={ value => setBillingDraft( draft => ( { ...draft, giving_summary: value } ) ) }
								disabled={ isBusy }
							/>
							<CheckboxControl
								__nextHasNoMarginBottom
								label={ __( 'Donation Statements', 'newspack-plugin' ) }
								help={ __(
									'Donors can print a statement of their donations for a year or for all time, and get an email each January linking to last year’s. While this is off, donors see no statements in My Account and get no January email. Invoices for each donation stay available.',
									'newspack-plugin'
								) }
								checked={ billing.statements }
								onChange={ value => setBillingDraft( draft => ( { ...draft, statements: value } ) ) }
								disabled={ isBusy }
							/>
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
								'Readers can print an invoice for each donation, plus statements when Donation Statements is on.',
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

	const sectionTitles: Record< SectionKey, string > = {
		navigation: __( 'Navigation', 'newspack-plugin' ),
		profile: __( 'Profile', 'newspack-plugin' ),
		newsletters: __( 'Newsletters Page', 'newspack-plugin' ),
		subscriptions: __( 'Subscriptions', 'newspack-plugin' ),
		donations: __( 'Donations', 'newspack-plugin' ),
		invoices: __( 'Invoices and Statements', 'newspack-plugin' ),
	};
	const listSections = ( keys: SectionKey[] ) =>
		formatList(
			SECTION_ORDER.filter( key => keys.includes( key ) ).map( key =>
				sprintf(
					/* translators: %s: name of a settings section, quoted so it reads as one name in a list. Use your language's quotation marks. */
					_x( '“%s”', 'settings section name in a list', 'newspack-plugin' ),
					sectionTitles[ key ]
				)
			)
		);
	const unloadedSections: SectionKey[] = configFailed
		? [ 'navigation', ...( canUseReaderAvatars ? ( [ 'profile' ] as SectionKey[] ) : [] ), ...loadFailures ]
		: loadFailures;

	const reason = saveFailure?.message?.trim();
	const saveFailureText = saveFailure
		? [
				sprintf(
					/* translators: %s: names of the settings sections that weren't saved. */
					__( 'Couldn’t save %s.', 'newspack-plugin' ),
					listSections( saveFailure.sections )
				),
				reason &&
					( /[\p{Sentence_Terminal}…]["'”’»)\]]*$/u.test( reason )
						? reason
						: sprintf(
								/* translators: %s: a server error message that has no closing punctuation. */
								_x( '%s.', 'server error reason as a sentence', 'newspack-plugin' ),
								reason
						  ) ),
				saveFailure.someSaved && __( 'Your other changes were saved.', 'newspack-plugin' ),
				__( 'Try again.', 'newspack-plugin' ),
		  ]
				.filter( Boolean )
				.join( ' ' )
		: '';

	return (
		<MyAccountScreen
			{ ...props }
			subHeaderText={ __( 'Choose what signed-in readers see in My Account.', 'newspack-plugin' ) }
			headerActions={ headerActions }
		>
			{ confirmDialog }
			<WizardsTab isFetching={ isBusy }>
				<Stack direction="column" gap="2xl">
					{ unloadedSections.length > 0 && (
						<Notice status="error" isDismissible={ false } politeness="polite">
							{ sprintf(
								/* translators: %s: names of the settings sections that couldn't be loaded. */
								__( 'Couldn’t load %s. Reload the page to try again.', 'newspack-plugin' ),
								listSections( unloadedSections )
							) }
						</Notice>
					) }
					{ saveFailure && (
						<Notice status="error" isDismissible={ false }>
							{ saveFailureText }
						</Notice>
					) }
					{ sections[ 0 ]?.content }
				</Stack>
				{ sections.slice( 1 ).map( section => (
					<Fragment key={ section.key }>
						<Divider alignment="full-width" variant="tertiary" />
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
