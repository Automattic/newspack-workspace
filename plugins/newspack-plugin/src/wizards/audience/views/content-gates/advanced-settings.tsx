/**
 * Content Gate component.
 */

/**
 * WordPress dependencies.
 */
import { __, _x, sprintf } from '@wordpress/i18n';
import {
	Notice,
	SelectControl,
	TextControl,
	ToggleControl,
	__experimentalToggleGroupControl as ToggleGroupControl, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption, // eslint-disable-line @wordpress/no-unsafe-wp-apis
} from '@wordpress/components';
import { Stack } from '@wordpress/ui';
import { useDispatch } from '@wordpress/data';
import { decodeEntities } from '@wordpress/html-entities';
import { useEffect, useRef, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { Button, Modal } from '../../../../../packages/components/src';
import { useWizardData } from '../../../../../packages/components/src/wizard/store/utils';
import { WIZARD_STORE_NAMESPACE } from '../../../../../packages/components/src/wizard/store';
import { useWizardApiFetch } from '../../../hooks/use-wizard-api-fetch';
import { AUDIENCE_CONTENT_GATES_WIZARD_SLUG } from './consts';
import PaidAudiencesField from './paid-audiences-field';

// Modes come from PHP, where the same list backs the REST schema's enum and the
// storage sanitizer. Its labels are a fallback for a mode this screen has no short label for.
const feedRestrictionModes = window.newspackAudienceContentGates?.feed_restriction_modes || [];
// Truthy check because wp_localize_script() delivers this as '1'/'' rather than a boolean.
const governedByMemberships = !! window.newspackAudienceContentGates?.feeds_governed_by_memberships;
const commentRestrictionDefaultMessage = window.newspackAudienceContentGates?.comment_restriction_default_message || '';

/**
 * Options for the gate whose readers may comment. A saved gate that is no longer
 * published still gets an option, so the select shows what is saved rather than
 * reading as "anyone"; until it is fixed, nobody but staff can comment.
 */
const getCommentGateOptions = ( gates: Gate[], selectedGateId: number ) => {
	const options = [
		{ value: '0', label: __( 'Anyone the Discussion Settings allow', 'newspack-plugin' ) },
		...gates
			// Only a published gate decides who comments, as only a published gate restricts content.
			.filter( gate => gate.status === 'publish' )
			.map( gate => ( {
				value: String( gate.id ),
				label: decodeEntities( gate.title ) || `#${ gate.id }`,
			} ) ),
	];
	if ( selectedGateId && ! options.some( option => option.value === String( selectedGateId ) ) ) {
		options.push( {
			value: String( selectedGateId ),
			/* translators: %d: gate ID. */
			label: sprintf( __( 'Unpublished or deleted gate #%d (no reader can comment)', 'newspack-plugin' ), selectedGateId ),
		} );
	}
	return options;
};

// Not a stored mode: it stands for `restrict_feeds` being off, so one control covers both settings.
const FEED_MODE_OFF = 'off';

const getFeedModeLabel = ( mode: string ): string | undefined => {
	const labels: Record< string, string > = {
		[ FEED_MODE_OFF ]: __( 'Full article', 'newspack-plugin' ),
		truncate: __( 'Teaser only', 'newspack-plugin' ),
		exclude: _x( 'Remove', 'what feeds do with restricted articles', 'newspack-plugin' ),
	};
	return labels[ mode ] ?? feedRestrictionModes.find( ( option: { value: string; label: string } ) => option.value === mode )?.label;
};

const getFeedModeHelp = ( mode: string ): string | undefined => {
	const help: Record< string, string > = {
		[ FEED_MODE_OFF ]: __( 'Feeds show restricted articles in full, ignoring gate restrictions.', 'newspack-plugin' ),
		truncate: __( 'Feeds show only the teaser of restricted articles, as the site does.', 'newspack-plugin' ),
		exclude: __( 'Feeds leave restricted articles out completely, with no teaser.', 'newspack-plugin' ),
	};
	return help[ mode ];
};

// The Institutions tab owns the link text; posting the copy this modal read on open
// could write a stale value back over a newer one saved there.
const getOwnSettings = ( settings: Partial< AdvancedSettingsConfig > = {} ): Partial< AdvancedSettingsConfig > =>
	Object.fromEntries( Object.entries( settings ).filter( ( [ key ] ) => key !== 'institutional_access_text' ) );

const AdvancedSettings = ( { closeModal, showModal }: { closeModal: () => void; showModal: boolean } ) => {
	const wizardData = useWizardData( AUDIENCE_CONTENT_GATES_WIZARD_SLUG ) as ContentGatesWizardData;
	const initialConfig = getOwnSettings( wizardData?.config?.advanced_settings );
	const { wizardApiFetch, isFetching, resetError } = useWizardApiFetch( AUDIENCE_CONTENT_GATES_WIZARD_SLUG );
	const { addNotice, resetNotices, updateWizardSettings } = useDispatch( WIZARD_STORE_NAMESPACE );
	const [ config, setConfig ] = useState< Partial< AdvancedSettingsConfig > >( initialConfig );

	useEffect( () => {
		if ( showModal ) {
			setConfig( initialConfig );
		}
	}, [ showModal ] );

	const updateConfig = useRef< ( _config: Partial< AdvancedSettingsConfig > ) => void >( undefined );
	const handleUpdateConfig = ( _config: Partial< AdvancedSettingsConfig > ) => {
		if ( isFetching ) {
			return;
		}
		resetError();
		resetNotices();
		wizardApiFetch< AdvancedSettingsConfig >(
			{
				path: `/newspack/v1/wizard/${ AUDIENCE_CONTENT_GATES_WIZARD_SLUG }/settings`,
				method: 'POST',
				data: {
					advanced_settings: _config,
				},
			},
			{
				onSuccess: ( data: AdvancedSettingsConfig ) => {
					setConfig( _config );
					updateWizardSettings( {
						slug: AUDIENCE_CONTENT_GATES_WIZARD_SLUG,
						path: [ 'config', 'advanced_settings' ],
						value: data,
					} );
					addNotice( {
						message: __( 'Settings updated.', 'newspack-plugin' ),
						type: 'success',
						id: 'content-gates-advanced-settings-updated',
						actions: [
							{
								label: __( 'Undo', 'newspack-plugin' ),
								onClick: () => updateConfig.current?.( initialConfig ),
							},
						],
					} );
				},
				onError: ( fetchError: WizardApiErrorType ) => {
					addNotice( {
						message: decodeEntities( fetchError.message ),
						type: 'error',
						id: 'content-gates-advanced-settings-error',
					} );
				},
				onFinally: () => {
					closeModal();
				},
			}
		).catch( () => {} );
	};

	updateConfig.current = handleUpdateConfig;
	const whoCanCommentLabel = __( 'Who can comment', 'newspack-plugin' );
	const feedLockReason = window.newspackAudienceContentGates?.feed_restriction_lock_reason || '';
	const feedMode: string = ( config?.restrict_feeds && ( config?.feed_restriction_mode || feedRestrictionModes[ 0 ]?.value ) ) || FEED_MODE_OFF;
	return (
		showModal && (
			<Modal size="medium" title={ __( 'Advanced Settings', 'newspack-plugin' ) } onRequestClose={ closeModal }>
				<Stack direction="column" gap="xl" className="newspack-content-gates__stack">
					{ governedByMemberships && (
						<Notice status="warning" isDismissible={ false } spokenMessage="">
							{ sprintf(
								/* translators: %s: label of the "Who can comment" setting. */
								__(
									'WooCommerce Memberships is active on this site, so the feed setting and "%s" have no effect yet. Those two settings apply once Memberships is deactivated.',
									'newspack-plugin'
								),
								whoCanCommentLabel
							) }
						</Notice>
					) }
					{ feedRestrictionModes.length > 0 && (
						<ToggleGroupControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							isBlock
							label={ __( 'Restricted articles in feeds', 'newspack-plugin' ) }
							help={ feedLockReason || getFeedModeHelp( feedMode ) }
							value={ feedMode }
							onChange={ value =>
								setConfig(
									FEED_MODE_OFF === value
										? { ...config, restrict_feeds: false }
										: { ...config, restrict_feeds: true, feed_restriction_mode: value as FeedRestrictionMode }
								)
							}
						>
							{ [ FEED_MODE_OFF, ...feedRestrictionModes.map( ( { value }: { value: string } ) => value ) ].map( mode => (
								<ToggleGroupControlOption
									key={ mode }
									value={ mode }
									label={ getFeedModeLabel( mode ) ?? mode }
									disabled={ !! feedLockReason }
								/>
							) ) }
						</ToggleGroupControl>
					) }
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ whoCanCommentLabel }
						help={ __(
							'Limit commenting on every post to readers with access through a gate. Everyone else sees the message below instead of the comment form.',
							'newspack-plugin'
						) }
						value={ String( config?.comment_restriction_gate_id || 0 ) }
						options={ getCommentGateOptions( wizardData?.gates || [], config?.comment_restriction_gate_id || 0 ) }
						onChange={ ( value: string ) => setConfig( { ...config, comment_restriction_gate_id: parseInt( value, 10 ) || 0 } ) }
					/>
					{ !! config?.comment_restriction_gate_id && (
						<>
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __( 'Message for readers who cannot comment', 'newspack-plugin' ) }
								help={ __( 'Leave empty to use the default.', 'newspack-plugin' ) }
								placeholder={ commentRestrictionDefaultMessage }
								maxLength={ 200 }
								value={ config?.comment_restriction_message || '' }
								onChange={ ( value: string ) => setConfig( { ...config, comment_restriction_message: value } ) }
							/>
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __( 'Subscribe link', 'newspack-plugin' ) }
								help={ __( 'Shown after the message as "Subscribe now". Leave empty to show no link.', 'newspack-plugin' ) }
								type="url"
								value={ config?.comment_restriction_purchase_url || '' }
								onChange={ ( value: string ) => setConfig( { ...config, comment_restriction_purchase_url: value } ) }
							/>
						</>
					) }
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Require a first and last name to comment', 'newspack-plugin' ) }
						help={ __(
							'Signed-in readers comment under their first and last name instead of their display name. Readers add any missing name in the comment form, and readers with a different display name confirm their names once.',
							'newspack-plugin'
						) }
						checked={ !! config?.comment_require_full_name }
						onChange={ value => setConfig( { ...config, comment_require_full_name: value } ) }
					/>
					{ wizardData?.config?.has_newsletters && (
						<ToggleControl
							__nextHasNoMarginBottom
							label={ __( 'Bypass restrictions for newsletter links', 'newspack-plugin' ) }
							help={ __(
								'A link in a newsletter sent in the past 30 days opens the article it points to for one hour. Articles behind paid access open only from premium newsletters and newsletters for paying readers.',
								'newspack-plugin'
							) }
							checked={ config?.newsletter_link_bypass_enabled }
							onChange={ value =>
								setConfig( {
									...config,
									newsletter_link_bypass_enabled: value,
								} )
							}
						/>
					) }
					{ wizardData?.config?.has_newsletters && config?.newsletter_link_bypass_enabled && (
						<PaidAudiencesField
							audiences={ config?.newsletter_link_paid_audiences || [] }
							onChange={ value => setConfig( { ...config, newsletter_link_paid_audiences: value } ) }
						/>
					) }
					<Stack direction="row" gap="sm" justify="end">
						<Button variant="tertiary" disabled={ isFetching } onClick={ closeModal }>
							{ __( 'Cancel', 'newspack-plugin' ) }
						</Button>
						<Button
							variant="primary"
							disabled={
								isFetching || JSON.stringify( getOwnSettings( wizardData?.config?.advanced_settings ) ) === JSON.stringify( config )
							}
							loading={ isFetching }
							onClick={ () => updateConfig.current?.( config ) }
						>
							{ __( 'Save', 'newspack-plugin' ) }
						</Button>
					</Stack>
				</Stack>
			</Modal>
		)
	);
};

export default AdvancedSettings;
