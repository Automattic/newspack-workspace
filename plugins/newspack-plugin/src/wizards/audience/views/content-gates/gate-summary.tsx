/**
 * Shared gate summary sections, rendered identically by the Access control
 * list card and the pre-save panel.
 */

/**
 * WordPress dependencies.
 */
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { useLayoutEffect, useRef, useState } from '@wordpress/element';

/**
 * Internal dependencies.
 */
import { worthCollapsing } from '../../../../../packages/components/src/cell-list/collapse';
import ContentRuleControl from './edit/content-rule-control';
import {
	findAccessRuleOption,
	formatAccessRuleOptionLabel,
	formatMissingAccessRuleOptionLabel,
	getMissingOptionLabel,
	type AccessRuleOption,
} from '../../../../content-gate/access-rule-options';
import {
	getAutoSignupOptions,
	getMeteringCount,
	isMalformedAccessRuleValue,
	isDenyingEmptyAccessRuleValue,
	isUnconstrainedAccessRuleValue,
} from './utils';
import { normalizeOneTimePurchaseValue } from '../../../../content-gate/components/one-time-purchase-rule-control';
import { getUntrustedReaderDataKeys, hasUnusableRangeBounds, normalizeRangeValue } from '../../../../content-gate/utils/access-rule-value';

const availableAccessRules = window.newspackAudienceContentGates.available_access_rules || {};

const noOp = () => {};

/**
 * Name each stored value alongside the ID it stores — the same identification the
 * pickers give, so a gate reads the same way wherever it is inspected. Names repeat
 * across product and institution tiers, and a value the option list cannot describe is
 * named rather than printed bare.
 */
const listAccessRuleOptionValues = ( values: Array< string | number >, options: AccessRuleOption[] = [], slug: string ) =>
	values.map( value => {
		const option = findAccessRuleOption( options, value );
		return option ? formatAccessRuleOptionLabel( option ) : formatMissingAccessRuleOptionLabel( value, getMissingOptionLabel( slug ) );
	} );

/**
 * Every rule that lists values grants access on any one of them, so the summary says
 * "or" — a comma-joined list reads as "needs all of these".
 */
const VALUE_SEPARATOR = ` ${ _x( 'or', 'between access rule values, any one of which grants access', 'newspack-plugin' ) } `;

const formatAccessRuleOptionValues = ( values: Array< string | number >, options: AccessRuleOption[] = [], slug: string ) =>
	listAccessRuleOptionValues( values, options, slug ).join( VALUE_SEPARATOR );

const MAX_VALUE_LINES = 2;

/**
 * A rule's values, cut to what fits in two lines of its summary line until the
 * publisher asks for the rest, so a rule naming many institutions or products does
 * not stretch the whole gate card.
 */
