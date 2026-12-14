/**
 * External dependencies
 */
import classNames from 'classnames';
import { hooks } from 'newspack-components';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { useState, useEffect, Fragment } from '@wordpress/element';
import {
	CheckboxControl,
	PanelBody,
	ExternalLink,
	Placeholder,
	Spinner,
	SelectControl,
	ToggleControl,
	Toolbar,
	TextControl,
	Button,
	Notice,
} from '@wordpress/components';
import { BlockControls, ColorPaletteControl, InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { isEmpty, pick } from 'lodash';
import { Icon, formatListBullets, grid } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { getMigratedAmount, getMinimumDonation, toggleManualMode } from '../utils';
import type { DonationSettings, DonationFrequencySlug, DonationAmountsArray, EditState, EditProps } from '../types';
import TierBasedLayout from './TierBasedLayout';
import FrequencyBasedLayout from './FrequencyBasedLayout';
import { AmountValueInput } from './components';
import { FREQUENCIES, FREQUENCY_SLUGS, LAYOUT_OPTIONS, DISABLED_IN_TIERS_BASED_LAYOUT_TIER_INDEX } from '../consts';
import RedirectAfterSuccess from '../../../components/redirect-after-success';

const TIER_LABELS = [ __( 'Low-tier', 'newspack-plugin' ), __( 'Mid-tier', 'newspack-plugin' ), __( 'High-tier', 'newspack-plugin' ) ];

// Placeholders for the keys the settings fetch fills in. They are a complete
// EditState so every read is defined even if the fetch fails or returns a
// partial payload; the loading and error guards below mean they never reach
// the rendered output.
const INITIAL_SETTINGS: EditState = {
	amounts: {
		once: [ 0, 0, 0, 0 ],
		month: [ 0, 0, 0, 0 ],
		year: [ 0, 0, 0, 0 ],
	},
	currencySymbol: '$',
	tiered: false,
	disabledFrequencies: { once: false, month: false, year: false },
	minimumDonation: 5,
	platform: '',
};

const Edit = ( { attributes, setAttributes }: EditProps ) => {
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( '' );

	const [ settings, setSettings ] = hooks.useObjectState< EditState >( INITIAL_SETTINGS );

	interface AudienceDonations {
		donation_data: DonationSettings;
	}

	useEffect( () => {
		apiFetch< AudienceDonations >( {
			path: '/newspack/v1/wizard/newspack-audience-donations',
		} )
			.then( ( { donation_data: donationSettings }: AudienceDonations ) => {
				setSettings( {
					amounts: donationSettings.amounts,
					currencySymbol: donationSettings.currencySymbol,
					tiered: donationSettings.tiered,
					disabledFrequencies: donationSettings.disabledFrequencies,
					minimumDonation: donationSettings.minimumDonation,
					platform: donationSettings.platform,
				} );

				if ( isEmpty( attributes.disabledFrequencies ) ) {
					setAttributes( { disabledFrequencies: donationSettings.disabledFrequencies } );
				}

				// Migrate old attributes.
				if ( isEmpty( attributes.amounts ) && attributes.suggestedAmounts && attributes.suggestedAmounts.length ) {
					const untieredAmount = attributes.suggestedAmountUntiered || donationSettings.amounts.month[ 3 ];
					setAttributes( {
						suggestedAmounts: undefined,
						suggestedAmountUntiered: undefined,
						amounts: {
							once: getMigratedAmount( 'once', attributes.suggestedAmounts, untieredAmount ),
							month: getMigratedAmount( 'month', attributes.suggestedAmounts, untieredAmount ),
							year: getMigratedAmount( 'year', attributes.suggestedAmounts, untieredAmount ),
						},
					} );
				} else {
					setAttributes( { amounts: { ...donationSettings.amounts, ...attributes.amounts } } );
				}
			} )
			// apiFetch rejects with the REST error object, not a string — take its
			// message so the error Placeholder below actually renders.
			.catch( ( e: { message?: string } ) => setError( e?.message || __( 'Could not fetch the donation settings.', 'newspack-plugin' ) ) )
			.finally( () => setIsLoading( false ) );
	}, [] );

	const blockProps = useBlockProps();
	if ( error.length ) {
		return (
			<div { ...blockProps }>
				<Placeholder icon="warning" label={ __( 'Error', 'newspack-plugin' ) } instructions={ error }>
					<ExternalLink href="/wp-admin/admin.php?page=newspack-audience#/payment">
						{ __( 'Go to checkout & payment settings to troubleshoot.', 'newspack-plugin' ) }
					</ExternalLink>
				</Placeholder>
			</div>
		);
	}

	if ( settings.platform === 'other' ) {
		return (
			<div { ...blockProps }>
				<Placeholder
					icon="warning"
					label={ __( 'The Donate block will not be rendered.', 'newspack-plugin' ) }
					instructions={ __( 'The Reader Revenue platform is set to "other".', 'newspack-plugin' ) }
				>
					<ExternalLink href="/wp-admin/admin.php?page=newspack-audience#/payment">
						{ __( 'Go to checkout & payment settings to update the platform.', 'newspack-plugin' ) }
					</ExternalLink>
				</Placeholder>
			</div>
		);
	}

	if ( isLoading ) {
		return (
			<div { ...blockProps }>
				<Placeholder icon={ <Spinner /> } className="component-placeholder__align-center" />
			</div>
		);
	}

	const canUseNameYourPrice = window?.newspack_blocks_data?.can_use_name_your_price;
	const isManual = attributes.manual && canUseNameYourPrice;
	const isTiered = isManual ? attributes.tiered : settings.tiered;
	const isTierBasedLayoutEnabled = isTiered && attributes.layoutOption === 'tiers';
	const tierLayoutStyle = attributes.tierStyle;
	const hasRecaptcha = window?.newspack_blocks_data?.has_recaptcha;
	const supportsRecaptcha = window?.newspack_blocks_data?.supports_recaptcha;
	const recaptchaURL = window?.newspack_blocks_data?.recaptcha_url || '';

	const amounts = isManual ? attributes.amounts : settings.amounts;

	const availableFrequencies = FREQUENCY_SLUGS.filter( slug =>
		isManual ? ! attributes.disabledFrequencies[ slug ] : ! settings.disabledFrequencies[ slug ]
	);

	let className = attributes?.className || '';
	// Editor bug – initially, the default style is selected, but the class not applied.
	if ( className.indexOf( 'is-style' ) === -1 ) {
		className += ' is-style-default';
	}
	if ( ! canUseNameYourPrice ) {
		className += ' wpbnbd--nyp-disabled';
	}
	const getWrapperClassNames = ( classes: string[] = [] ) =>
		classNames(
			classes,
			className,
			'wpbnbd',
			`wpbnbd--${ isTierBasedLayoutEnabled ? 'tiers-based' : 'frequency-based' }`,
			`wpbnbd--platform-${ settings.platform }`,
			`wpbnbd-frequencies--${ availableFrequencies.length }`,
			isTierBasedLayoutEnabled && `wpbnbd--tier-style-${ tierLayoutStyle }`,
			window.newspackIsBlockTheme && 'wpbnbd--site-theme'
		);

	const tiersLayoutControls = [
		{
			icon: <Icon icon={ grid } />,
			title: __( 'Grid View', 'newspack-plugin' ),
			onClick: () => setAttributes( { tierStyle: 'grid' } ),
			isActive: attributes.tierStyle === 'grid',
		},
		{
			icon: <Icon icon={ formatListBullets } />,
			title: __( 'List View', 'newspack-plugin' ),
			onClick: () => setAttributes( { tierStyle: 'list' } ),
			isActive: attributes.tierStyle === 'list',
		},
	];

	// The front end uses a manual block's own minimum, or the site-wide one when it has none.
	const siteMinimumDonation = getMinimumDonation( settings.minimumDonation );
	const minimumDonation = ( isManual ? getMinimumDonation( attributes.minimumDonation ) : undefined ) ?? siteMinimumDonation ?? 0;
	const displayedAmounts = { ...amounts };
	( Object.keys( amounts ) as DonationFrequencySlug[] ).forEach( frequency => {
		const amountsWithMinimum = amounts[ frequency ].map( amount => Math.max( amount, minimumDonation ) ) as DonationAmountsArray;
		displayedAmounts[ frequency ] = amountsWithMinimum;
	} );

	const componentProps = {
		attributes,
		amounts,
		minimumDonation,
		availableFrequencies,
		settings,
		setAttributes,
		setSettings,
	};

	const renderMinAmountWarning = () => (
		<p className="components-frequency-donations__error">
			{ sprintf(
				// translators: %1$s: currency symbol, %2$d: minimum donation amount.
				__( 'Warning: suggested donations should be at least the minimum donation amount (%1$s%2$d).', 'newspack-plugin' ),
				settings.currencySymbol,
				minimumDonation
			) }
		</p>
	);

	return (
		<Fragment>
			<InspectorControls>
				<PanelBody title={ __( 'Layout', 'newspack-plugin' ) }>
					{ canUseNameYourPrice && (
						<div className="newspack-blocks-donate__layout-selector">
							{ LAYOUT_OPTIONS.map( ( { label, key } ) => {
								const isSelected = key === 'tiers' ? isTierBasedLayoutEnabled : ! isTierBasedLayoutEnabled;
								return (
									<Button
										key={ key }
										variant={ isSelected ? 'primary' : 'secondary' }
										isPressed={ isSelected }
										onClick={ () => setAttributes( { layoutOption: key } ) }
										aria-current={ isSelected }
										disabled={ key === 'tiers' && ! isTiered }
									>
										{ label }
									</Button>
								);
							} ) }
						</div>
					) }
					{ canUseNameYourPrice && ! isTiered && (
						<Notice isDismissible={ false } className="newspack-blocks-donate__notice">
							{ __( 'Tiers layout is disabled if the block is set to render untiered.', 'newspack-plugin' ) }
						</Notice>
					) }
					<SelectControl
						label={ __( 'Default Tab', 'newspack-plugin' ) }
						value={ attributes.defaultFrequency }
						options={ availableFrequencies.map( key => ( {
							label: FREQUENCIES[ key ],
							value: key,
						} ) ) }
						onChange={ ( defaultFrequency: DonationFrequencySlug ) => setAttributes( { defaultFrequency } ) }
					/>
				</PanelBody>
				{ canUseNameYourPrice && (
					<PanelBody title={ __( 'Suggested Donations', 'newspack-plugin' ) }>
						<ToggleControl
							checked={ Boolean( isManual ) }
							onChange={ () => setAttributes( toggleManualMode( attributes.manual ) ) }
							label={ __( 'Configure manually', 'newspack-plugin' ) }
						/>
						{ isManual ? (
							<>
								<ToggleControl
									checked={ Boolean( isTiered ) }
									onChange={ () => setAttributes( { tiered: ! attributes.tiered } ) }
									label={ __( 'Tiered', 'newspack-plugin' ) }
								/>
								{ isTiered ? (
									<>
										<div className="components-frequency-donations">
											{ FREQUENCY_SLUGS.map( ( frequency: DonationFrequencySlug ) => {
												const isFrequencyDisabled = attributes.disabledFrequencies[ frequency ];
												const disabledDisplayedFrequencyCount = Object.values(
													pick( attributes.disabledFrequencies, FREQUENCY_SLUGS )
												).filter( Boolean ).length;
												const isOnlyOneFrequencyActive = FREQUENCY_SLUGS.length - disabledDisplayedFrequencyCount === 1;
												return (
													<Fragment key={ frequency }>
														<CheckboxControl
															label={ FREQUENCIES[ frequency ] }
															checked={ ! isFrequencyDisabled }
															disabled={ ! isFrequencyDisabled && isOnlyOneFrequencyActive }
															onChange={ () => {
																setAttributes( {
																	disabledFrequencies: {
																		...attributes.disabledFrequencies,
																		[ frequency ]: ! isFrequencyDisabled,
																	},
																} );
															} }
														/>
														{ ! isFrequencyDisabled && (
															<div className="wp-block-newspack-blocks-donate__panel-inputs">
																{ amounts[ frequency ].reduce(
																	( acc: boolean, suggestedAmount: number ) =>
																		! suggestedAmount || suggestedAmount < minimumDonation ? true : acc,
																	false
																) && renderMinAmountWarning() }

																{ amounts[ frequency ].map( ( suggestedAmount, tierIndex ) => {
																	// The "Other" tier is no longer customizable and should always render empty for tiered layout.
																	if ( tierIndex === 3 ) {
																		return null;
																	}
																	return (
																		<AmountValueInput
																			ignoreMinimumAmount
																			{ ...componentProps }
																			key={ `amount-${ frequency }-${ tierIndex }` }
																			frequencySlug={ frequency }
																			tierIndex={ tierIndex }
																			label={ TIER_LABELS[ tierIndex ] }
																			id={ `${ frequency }-${ tierIndex }-amount` }
																			disabled={
																				isTierBasedLayoutEnabled &&
																				tierIndex === DISABLED_IN_TIERS_BASED_LAYOUT_TIER_INDEX
																			}
																		/>
																	);
																} ) }
															</div>
														) }
													</Fragment>
												);
											} ) }
										</div>
									</>
								) : (
									<div className="components-frequency-donations">
										<div className="wp-block-newspack-blocks-donate__panel-inputs">
											{ FREQUENCY_SLUGS.reduce(
												( acc: boolean, frequencySlug: DonationFrequencySlug ) =>
													! amounts[ frequencySlug ][ 3 ] || amounts[ frequencySlug ][ 3 ] < minimumDonation ? true : acc,
												false
											) && renderMinAmountWarning() }

											{ FREQUENCY_SLUGS.map( ( frequencySlug: DonationFrequencySlug ) => (
												<AmountValueInput
													ignoreMinimumAmount
													{ ...componentProps }
													key={ frequencySlug }
													frequencySlug={ frequencySlug }
													tierIndex={ 3 }
													label={ FREQUENCIES[ frequencySlug ] }
													id={ `${ frequencySlug }-${ 3 }-amount` }
												/>
											) ) }
										</div>
									</div>
								) }
								<TextControl
									className="components-frequency-donations__minimum-donation"
									type="number"
									label={ __( 'Minimum donation', 'newspack-plugin' ) }
									help={ __( 'Leave empty to use the site-wide minimum donation.', 'newspack-plugin' ) }
									min={ 1 }
									placeholder={ siteMinimumDonation === undefined ? undefined : String( siteMinimumDonation ) }
									onChange={ ( value: string ) => setAttributes( { minimumDonation: getMinimumDonation( value ) } ) }
									value={ attributes.minimumDonation ?? '' }
								/>
							</>
						) : (
							<p>
								{ __(
									'The Donate Block allows you to collect donations from readers. The fields are automatically defined based on your donation settings.',
									'newspack-plugin'
								) }
								<br />
								<br />
								<ExternalLink href="/wp-admin/admin.php?page=newspack-audience-donations">
									{ __( 'Edit donation settings', 'newspack-plugin' ) }
								</ExternalLink>
							</p>
						) }
					</PanelBody>
				) }
				<PanelBody title={ __( 'Styling', 'newspack-plugin' ) } initialOpen={ false }>
					<ColorPaletteControl
						value={ attributes.buttonColor }
						onChange={ ( buttonColor: string ) => setAttributes( { buttonColor } ) }
						label={ __( 'Button Color', 'newspack-plugin' ) }
					/>
				</PanelBody>
				{ settings.platform === 'nrh' && (
					<PanelBody title={ __( 'RevEngine Settings', 'newspack-plugin' ) } initialOpen={ false }>
						<TextControl
							label={ __( 'Campaign ID', 'newspack-plugin' ) }
							value={ attributes.campaign || '' }
							onChange={ ( value: string ) =>
								setAttributes( {
									campaign: value,
								} )
							}
						/>
					</PanelBody>
				) }
				{ supportsRecaptcha && (
					<PanelBody title={ __( 'Spam protection', 'newspack' ) }>
						<p>
							{ sprintf(
								// translators: %s is either 'enabled' or 'disabled'.
								__( 'reCAPTCHA is currently %s.', 'newspack' ),
								hasRecaptcha ? __( 'enabled', 'newspack' ) : __( 'disabled', 'newspack' )
							) }
						</p>
						{ ! hasRecaptcha && (
							<p>
								{ __(
									"It's highly recommended that you enable reCAPTCHA protection to prevent spambots from using this form!",
									'newspack'
								) }
							</p>
						) }
						<p>
							<a href={ recaptchaURL }>{ __( 'Configure your reCAPTCHA settings.', 'newspack' ) }</a>
						</p>
					</PanelBody>
				) }
				<PanelBody title={ __( 'After purchase', 'newspack-plugin' ) }>
					<RedirectAfterSuccess setAttributes={ setAttributes } attributes={ attributes } />
				</PanelBody>
			</InspectorControls>
			{ isTierBasedLayoutEnabled && (
				<BlockControls>
					{ /* @ts-expect-error -- From newspack-blocks, which typed @wordpress/components as any; Toolbar still accepts controls at runtime. */ }
					<Toolbar controls={ tiersLayoutControls } />
				</BlockControls>
			) }
			{ isTierBasedLayoutEnabled ? (
				<div { ...blockProps } className={ classNames( blockProps.className, getWrapperClassNames() ) }>
					<TierBasedLayout { ...componentProps } amounts={ displayedAmounts } />
				</div>
			) : (
				<div { ...blockProps } className={ classNames( blockProps.className, getWrapperClassNames( [ isTiered ? 'tiered' : 'untiered' ] ) ) }>
					<FrequencyBasedLayout
						isTiered={ isTiered }
						canUseNameYourPrice={ canUseNameYourPrice }
						{ ...componentProps }
						amounts={ displayedAmounts }
					/>
				</div>
			) }
		</Fragment>
	);
};

export default Edit;
