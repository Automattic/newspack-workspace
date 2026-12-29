/**
 * Warnings for gates whose access rules don't do what the gates list shows: rules no
 * reader can match, and rules that let readers through unchecked.
 */

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { getOptionsGrantingNobodyNotice, hasOnlyOptionsGrantingNobody, type AccessRuleOption } from '../../../../content-gate/access-rule-options';
import { normalizeOneTimePurchaseValue } from '../../../../content-gate/components/one-time-purchase-rule-control';
import {
	getUntrustedAccessRuleNotice,
	hasUnusableRangeBounds,
	isDenyingEmptyAccessRuleValue,
	isEmptyAccessRuleValue,
	isMalformedAccessRuleValue,
	isUnconstrainedAccessRuleValue,
} from '../../../../content-gate/utils/access-rule-value';

export type GateRuleWarning = {
	// Short text for the badge.
	label: string;
	// One sentence per rule at fault, shown on hover or focus.
	tooltip: string;
};

/**
 * Rules whose callback matches nobody on a value of the wrong shape, as range rules do.
 * Integration fields read some of those values anyway, so they aren't judged on shape.
 */
const RULES_DENYING_MALFORMED_VALUES = [ 'subscription', 'institution', 'email_domain', 'reader_data' ];

/**
 * Whether a reader data value has an item that isn't `key=value`. The server requires every
 * item to match, so one of these fails the whole rule.
 */
const hasUnreadableReaderDataItem = ( value: unknown ): boolean =>
	'string' === typeof value && value.split( ';' ).some( item => '' !== item.trim() && ! /^\s*[^\s=][^=]*=/.test( item ) );

/**
 * Whether a registered rule can match no reader as stored, judged as the server evaluates it.
 *
 * @param rule           The stored rule.
 * @param config         The rule's registry entry.
 * @param fetchedOptions The rule's options as the site has them now. Without them an ID
 *                       can't be called deleted, so the institutions named aren't judged.
 */
const grantsNobody = ( rule: GateAccessRule, config: AccessRule, fetchedOptions?: AccessRuleOption[] ): boolean => {
	if ( 'one_time_purchase' === rule.slug ) {
		const { product_ids: productIds, duration_value: durationValue, duration_unit: durationUnit } = normalizeOneTimePurchaseValue( rule.value );
		return ! productIds.length || '' === durationUnit || ( 'forever' !== durationUnit && ! durationValue );
	}
	const deniesMalformedValues = Boolean( config.is_range ) || RULES_DENYING_MALFORMED_VALUES.includes( rule.slug );
	return (
		undefined !== getUntrustedAccessRuleNotice( config, rule.value ) ||
		( deniesMalformedValues && isMalformedAccessRuleValue( config, rule.value ) ) ||
		( 'reader_data' === rule.slug && hasUnreadableReaderDataItem( rule.value ) ) ||
		isDenyingEmptyAccessRuleValue( config, rule.value ) ||
		( Boolean( config.is_range ) && hasUnusableRangeBounds( rule.value ) ) ||
		( undefined !== fetchedOptions && hasOnlyOptionsGrantingNobody( rule.slug, fetchedOptions, rule.value ) )
	);
};

/**
 * Whether a rule's blank value lets signed-in readers through. Reader data holding nothing
 * but separators is blank too.
 */
const grantsOnBlankValue = ( rule: GateAccessRule, config: AccessRule ): boolean =>
	isUnconstrainedAccessRuleValue( config, rule.value ) ||
	( 'reader_data' === rule.slug && 'string' === typeof rule.value && ! rule.value.replace( /[;\s]/g, '' ) );

const getGrantsNobodySentence = ( rule: GateAccessRule, config: AccessRule, fetchedOptions?: AccessRuleOption[] ): string => {
	if ( getOptionsGrantingNobodyNotice( fetchedOptions ?? [], rule.value ) ) {
		return sprintf(
			// translators: %s: access rule name, e.g. "Institutional access".
			__(
				'The “%s” rule grants access to nobody. Add access rules to the institutions it names, or edit the gate to choose others.',
				'newspack-plugin'
			),
			config.name
		);
	}
	return sprintf(
		// translators: %s: access rule name, e.g. "Institutional access".
		__( 'The “%s” rule grants access to nobody. Edit the gate to change the rule or turn it off.', 'newspack-plugin' ),
		config.name
	);
};