const CollapsibleValues = ( { values, ruleName }: { values: string[]; ruleName: string } ) => {
	const ref = useRef< HTMLSpanElement >( null );
	const toggleRef = useRef< HTMLButtonElement >( null );
	const [ isExpanded, setIsExpanded ] = useState( false );
	const [ visibleCount, setVisibleCount ] = useState( values.length );
	// Keeps an existing toggle mounted while a layout change re-measures from every
	// value, so a keyboard user's focus is not dropped.
	const [ holdToggle, setHoldToggle ] = useState( false );
	// A single value that would not fit shows in full instead of behind a toggle.
	const [ showAll, setShowAll ] = useState( false );
	const [ width, setWidth ] = useState( 0 );
	const layoutKey = `${ values.join( '\n' ) }|${ width }`;
	const measuredKey = useRef( layoutKey );

	useLayoutEffect( () => {
		const line = ref.current?.parentElement;
		if ( ! line || typeof ResizeObserver === 'undefined' ) {
			return;
		}
		const observer = new ResizeObserver( ( [ entry ] ) => setWidth( Math.round( entry.contentRect.width ) ) );
		observer.observe( line );
		return () => observer.disconnect();
	}, [] );

	// Settles in a few passes whatever the list length: one state update per value
	// would hit React's nested-update limit on a long list and crash the screen.
	useLayoutEffect( () => {
		if ( isExpanded || ( showAll && measuredKey.current === layoutKey ) ) {
			return;
		}
		if ( measuredKey.current !== layoutKey ) {
			measuredKey.current = layoutKey;
			setShowAll( false );
			if ( visibleCount !== values.length ) {
				setHoldToggle( true );
				setVisibleCount( values.length );
				return;
			}
		}
		const line = ref.current?.parentElement;
		const text = ref.current?.firstChild;
		const lineHeight = line ? parseFloat( window.getComputedStyle( line ).lineHeight ) : NaN;
		if ( ! line || ! text || text.nodeType !== Node.TEXT_NODE || ! lineHeight ) {
			return;
		}
		// A held toggle about to unmount with focus would drop it to the page.
		const releaseToggle = () => {
			const toggle = toggleRef.current;
			if ( visibleCount === values.length && toggle && toggle === toggle.ownerDocument.activeElement ) {
				ref.current?.focus();
			}
			setHoldToggle( false );
		};
		const lineBox = line.getBoundingClientRect();
		const limit = lineBox.top + lineHeight * MAX_VALUE_LINES + 1;
		if ( lineBox.bottom <= limit || visibleCount <= 1 ) {
			if ( holdToggle ) {
				releaseToggle();
			}
			return;
		}
		const range = document.createRange();
		if ( typeof range.getBoundingClientRect !== 'function' ) {
			return;
		}
		let end = 0;
		let fitting = 0;
		for ( const [ index, value ] of values.slice( 0, visibleCount ).entries() ) {
			end += ( index > 0 ? VALUE_SEPARATOR.length : 0 ) + value.length;
			range.setStart( text, end - 1 );
			range.setEnd( text, end );
			if ( range.getBoundingClientRect().bottom > limit ) {
				break;
			}
			fitting = index + 1;
		}
		if ( holdToggle && fitting === visibleCount ) {
			releaseToggle();
			return;
		}
		setHoldToggle( false );
		// At least one fewer than shown, so a toggle that pushes the line over makes room for itself.
		const nextCount = Math.max( 1, Math.min( fitting, visibleCount - 1 ) );
		if ( ! worthCollapsing( values.length - nextCount ) ) {
			setShowAll( true );
			setVisibleCount( values.length );
			return;
		}
		setVisibleCount( nextCount );
	} );

	const hiddenCount = isExpanded ? 0 : values.length - visibleCount;
	if ( ( hiddenCount < 1 || showAll ) && ! isExpanded && ! holdToggle ) {
		return (
			<span ref={ ref } tabIndex={ -1 }>
				{ values.join( VALUE_SEPARATOR ) }
			</span>
		);
	}
	return (
		<span ref={ ref } tabIndex={ -1 }>
			{ ( isExpanded ? values : values.slice( 0, visibleCount ) ).join( VALUE_SEPARATOR ) }{ ' ' }
			<Button
				ref={ toggleRef }
				variant="link"
				aria-expanded={ isExpanded }
				aria-label={
					isExpanded
						? sprintf(
								// translators: %s: access rule name, e.g. "Institutional access".
								__( 'Show less for %s', 'newspack-plugin' ),
								ruleName
						  )
						: sprintf(
								// translators: 1: number of hidden values, 2: access rule name, e.g. "Institutional access".
								_n( 'Show %1$d more for %2$s', 'Show %1$d more for %2$s', hiddenCount, 'newspack-plugin' ),
								hiddenCount,
								ruleName
						  )
				}
				onClick={ () => setIsExpanded( ! isExpanded ) }
			>
				{ isExpanded
					? __( 'Show less', 'newspack-plugin' )
					: sprintf(
							// translators: %d: number of hidden values.
							_n( 'Show %d more', 'Show %d more', hiddenCount, 'newspack-plugin' ),
							hiddenCount
					  ) }
			</Button>
		</span>
	);
};

/**
 * A range rule's bounds in words.
 *
 * @param value The rule's stored value.
 */
