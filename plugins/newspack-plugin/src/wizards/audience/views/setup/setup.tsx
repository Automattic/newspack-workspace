/* global newspackAudience */
/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { ExternalLink, RangeControl, SelectControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import {
	ActionCard,
	Button,
	Card,
	Grid,
	Notice,
	Divider,
	PluginInstaller,
	SectionHeader,
	TextControl,
	Waiting,
	withWizardScreen,
} from '../../../../../packages/components/src';
import WizardsTab from '../../../wizards-tab';
import Prerequisite from '../../components/prerequisite';
import { HANDOFF_KEY } from '../../../../../packages/components/src/consts';
import SortableNewsletterListControl from '../../../../../packages/components/src/sortable-newsletter-list-control';
import Salesforce from '../../components/salesforce';

export default withWizardScreen< AudienceSetupSharedProps >(
	( {
		config,
		fetchConfig,
		updateConfig,
		getSharedProps,
		saveConfig,
		prerequisites,
		requiredPlugins,
		error,
		inFlight,
		platform,
		onChangePlatform,
		verificationRequiredByGates = [],
	}: AudienceSetupSharedProps ) => {
		const [ allReady, setAllReady ] = useState( false );
		const [ missingPlugins, setMissingPlugins ] = useState< string[] >( [] );

		// Verification gets force-enabled (toggle disabled, value pinned ON) when any
		// published content gate uses Registered Access + Require Verification. The
		// list is supplied by the GET /audience-management response so we don't have
		// to re-fetch on every render.
		const isVerificationForcedOn = verificationRequiredByGates.length > 0;

		useEffect( () => {
			window.scrollTo( 0, 0 );
			// Clear the handoff when the component mounts.
			window.localStorage.removeItem( HANDOFF_KEY );
		}, [] );

		useEffect( () => {
			const missing = prerequisites
				? Object.keys( prerequisites ).reduce< string[] >( ( acc, slug ) => {
						const prerequisite = prerequisites[ slug ];
						if ( prerequisite.plugins ) {
							for ( const pluginSlug in prerequisite.plugins ) {
								if ( ! prerequisite.plugins[ pluginSlug ] ) {
									acc.push( pluginSlug );
								}
							}
						}
						return acc;
				  }, [] )
				: [];

			// Surface the selected platform's required plugins that aren't installed yet,
			// so missing ones are presented here even if the chooser's install didn't finish.
			for ( const pluginSlug in requiredPlugins ) {
				if ( ! requiredPlugins[ pluginSlug ] && ! missing.includes( pluginSlug ) ) {
					missing.push( pluginSlug );
				}
			}

			setMissingPlugins( missing );
			// Derive readiness from the freshly-computed list, not the (stale) missingPlugins state.
			setAllReady( Boolean( ! missing.length && prerequisites && Object.keys( prerequisites ).every( key => prerequisites[ key ]?.active ) ) );
		}, [ prerequisites, requiredPlugins ] );

		const hasNewsletters = Boolean( prerequisites?.esp?.plugins?.[ 'newspack-newsletters' ] );
		const myAccountLinksMenus = newspackAudience.my_account_links_menus || [];
		const showAvatars = Boolean( newspackAudience.show_avatars );
		const canUseReaderAvatars = Boolean( newspackAudience.can_use_reader_avatars );

		return (
			<WizardsTab
				title={ __( 'Audience Management', 'newspack-plugin' ) }
				description={
					<>
						{ __(
							"Newspack's Audience Management system is a set of features that aim to increase reader loyalty, promote engagement, and drive revenue. ",
							'newspack-plugin'
						) }
						<ExternalLink href={ 'https://help.newspack.com/engagement/audience-management-system' }>
							{ __( 'Learn more', 'newspack-plugin' ) }
						</ExternalLink>
					</>
				}
			>
				{ error && <Notice noticeText={ error?.message || __( 'Something went wrong.', 'newspack-plugin' ) } isError /> }
				{ onChangePlatform && (
					<ActionCard
						isMedium
						title={ __( 'Reader Revenue Platform', 'newspack-plugin' ) }
						description={ ( () => {
							const labels = {
								wc: __( 'Newspack', 'newspack-plugin' ),
								nrh: __( 'RevEngine', 'newspack-plugin' ),
								other: __( 'Other', 'newspack-plugin' ),
							};
							return labels[ platform as keyof typeof labels ] || __( 'Not set', 'newspack-plugin' );
						} )() }
						actionText={ __( 'Change', 'newspack-plugin' ) }
						onClick={ onChangePlatform }
					/>
				) }
				{ 0 < missingPlugins.length && (
					<Notice
						noticeText={ __( 'The following plugins are recommended for full Audience Management functionality.', 'newspack-plugin' ) }
						isWarning
					/>
				) }
				{ 0 === missingPlugins.length && prerequisites && ! allReady && (
					<Notice noticeText={ __( 'Some recommended settings are not yet configured.', 'newspack-plugin' ) } isWarning />
				) }
				{ ! prerequisites && (
					<>
						<Waiting isLeft />
						{ __( 'Fetching status…', 'newspack-plugin' ) }
					</>
				) }
				{ 0 < missingPlugins.length && prerequisites && (
					<PluginInstaller plugins={ missingPlugins } withoutFooterButton onStatus={ ( { complete } ) => complete && fetchConfig() } />
				) }
				{ prerequisites &&
					Object.keys( prerequisites ).map( key => (
						<Prerequisite
							key={ key }
							config={ config }
							getSharedProps={ getSharedProps }
							inFlight={ inFlight }
							prerequisite={ prerequisites[ key ] }
							fetchConfig={ fetchConfig }
							saveConfig={ saveConfig }
						/>
					) ) }
				{ config.enabled && (
					<Card noBorder>
						<Divider alignment="full-width" variant="tertiary" />
						<ActionCard
							title={ __( 'Verify new reader accounts', 'newspack-plugin' ) }
							description={ __(
								'Ask readers to verify their accounts with an OTP code when registering a new account with an email address.',
								'newspack-plugin'
							) }
							isMedium
							toggleChecked={ isVerificationForcedOn || Boolean( config.verify_new_reader_accounts ) }
							toggleOnChange={ value => updateConfig( 'verify_new_reader_accounts', value ) }
							disabled={ isVerificationForcedOn || inFlight }
						>
							{ isVerificationForcedOn && (
								<Notice
									isWarning
									noticeText={
										<>
											{ __( 'Verification is required by at least one published content gate: ', 'newspack-plugin' ) }
											{ verificationRequiredByGates.map( ( gate, index ) => (
												<span key={ gate.id }>
													<ExternalLink href={ gate.edit_url }>{ gate.title }</ExternalLink>
													{ index < verificationRequiredByGates.length - 1 ? ', ' : '' }
												</span>
											) ) }
										</>
									}
								/>
							) }
						</ActionCard>
						{ hasNewsletters && (
							<ActionCard
								title={ __( 'Present newsletter signup after checkout and registration', 'newspack-plugin' ) }
								description={ __(
									'Ask readers to sign up for newsletters after creating an account or completing a purchase.',
									'newspack-plugin'
								) }
								hasGreyHeader={ config.use_custom_lists }
								isMedium
								toggleChecked={ config.use_custom_lists }
								toggleOnChange={ value => updateConfig( 'use_custom_lists', value ) }
							>
								{ config.use_custom_lists && (
									<Grid columns={ 4 }>
										<SortableNewsletterListControl
											lists={ newspackAudience.available_newsletter_lists! }
											selected={ config.newsletter_lists }
											onChange={ selected => updateConfig( 'newsletter_lists', selected ) }
										/>
										<RangeControl
											min={ 1 }
											max={ 10 }
											initialPosition={ 2 }
											label={ __( 'Initial list size', 'newspack-plugin' ) }
											help={ __(
												'Number of newsletters initially visible during signup. Additional newsletters will be hidden behind a "See all" button.',
												'newspack-plugin'
											) }
											// RangeControl discards any value that isn't `typeof 'number'` and
											// falls back to initialPosition, so coerce: options saved to the
											// database read back as numeric strings once the cache is cold.
											value={ parseInt( String( config.newsletter_list_initial_size ) ) || undefined }
											onChange={ value => updateConfig( 'newsletter_list_initial_size', parseInt( String( value ) ) ) }
										/>
									</Grid>
								) }
							</ActionCard>
						) }

						<ActionCard
							title={ __( 'Use My Account login screen for OAuth clients', 'newspack-plugin' ) }
							description={ __(
								'Allow OAuth clients to redirect to the My Account login screen instead of the default WordPress login screen. Might require additional configuration.',
								'newspack-plugin'
							) }
							isMedium
							toggleChecked={ config.oauth_redirect_to_ras }
							toggleOnChange={ value => updateConfig( 'oauth_redirect_to_ras', value ) }
						/>

						{ ! newspackAudience.is_block_theme && (
							<ActionCard
								title={ __( 'My Account Side Panel', 'newspack-plugin' ) }
								description={ __(
									'When signed-in readers select My Account, their account links open in a side panel instead of the My Account page.',
									'newspack-plugin'
								) }
								isMedium
								toggleChecked={ Boolean( config.my_account_drawer ) }
								toggleOnChange={ value => updateConfig( 'my_account_drawer', value ) }
							/>
						) }

						{ canUseReaderAvatars && (
							<ActionCard
								title={ __( 'Reader Profile Photos', 'newspack-plugin' ) }
								description={
									showAvatars
										? __(
												"Let readers upload a photo in My Account to use wherever the site shows their avatar. While this is off, readers' photos are kept but hidden. Review uploads under Reader photos in the Media Library.",
												'newspack-plugin'
										  )
										: __( 'Turn on Show Avatars in Settings > Discussion to use this.', 'newspack-plugin' )
								}
								isMedium
								disabled={ ! showAvatars }
								toggleChecked={ showAvatars && Boolean( config.my_account_avatar_upload ) }
								toggleOnChange={ value => updateConfig( 'my_account_avatar_upload', value ) }
							/>
						) }

						<Grid columns={ 2 }>
							<SelectControl
								__next40pxDefaultSize
								label={ __( 'My Account Links', 'newspack-plugin' ) }
								help={ __( "Readers see this menu's links in My Account, above Sign out.", 'newspack-plugin' ) }
								value={
									myAccountLinksMenus.some( menu => menu.value === config.my_account_links_menu )
										? config.my_account_links_menu
										: ''
								}
								options={ [ { value: '', label: __( 'None', 'newspack-plugin' ) }, ...myAccountLinksMenus ] }
								onChange={ value => updateConfig( 'my_account_links_menu', value ) }
							/>
						</Grid>

						{ hasNewsletters && (
							<>
								<Divider alignment="full-width" variant="tertiary" />

								<SectionHeader
									title={ __( 'Email Service Provider (ESP) Advanced Settings', 'newspack-plugin' ) }
									description={ __( 'Settings for Newspack Newsletters integration.', 'newspack-plugin' ) }
								/>
								<TextControl
									label={ __( 'Newsletter subscription text on registration', 'newspack-plugin' ) }
									help={ __( 'The text to display while subscribing to newsletters from the sign-in modal.', 'newspack-plugin' ) }
									{ ...getSharedProps( 'newsletters_label', 'text' ) }
								/>
							</>
						) }
						<div className="newspack-buttons-card">
							<Button
								isPrimary
								onClick={ () => {
									saveConfig( {
										newsletters_label: config.newsletters_label, // TODO: Deprecate this in favor of user input via the prompt copy wizard.
										mailchimp_audience_id: config.mailchimp_audience_id,
										mailchimp_reader_default_status: config.mailchimp_reader_default_status,
										active_campaign_master_list: config.active_campaign_master_list,
										constant_contact_list_id: config.constant_contact_list_id,
										use_custom_lists: config.use_custom_lists,
										newsletter_lists: config.newsletter_lists,
										newsletter_list_initial_size: config.newsletter_list_initial_size,
										oauth_redirect_to_ras: config.oauth_redirect_to_ras,
										my_account_links_menu: config.my_account_links_menu,
										my_account_drawer: config.my_account_drawer,
										my_account_avatar_upload: config.my_account_avatar_upload,
										verify_new_reader_accounts: config.verify_new_reader_accounts,
										sync_esp: config.sync_esp,
										sync_esp_delete: config.sync_esp_delete,
										metadata_fields: config.metadata_fields,
										metadata_prefix: config.metadata_prefix,
										woocommerce_registration_required: config.woocommerce_registration_required,
										woocommerce_checkout_privacy_policy_text: config.woocommerce_checkout_privacy_policy_text,
										woocommerce_enable_subscription_confirmation: config.woocommerce_enable_subscription_confirmation,
										woocommerce_subscription_confirmation_text: config.woocommerce_subscription_confirmation_text,
										woocommerce_enable_terms_confirmation: config.woocommerce_enable_terms_confirmation,
										woocommerce_terms_confirmation_text: config.woocommerce_terms_confirmation_text,
										woocommerce_terms_confirmation_url: config.woocommerce_terms_confirmation_url,
										woocommerce_post_checkout_success_text: config.woocommerce_post_checkout_success_text,
										woocommerce_post_checkout_registration_success_text:
											config.woocommerce_post_checkout_registration_success_text,
									} );
								} }
								disabled={ inFlight }
							>
								{ __( 'Save Settings', 'newspack-plugin' ) }
							</Button>
						</div>
					</Card>
				) }
				{ newspackAudience.can_use_salesforce && (
					<Card noBorder>
						<Divider alignment="full-width" variant="tertiary" />
						<Salesforce />
					</Card>
				) }
			</WizardsTab>
		);
	}
);
