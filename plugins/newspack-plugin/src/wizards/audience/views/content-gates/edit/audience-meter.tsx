/**
 * One audience's section of the Metering settings page: the free views they get, and
 * the banner that counts them down.
 */

/**
 * WordPress dependencies.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	BaseControl,
	Notice,
	__experimentalNumberControl as NumberControl, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControl as ToggleGroupControl, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption, // eslint-disable-line @wordpress/no-unsafe-wp-apis
} from '@wordpress/components';
import { Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { SelectControl, SplitSection, TextControl } from '../../../../../../packages/components/src';
import BannerStyleControl, { getBannerPreviewProps } from '../../../components/banner-style';
import { hasOwnMeter, isGateMetered, sharesTheSiteMeter } from '../utils';

type MeterPeriod = SiteMeterConfig[ 'anonymous_period' ];

interface AudienceMeterProps {
	audience: MeterAudience;
	gates: Gate[];
	/** The allowances as currently edited. */
	siteMeter: SiteMeterConfig;
	/** The allowances as last saved. */
	savedSiteMeter?: SiteMeterConfig;
	onSiteMeterChange: ( value: Partial< SiteMeterConfig > ) => void;
	/** This audience's banner, as currently edited. */
	countdown: MeteringCountdownConfig;
	onCountdownChange: ( value: Partial< MeteringCountdownConfig > ) => void;
}

const getAudienceCopy = ( audience: MeterAudience ) =>
	audience === 'anonymous'
		? {
				title: __( 'Signed-out readers', 'newspack-plugin' ),
				description: __( 'Readers who are not signed in.', 'newspack-plugin' ),
				previewHelp: __( 'Shown as a signed-out reader sees it.', 'newspack-plugin' ),
				noFreeViews: __(
					'Signed-out readers get 0 free views, so every gate sharing this allowance gates them on their first view, the same as turning metering off.',
					'newspack-plugin'
				),
				nothingToCount: __(
					'No active gate grants signed-out readers free views, so this banner has nothing to count down and will not appear.',
					'newspack-plugin'
				),
		  }
		: {
				title: __( 'Signed-in readers', 'newspack-plugin' ),
				description: __( 'Readers with an account who have not subscribed.', 'newspack-plugin' ),
				previewHelp: __( 'Shown as a signed-in reader sees it.', 'newspack-plugin' ),
				noFreeViews: __(
					'Signed-in readers get 0 free views, so every gate sharing this allowance gates them on their first view, the same as turning metering off.',
					'newspack-plugin'
				),
				nothingToCount: __(
					'No active gate grants signed-in readers free views, so this banner has nothing to count down and will not appear.',
					'newspack-plugin'
				),
		  };

const getGateTitles = ( gates: Gate[] ) => gates.map( gate => gate.title ).join( ', ' );

/**
 * The line the banner shows a reader, with one view already spent.
 *
 * Built from the allowance being edited on this page rather than a fixed example, so
 * the preview follows the controls beside it. An allowance of 0 previews as 1: a banner is
 * never shown with nothing to count.
 *
 * @param count  The allowance.
 * @param period The reset period it runs on.
 */
const getCountdownLabel = ( count: number, period: MeterPeriod ) => {
	if ( period === 'week' ) {
		return sprintf(
			// translators: %d is the number of free articles the allowance grants.
			_n( '1/%d free article this week', '1/%d free articles this week', count, 'newspack-plugin' ),
			count
		);
	}
	return sprintf(
		// translators: %d is the number of free articles the allowance grants.
		_n( '1/%d free article this month', '1/%d free articles this month', count, 'newspack-plugin' ),
		count
	);
};