const formatRangeBounds = ( value: unknown ): string => {
	const { min, max } = normalizeRangeValue( value );
	if ( undefined !== min && undefined !== max ) {
		return sprintf(
			// translators: 1: the lowest number the rule admits, 2: the highest.
			_x( '%1$s to %2$s', 'numeric range', 'newspack-plugin' ),
			String( min ),
			String( max )
		);
	}
	if ( undefined !== min ) {
		return sprintf(
			// translators: %s: the lowest number the rule admits.
			__( 'At least %s', 'newspack-plugin' ),
			String( min )
		);
	}
	if ( undefined !== max ) {
		return sprintf(
			// translators: %s: the highest number the rule admits.
			__( 'At most %s', 'newspack-plugin' ),
			String( max )
		);
	}
	return '';
};

/**
 * A range rule's bounds in words, flagged when they can't be compared. The save panel
 * summarises unsaved changes, so a typo or an inverted pair can reach it just before
 * the save refuses it.
 *
 * @param value The rule's stored value.
 */
const formatRangeValue = ( value: unknown ): string =>
	hasUnusableRangeBounds( value )
		? sprintf(
				// translators: %s: the range as typed, e.g. "100 to 50". Shown when the bounds can't be compared; the rule then never grants access.
				__( '%s (grants no access)', 'newspack-plugin' ),
				formatRangeBounds( value )
		  )
		: formatRangeBounds( value );

/**
 * Human-readable summary for an access rule value.
 *
 * @param rule          The rule to summarise.
 * @param optionsBySlug The options to name the rule's values with, from
 *                      `useAccessRuleOptions()`. Falls back to the list localised with
 *                      the page for a rule the caller did not supply.
 */
const formatAccessRuleValue = ( rule: GateAccessRule, optionsBySlug: Record< string, AccessRuleOption[] > ): string | string[] => {
	const config = availableAccessRules[ rule.slug ];
	const unmatched = ( shown: string ) =>
		'' === shown
			? __( 'Matches no reader', 'newspack-plugin' )
			: sprintf(
					// translators: %s: the stored value. Shown when the browser can also set the data the rule reads; the rule then matches no reader.
					__( '%s (matches no reader)', 'newspack-plugin' ),
					shown
			  );
	// A field the server doesn't manage matches no reader whatever the value is or
	// looks like. Its own flag for unusable range bounds is dropped so the line carries
	// one marker, not two.
	if ( config?.is_untrusted ) {
		const shown = config.is_range ? formatRangeBounds( rule.value ) : formatKnownAccessRuleValue( rule, optionsBySlug );
		return unmatched( Array.isArray( shown ) ? shown.join( VALUE_SEPARATOR ) : shown );
	}
	const text = formatKnownAccessRuleValue( rule, optionsBySlug );
	if ( 'string' === typeof text && '' !== text && getUntrustedReaderDataKeys( config, rule.value ).length > 0 ) {
		return unmatched( text );
	}
	return text;
};