const getBlankValueSentence = ( config: AccessRule ): string => {
	if ( config.is_range ) {
		return sprintf(
			// translators: %s: access rule name, e.g. "Donation total".
			__(
				'The “%s” rule has no value, so every signed-in reader with a number passes it. Edit the gate to set one or turn the rule off.',
				'newspack-plugin'
			),
			config.name
		);
	}
	return sprintf(
		// translators: %s: access rule name, e.g. "Whitelisted email domain".
		__( 'The “%s” rule has no value, so every signed-in reader passes it. Edit the gate to set one or turn the rule off.', 'newspack-plugin' ),
		config.name
	);
};

/**
 * Warnings for a published gate's access rules, at most one of each kind.
 *
 * Each rule is judged alone. A working rule in another group still lets readers in, but the
 * rule at fault does nothing its summary line suggests.
 *
 * @param gate           The gate.
 * @param fetchedOptions The current options of each rule whose list has arrived, from
 *                       `useAccessRuleOptionLists()`.
 */
export const getGateRuleWarnings = ( gate: Gate, fetchedOptions: Record< string, AccessRuleOption[] > ): GateRuleWarning[] => {
	const registeredRules = window.newspackAudienceContentGates?.available_access_rules ?? {};
	// Without the registry every rule would read as unregistered.
	if ( 'publish' !== gate.status || ! Object.keys( registeredRules ).length ) {
		return [];
	}
	const nobody = new Set< string >();
	const passes = new Set< string >();

	// Registered Access rules only let signed-out visitors skip registration. The server
	// drops any group it can't judge for them, so every fault here lets nobody skip it.
	const registrationGroups = gate.registration?.active ? gate.registration.access_rules ?? [] : [];
	registrationGroups.forEach( group => {
		if ( ! group.length ) {
			nobody.add( __( 'An empty set of rules under Registered Access lets nobody skip registration.', 'newspack-plugin' ) );
		}
		group.forEach( rule => {
			const config = registeredRules[ rule.slug ];
			if ( ! config?.supports_anonymous || isEmptyAccessRuleValue( rule.value ) || grantsNobody( rule, config, fetchedOptions[ rule.slug ] ) ) {
				nobody.add(
					sprintf(
						// translators: %s: access rule name, e.g. "Institutional access".
						__( 'The “%s” rule under Registered Access lets nobody skip registration.', 'newspack-plugin' ),
						config?.name ?? rule.slug
					)
				);
			}
		} );
	} );

	const paidGroups = gate.custom_access?.active ? gate.custom_access.access_rules ?? [] : [];
	paidGroups.forEach( group => {
		// The server skips a rule with no slug, and passes signed-in readers through a group with nothing left.
		const rules = group.filter( rule => rule?.slug );
		if ( ! rules.length ) {
			passes.add( __( 'This gate has an empty set of access rules, so every signed-in reader passes it.', 'newspack-plugin' ) );
		}
		rules.forEach( rule => {
			const config = registeredRules[ rule.slug ];
			if ( ! config ) {
				passes.add(
					sprintf(
						// translators: %s: identifier of an access rule, e.g. "institution".
						__(
							'This site can’t check the “%s” rule, so every signed-in reader passes it. The plugin or integration that provides it may be turned off.',
							'newspack-plugin'
						),
						rule.slug
					)
				);
			} else if ( grantsNobody( rule, config, fetchedOptions[ rule.slug ] ) ) {
				nobody.add( getGrantsNobodySentence( rule, config, fetchedOptions[ rule.slug ] ) );
			} else if ( grantsOnBlankValue( rule, config ) ) {
				passes.add( getBlankValueSentence( config ) );
			}
		} );
	} );

	return [
		{ label: __( 'Rule grants access to nobody', 'newspack-plugin' ), sentences: nobody },
		{ label: __( 'Rule lets readers through', 'newspack-plugin' ), sentences: passes },
	]
		.filter( ( { sentences } ) => sentences.size > 0 )
		.map( ( { label, sentences } ) => ( { label, tooltip: [ ...sentences ].join( ' ' ) } ) );
};