export default function AudienceMeter( {
	audience,
	gates,
	siteMeter,
	savedSiteMeter,
	onSiteMeterChange,
	countdown,
	onCountdownChange,
}: AudienceMeterProps ) {
	const copy = getAudienceCopy( audience );
	const count = siteMeter[ `${ audience }_count` ];
	const period = siteMeter[ `${ audience }_period` ];
	const isAllowanceDirty =
		Boolean( savedSiteMeter ) && ( count !== savedSiteMeter?.[ `${ audience }_count` ] || period !== savedSiteMeter?.[ `${ audience }_period` ] );

	const gatesWithOwnMeter = gates.filter( gate => hasOwnMeter( gate, audience ) );
	const gatesSharingTheAllowance = gates.filter( gate => sharesTheSiteMeter( gate, audience ) );
	// Layout wording is written once at creation and never rewritten from here.
	const gatesQuotingTheAllowance = gatesSharingTheAllowance.filter( gate => isGateMetered( gate, audience, savedSiteMeter ) );
	const showsNoFreeViews = gatesSharingTheAllowance.length > 0 && count === 0;
	const hasActiveMetering = gates.some( gate => gate.status === 'publish' && isGateMetered( gate, audience, siteMeter ) );

	const availableProducts = window.newspackAudience?.available_products || [];
	// Sanitized to an int by REST, so a bare `enabled && ...` would render a literal 0.
	const isBannerEnabled = !! countdown.enabled;
	const preview = getBannerPreviewProps( countdown );
	// The sign-in modal has nothing for a reader who is signed in, so they are never
	// offered it. A site that chose it for both audiences can still hold it here.
	const offersSignIn = audience === 'anonymous';
	const hasUnusableAction = ! offersSignIn && countdown.cta_type === 'signin';
	const showsButton =
		( countdown.cta_type === 'product' && !! countdown.cta_product_id ) ||
		( countdown.cta_type === 'url' && !! countdown.cta_url ) ||
		( offersSignIn && countdown.cta_type === 'signin' );
	// A button that opens the sign-in modal makes the link a second way to the same form.
	const showsSignInLink = offersSignIn && countdown.cta_type !== 'signin';
	let actionHelp: string = offersSignIn
		? __( 'Start a product checkout, go to a landing page, or open the sign-in modal.', 'newspack-plugin' )
		: __( 'Start a product checkout or go to a landing page.', 'newspack-plugin' );
	if ( hasUnusableAction ) {
		actionHelp = __( 'Select an action. Until you do, this banner has no button.', 'newspack-plugin' );
	}

	return (
		<Stack direction="column" gap="xl">
			<SplitSection.Root>
				<SplitSection.Header title={ copy.title } description={ copy.description }>
					{ gatesWithOwnMeter.length > 0 && (
						<Notice status="info" isDismissible={ false } spokenMessage="">
							{ sprintf(
								// translators: %s is a gate name, or a comma-separated list of gate names.
								_n(
									'The %s gate has its own allowance for these readers, so it ignores these free views and its banner counts down its own number.',
									'These gates have their own allowance for these readers, so they ignore these free views and their banner counts down their own number: %s.',
									gatesWithOwnMeter.length,
									'newspack-plugin'
								),
								getGateTitles( gatesWithOwnMeter )
							) }
						</Notice>
					) }
					{ showsNoFreeViews && (
						// Spoken only when the publisher's own edit causes it, not on every visit.
						<Notice status="warning" isDismissible={ false } spokenMessage={ isAllowanceDirty ? undefined : '' }>
							{ copy.noFreeViews }
						</Notice>
					) }
					{ isBannerEnabled && ! hasActiveMetering && ! showsNoFreeViews && (
						<Notice status="warning" isDismissible={ false } spokenMessage="">
							{ copy.nothingToCount }
						</Notice>
					) }
					{ isAllowanceDirty && gatesQuotingTheAllowance.length > 0 && (
						<Notice status="info" isDismissible={ false }>
							{ sprintf(
								// translators: %s is a comma-separated list of gate names.
								_n(
									'Gates keep the wording they were created with. Check the layout for %s if it promises readers a number of free articles.',
									'Gates keep the wording they were created with. Check the layouts for %s if they promise readers a number of free articles.',
									gatesQuotingTheAllowance.length,
									'newspack-plugin'
								),
								getGateTitles( gatesQuotingTheAllowance )
							) }
						</Notice>
					) }
				</SplitSection.Header>
				<SplitSection.Content role="group" aria-label={ copy.title }>
					<NumberControl
						label={ __( 'Free views', 'newspack-plugin' ) }
						help={ __(
							'Articles these readers can read before a gate applies. Shared by every gate that uses the site-wide allowance.',
							'newspack-plugin'
						) }
						min={ 0 }
						value={ count }
						onChange={ value => onSiteMeterChange( { [ `${ audience }_count` ]: Math.max( 0, Math.round( Number( value ) || 0 ) ) } ) }
						__next40pxDefaultSize
					/>
					<ToggleGroupControl
						label={ __( 'Reset period', 'newspack-plugin' ) }
						help={ __( 'How often free views reset.', 'newspack-plugin' ) }
						value={ period }
						onChange={ value => onSiteMeterChange( { [ `${ audience }_period` ]: value as MeterPeriod } ) }
						isBlock
						__next40pxDefaultSize
					>
						<ToggleGroupControlOption label={ __( 'Monthly', 'newspack-plugin' ) } value="month" />
						<ToggleGroupControlOption label={ __( 'Weekly', 'newspack-plugin' ) } value="week" />
					</ToggleGroupControl>
					<ToggleGroupControl
						label={ __( 'Countdown banner', 'newspack-plugin' ) }
						help={ __(
							'Tells these readers how many free views they have left. Replaces the sticky ad on gated articles.',
							'newspack-plugin'
						) }
						value={ isBannerEnabled ? 'enabled' : 'disabled' }
						onChange={ value => onCountdownChange( { enabled: value === 'enabled' ? 1 : 0 } ) }
						isBlock
						__next40pxDefaultSize
					>
						<ToggleGroupControlOption label={ __( 'Enabled', 'newspack-plugin' ) } value="enabled" />
						<ToggleGroupControlOption label={ __( 'Disabled', 'newspack-plugin' ) } value="disabled" />
					</ToggleGroupControl>
					{ isBannerEnabled && (
						<>
							<TextControl
								label={ __( 'Message', 'newspack-plugin' ) }
								help={
									showsSignInLink
										? __( 'Shown under the countdown, followed by a “Sign in or register” link.', 'newspack-plugin' )
										: __( 'Shown under the countdown.', 'newspack-plugin' )
								}
								value={ countdown.cta_label || '' }
								onChange={ ( value: string ) => onCountdownChange( { cta_label: value } ) }
								withMargin={ false }
								__next40pxDefaultSize
							/>
							<TextControl
								label={ __( 'Button label', 'newspack-plugin' ) }
								help={ __( 'Text on the button beside the message.', 'newspack-plugin' ) }
								value={ countdown.button_label || '' }
								onChange={ ( value: string ) => onCountdownChange( { button_label: value } ) }
								withMargin={ false }
								__next40pxDefaultSize
							/>
							<ToggleGroupControl
								label={ __( 'Button action', 'newspack-plugin' ) }
								help={ actionHelp }
								value={ hasUnusableAction ? undefined : countdown.cta_type || 'product' }
								onChange={ value => onCountdownChange( { cta_type: value as string } ) }
								isBlock
								__next40pxDefaultSize
							>
								<ToggleGroupControlOption label={ __( 'Product', 'newspack-plugin' ) } value="product" />
								<ToggleGroupControlOption label={ __( 'Landing page', 'newspack-plugin' ) } value="url" />
								{ offersSignIn && <ToggleGroupControlOption label={ __( 'Sign-in modal', 'newspack-plugin' ) } value="signin" /> }
							</ToggleGroupControl>
							{ countdown.cta_type === 'product' && (
								<SelectControl
									label={ __( 'Button product', 'newspack-plugin' ) }
									help={ __( 'Product the button starts a checkout for.', 'newspack-plugin' ) }
									options={ [
										{ label: __( 'Select a product', 'newspack-plugin' ), value: 0, disabled: true },
										...availableProducts,
									] }
									value={ countdown.cta_product_id || 0 }
									suggestions={ availableProducts.map( o => o.label ) }
									onChange={ ( value: number ) => onCountdownChange( { cta_product_id: value } ) }
									__next40pxDefaultSize
								/>
							) }
							{ countdown.cta_type === 'url' && (
								<TextControl
									label={ __( 'Button URL', 'newspack-plugin' ) }
									help={ __( 'Landing page the button opens.', 'newspack-plugin' ) }
									value={ countdown.cta_url || '' }
									onChange={ ( value: string ) => onCountdownChange( { cta_url: value } ) }
									withMargin={ false }
									__next40pxDefaultSize
								/>
							) }
							<BannerStyleControl settings={ countdown } onChange={ onCountdownChange } />
						</>
					) }
				</SplitSection.Content>
			</SplitSection.Root>
			{ isBannerEnabled && (
				<BaseControl
					id={ `newspack-countdown-banner-cta-preview-${ audience }` }
					label={ __( 'Preview', 'newspack-plugin' ) }
					help={ copy.previewHelp }
				>
					<div className="newspack-countdown-banner__cta-preview" inert="true">
						<div className="newspack-ui">
							<div className={ `banner newspack-countdown-banner__cta ${ preview.bannerClassName }` } style={ preview.bannerStyle }>
								<div className="wrapper newspack-countdown-banner__cta__content">
									<div className="newspack-countdown-banner__cta__content__wrapper">
										<span className="newspack-countdown-banner__cta__content__countdown newspack-ui__font--s">
											<strong>{ getCountdownLabel( Math.max( count, 1 ), period ) }</strong>
										</span>
										<span className="newspack-countdown-banner__cta__content__message newspack-ui__font--xs">
											{ countdown.cta_label || __( 'Subscribe now and get unlimited access.', 'newspack-plugin' ) }{ ' ' }
											{ showsSignInLink && (
												<>
													<a href="#signin_modal">{ __( 'Sign in or register', 'newspack-plugin' ) }</a>.
												</>
											) }
										</span>
									</div>
									{ showsButton && (
										<button className={ `newspack-ui__button ${ preview.buttonClassName }` }>
											{ countdown.button_label || __( 'Subscribe now', 'newspack-plugin' ) }
										</button>
									) }
								</div>
							</div>
						</div>
					</div>
				</BaseControl>
			) }
		</Stack>
	);
}