const formatKnownAccessRuleValue = ( rule: GateAccessRule, optionsBySlug: Record< string, AccessRuleOption[] > ): string | string[] => {
	const config = availableAccessRules[ rule.slug ];
	const options = optionsBySlug[ rule.slug ] ?? config?.options;
	if ( 'one_time_purchase' === rule.slug ) {
		const { product_ids: productIds, duration_value: durationValue, duration_unit: durationUnit } = normalizeOneTimePurchaseValue( rule.value );
		const products = formatAccessRuleOptionValues( productIds, options, rule.slug );
		if ( 'forever' === durationUnit ) {
			return sprintf(
				// translators: %s: list of product names.
				__( '%s (forever)', 'newspack-plugin' ),
				products
			);
		}
		if ( 'days' === durationUnit ) {
			return sprintf(
				// translators: 1: list of product names, 2: number of days.
				_n( '%1$s (%2$d day from purchase)', '%1$s (%2$d days from purchase)', durationValue, 'newspack-plugin' ),
				products,
				durationValue
			);
		}
		if ( 'months' === durationUnit ) {
			return sprintf(
				// translators: 1: list of product names, 2: number of months.
				_n( '%1$s (%2$d month from purchase)', '%1$s (%2$d months from purchase)', durationValue, 'newspack-plugin' ),
				products,
				durationValue
			);
		}
		return sprintf(
			// translators: %s: list of product names. Shown when the stored duration is unrecognized; the rule then never grants access.
			__( '%s (invalid duration, grants no access)', 'newspack-plugin' ),
			products
		);
	}
	if ( isMalformedAccessRuleValue( config, rule.value ) ) {
		// Only a string is quoted back. Anything else renders as `[object Object]` or as
		// a comma-joined list that reads like something the publisher typed.
		return 'string' === typeof rule.value
			? sprintf(
					// translators: %s: the stored value. Shown when the value is in a shape the rule can't use; the rule then never grants access.
					__( '%s (invalid value, grants no access)', 'newspack-plugin' ),
					rule.value
			  )
			: __( 'Invalid value (grants no access)', 'newspack-plugin' );
	}
	// A rule left empty renders as a blank condition, indistinguishable from a
	// narrow one — while it is doing something the summary is the only place to
	// see. Which of the two it does is the rule's own business.
	if ( isDenyingEmptyAccessRuleValue( config, rule.value ) ) {
		return __( 'Not set (matches no reader)', 'newspack-plugin' );
	}
	if ( isUnconstrainedAccessRuleValue( config, rule.value ) ) {
		// A range with no bounds still turns away readers holding no number.
		return config?.is_range
			? __( 'Not set (grants access to every reader with a number)', 'newspack-plugin' )
			: __( 'Not set (grants access to everyone)', 'newspack-plugin' );
	}
	if ( config?.is_range ) {
		return formatRangeValue( rule.value );
	}
	if ( Array.isArray( rule.value ) && options ) {
		return listAccessRuleOptionValues( rule.value, options, rule.slug );
	}
	// Boolean rules carry no displayable value (mirrors the pre-formatter
	// rendering, where React printed nothing for a boolean child).
	if ( 'boolean' === typeof rule.value ) {
		return '';
	}
	return String( rule.value );
};

const AccessRuleValue = ( { rule, optionsBySlug }: { rule: GateAccessRule; optionsBySlug: Record< string, AccessRuleOption[] > } ) => {
	const value = formatAccessRuleValue( rule, optionsBySlug );
	return Array.isArray( value ) ? (
		<CollapsibleValues values={ value } ruleName={ availableAccessRules[ rule.slug ]?.name ?? rule.slug } />
	) : (
		<>{ value }</>
	);
};

/**
 * One bold-labeled line per access rule, the way every other gate setting reads in
 * the summary. A rule this site doesn't register, and a group with no rules, still get a
 * line: the server acts on both, so leaving them out would hide what the gate does.
 */
const AccessRuleLines = ( { groups, optionsBySlug }: { groups: GateAccessRuleGroup[]; optionsBySlug: Record< string, AccessRuleOption[] > } ) => (
	<>
		{ groups.map( ( ruleGroup, groupIndex ) =>
			ruleGroup.length ? (
				ruleGroup.map( rule => (
					<p key={ `${ groupIndex }-${ rule.slug }` }>
						<strong>{ availableAccessRules[ rule.slug ]?.name ?? rule.slug }:</strong>{ ' ' }
						{ availableAccessRules[ rule.slug ] ? (
							<AccessRuleValue rule={ rule } optionsBySlug={ optionsBySlug } />
						) : (
							__( 'Can’t be checked on this site', 'newspack-plugin' )
						) }
					</p>
				) )
			) : (
				<p key={ groupIndex }>{ __( 'Empty set of access rules', 'newspack-plugin' ) }</p>
			)
		) }
	</>
);

export type GateSummarySection = {
	key: string;
	label: string;
	content: React.ReactNode;
};

/**
 * Summarise one audience path's allowance, naming the site meter when the count
 * is shared. Without that, several gates showing the same number read as several
 * separate allowances, which is the confusion the shared meter exists to remove.
 *
 * @param metering   The path's metering settings.
 * @param audience   Whose site meter allowance governs this path.
 * @param siteMeter  The site meter, once the wizard has loaded it.
 * @param hasRegwall Whether the gate offers registration before this path. Without
 *                   one, running out of free views is the end of the road, so the
 *                   summary says so rather than leaving the publisher to infer it.
 *                   This path then governs signed-out readers too, on their own
 *                   allowance.
 */
