/**
 * WordPress dependencies.
 */
import { useDispatch } from '@wordpress/data';
import { useEffect, useMemo } from '@wordpress/element';

/**
 * Internal dependencies.
 */
import { WIZARD_STORE_NAMESPACE } from '../../../../../packages/components/src/wizard/store';
import { getAccessRuleOptionsFetchFailedNotice, type AccessRuleOption } from '../../../../content-gate/access-rule-options';
import { normalizeOneTimePurchaseValue } from '../../../../content-gate/components/one-time-purchase-rule-control';
import { useNamedAccessRuleValues } from '../../../../content-gate/use-access-rule-option-picker';

/**
 * Rules whose failed request has been announced in this page's lifetime.
 *
 * This hook has a reader per gate on the landing page, and they share one request, so one
 * failure reaches all of them. The wizard store appends notices unconditionally and
 * `WizardSnackbar` announces an error assertively, so without this a six-gate site raised
 * six identical snackbars and a screen reader read every one. A rule leaves the set once
 * its values are all named.
 */
const announcedFailures = new Set< string >();

/**
 * The values each rule with fetched options stores across the given gates.
 *
 * @param gates The gates.
 * @param rules The registered rules.
 */
const getStoredValues = ( gates: Gate[], rules: AccessRules ): Record< string, Array< string | number > > => {
	const values: Record< string, Array< string | number > > = {};
	Object.keys( rules )
		.filter( slug => rules[ slug ]?.has_remote_options )
		.forEach( slug => ( values[ slug ] = [] ) );
	gates.forEach( gate =>
		[ ...( gate.registration?.access_rules ?? [] ), ...( gate.custom_access?.access_rules ?? [] ) ].flat().forEach( rule => {
			if ( ! values[ rule.slug ] ) {
				return;
			}
			const stored = 'one_time_purchase' === rule.slug ? normalizeOneTimePurchaseValue( rule.value ).product_ids : rule.value;
			if ( Array.isArray( stored ) ) {
				values[ rule.slug ].push( ...stored );
			}
		} )
	);
	return values;
};

/**
 * The options to name the gates' stored rule values with, keyed by rule slug.
 *
 * A rule whose options are fetched gets the options naming the values these gates store,
 * and nothing else: its list is too long to hold. Any other rule gets the list localised
 * with the page.
 *
 * Every surface that names a stored value reads through this — the summary cards and the
 * save panel alike — so a gate reads the same way wherever it is inspected.
 *
 * `fetchedOptions` holds only the fetched rules whose every value has an answer. A verdict
 * drawn from an ID's absence needs those: until the server has answered, a missing name
 * says nothing about whether the institution still exists.
 *
 * @param gates           The gates whose rules are to be named.
 * @param announceFailure Whether a failed request raises a notice.
 *
 * @return The options for each rule, and the fully answered fetched ones alone.
 */
export function useAccessRuleOptionLists(
	gates: Gate[],
	announceFailure = true
): {
	options: Record< string, AccessRuleOption[] >;
	fetchedOptions: Record< string, AccessRuleOption[] >;
} {
	const rules = window.newspackAudienceContentGates?.available_access_rules ?? {};
	const { addNotice } = useDispatch( WIZARD_STORE_NAMESPACE );
	const stored = getStoredValues( gates, rules );
	const { options: namedOptions, named, failed } = useNamedAccessRuleValues( stored );
	// The rules these gates hold values for, as a string so the effect can depend on it.
	const asked = Object.keys( stored )
		.filter( slug => stored[ slug ].length )
		.join( ',' );

	useEffect( () => {
		// A rule that has since been answered in full may fail again later, and that
		// failure is news. Only a reader that asked about the rule can say it was answered.
		asked
			.split( ',' )
			.filter( slug => slug in named )
			.forEach( slug => announcedFailures.delete( slug ) );
		failed
			.filter( slug => announceFailure && ! announcedFailures.has( slug ) )
			.forEach( slug => {
				announcedFailures.add( slug );
				addNotice( {
					message: getAccessRuleOptionsFetchFailedNotice(),
					type: 'error',
					id: `rule-options-error-${ slug }`,
				} );
			} );
	}, [ failed, named, asked, announceFailure, addNotice ] );

	const options = useMemo(
		() => Object.fromEntries( Object.entries( rules ).map( ( [ slug, rule ] ) => [ slug, namedOptions[ slug ] ?? rule?.options ?? [] ] ) ),
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ namedOptions ]
	);
	return { options, fetchedOptions: named };
}

/**
 * The options for each rule, for the gate editor, which names stored values beside the
 * pickers that hold them. A picker says under its own field when a request failed, so
 * this reader raises no notice of its own.
 *
 * @param gates The gates whose rules are to be named.
 *
 * @return The options for each rule.
 */
export function useAccessRuleOptions( gates: Gate[] ): Record< string, AccessRuleOption[] > {
	return useAccessRuleOptionLists( gates, false ).options;
}