const formatMetering = ( metering: Metering, audience: MeterAudience, siteMeter?: SiteMeterConfig, hasRegwall = true ) => {
	const isSiteScoped = metering.scope !== 'gate';
	const getPeriodLabel = ( period?: Metering[ 'period' ] ) =>
		period === 'week' ? __( 'week', 'newspack-plugin' ) : __( 'month', 'newspack-plugin' );
	const count = getMeteringCount( metering, siteMeter?.[ `${ audience }_count` ] );
	const periodLabel = getPeriodLabel( isSiteScoped ? siteMeter?.[ `${ audience }_period` ] : metering.period );
	// A gate keeping its own allowance stores one count and one period for both audiences.
	const anonymousCount = isSiteScoped ? siteMeter?.anonymous_count : count;
	const anonymousPeriodLabel = isSiteScoped ? getPeriodLabel( siteMeter?.anonymous_period ) : periodLabel;
	const servesTwoAllowances =
		! hasRegwall && typeof anonymousCount === 'number' && ( anonymousCount !== count || anonymousPeriodLabel !== periodLabel );
	let allowance;
	if ( hasRegwall ) {
		allowance = sprintf(
			// translators: 1: metering count, 2: metering period
			_n( '%1$d free view per %2$s', '%1$d free views per %2$s', count, 'newspack-plugin' ),
			count,
			periodLabel
		);
	} else if ( servesTwoAllowances ) {
		allowance = sprintf(
			// translators: 1: free views for signed-out readers, 2: their metering period, 3: free views for signed-in readers, 4: their metering period
			_n(
				'%1$d free view per %2$s for signed-out readers, %3$d per %4$s for signed-in, before content is restricted',
				'%1$d free views per %2$s for signed-out readers, %3$d per %4$s for signed-in, before content is restricted',
				anonymousCount as number,
				'newspack-plugin'
			),
			anonymousCount as number,
			anonymousPeriodLabel,
			count,
			periodLabel
		);
	} else {
		allowance = sprintf(
			// translators: 1: metering count, 2: metering period
			_n(
				'%1$d free view per %2$s before content is restricted',
				'%1$d free views per %2$s before content is restricted',
				count,
				'newspack-plugin'
			),
			count,
			periodLabel
		);
	}
	return isSiteScoped
		? sprintf(
				// translators: %s is the allowance, e.g. "3 free views per month".
				__( '%s (site meter)', 'newspack-plugin' ),
				allowance
		  )
		: sprintf(
				// translators: %s is the allowance, e.g. "3 free views per month".
				__( '%s (this gate only)', 'newspack-plugin' ),
				allowance
		  );
};

// Labels for the archive pages a gate stands in for. A stored value the site no longer
// offers has no label, so it's left out of the summary (the rule itself is kept).
const getArchiveSummaryLines = ( rules: GateArchiveRule[] = [] ): string[] => {
	const available = window.newspackAudienceContentGates?.available_archive_rules ?? {};
	return rules.flatMap( rule =>
		( available[ rule.slug ]?.options ?? [] ).filter( option => rule.value.includes( option.value ) ).map( option => option.label )
	);
};

/**
 * Build the Content rules / Registered access / Paid access sections for a gate,
 * plus Sign-up and visibility for a premium newsletter gate.
 *
 * @param gate           The gate (live edit state or a saved gate).
 * @param isNewsletter   Whether this is a premium-newsletter gate (hides registration).
 * @param siteMeter      The shared allowance, so a summary can name where its count comes from.
 * @param optionsBySlug  The options to name each rule's values with, from
 *                       `useAccessRuleOptions()`. The list localised with the page goes
 *                       stale while the app is open — institutions are created and
 *                       deleted in it — and a summary built from it would call an
 *                       institution added a moment ago "not listed".
 * @param siteAutoSignup The site-wide auto-signup setting, which a premium newsletter gate
 *                       set to "Default" follows.
 */
export const getGateSummarySections = (
	gate: Gate,
	isNewsletter = false,
	siteMeter?: SiteMeterConfig,
	optionsBySlug: Record< string, AccessRuleOption[] > = {},
	siteAutoSignup?: boolean
): GateSummarySection[] => {
	const sections: GateSummarySection[] = [];

	const archiveLines = getArchiveSummaryLines( gate.archive_rules );
	sections.push( {
		key: 'content_rules',
		label: __( 'Content Rules', 'newspack-plugin' ),
		content:
			gate.content_rules.length > 0 || archiveLines.length > 0 ? (
				<>
					{ gate.content_rules.map( rule => (
						<ContentRuleControl
							key={ rule.slug }
							slug={ rule.slug }
							value={ rule.value }
							exclusion={ rule.exclusion }
							onChange={ noOp }
							onChangeExclusion={ noOp }
							isStatic
						/>
					) ) }
					{ archiveLines.length > 0 && (
						<p>
							<strong>{ __( 'Archive pages include:', 'newspack-plugin' ) }</strong> { archiveLines.join( ', ' ) }
						</p>
					) }
				</>
			) : (
				<p>
					<span>—</span>
				</p>
			),
	} );

	if ( ! isNewsletter ) {
		sections.push( {
			key: 'registration',
			label: __( 'Registered Access', 'newspack-plugin' ),
			content: (
				<>
					{ gate.registration?.active && (
						<p>
							<strong>{ __( 'Require verification:', 'newspack-plugin' ) } </strong>{ ' ' }
							{ gate.registration.require_verification ? __( 'Yes', 'newspack-plugin' ) : __( 'No', 'newspack-plugin' ) }
						</p>
					) }
					{ gate.registration?.active && gate.registration.metering.enabled && (
						<p>
							<strong>{ __( 'Metered:', 'newspack-plugin' ) } </strong>{ ' ' }
							{ formatMetering( gate.registration.metering, 'anonymous', siteMeter ) }
						</p>
					) }
					{ gate.registration?.active && (
						<AccessRuleLines groups={ gate.registration.access_rules ?? [] } optionsBySlug={ optionsBySlug } />
					) }
					{ ! gate.registration?.active && (
						<p>
							<span>—</span>
						</p>
					) }
				</>
			),
		} );
	}

	const showsAccessRules = Boolean( gate.custom_access?.active && gate.custom_access.access_rules.length > 0 );
	const showsPaidMetering = Boolean( gate.custom_access?.active && gate.custom_access.metering.enabled );
	const hasRegwall = Boolean( ! isNewsletter && gate.registration?.active );

	sections.push( {
		key: 'custom_access',
		label: __( 'Paid Access', 'newspack-plugin' ),
		content: (
			<>
				{ showsAccessRules && <AccessRuleLines groups={ gate.custom_access.access_rules } optionsBySlug={ optionsBySlug } /> }
				{ showsPaidMetering && (
					<p>
						<strong>{ __( 'Metered:', 'newspack-plugin' ) } </strong>{ ' ' }
						{ formatMetering( gate.custom_access.metering, 'registered', siteMeter, hasRegwall ) }
					</p>
				) }
				{ /* Only when the column has nothing else: a dash beside a metering line reads as a contradiction. */ }
				{ ! showsAccessRules && ! showsPaidMetering && (
					<p>
						<span>—</span>
					</p>
				) }
			</>
		),
	} );

	if ( isNewsletter ) {
		const autoSignupLabel = getAutoSignupOptions( siteAutoSignup ).find( option => option.value === ( gate.auto_signup ?? 'default' ) )?.label;
		sections.push( {
			key: 'sign_up_and_visibility',
			label: __( 'Sign-up and visibility', 'newspack-plugin' ),
			// Without paid access the editor has no sign-up step, so there's nothing to report.
			content: gate.custom_access?.active ? (
				<>
					<p>
						<strong>{ __( 'Auto-signup:', 'newspack-plugin' ) }</strong> { autoSignupLabel }
					</p>
					<p>
						<strong>{ __( 'Hidden from readers:', 'newspack-plugin' ) }</strong>{ ' ' }
						{ gate.hide_lists ? __( 'Yes', 'newspack-plugin' ) : __( 'No', 'newspack-plugin' ) }
					</p>
				</>
			) : (
				<p>
					<span>—</span>
				</p>
			),
		} );
	}

	return sections;
};
