/**
 * WordPress dependencies.
 */
import { __ } from '@wordpress/i18n';
import { TextControl } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { FormTokenField } from '../../../../../../packages/components/src';
import { getOptionsGrantingNobodyNotice } from '../../../../../content-gate/access-rule-options';
import { isOptionBackedAccessRule } from '../../../../../content-gate/access-rule-option-sources';
import AccessRuleOptionsNotices from '../../../../../content-gate/components/access-rule-options-notices';
import AccessRuleValueNotice from '../../../../../content-gate/components/access-rule-value-notice';
import OneTimePurchaseRuleControl from '../../../../../content-gate/components/one-time-purchase-rule-control';
import RangeRuleControl from '../../../../../content-gate/components/range-rule-control';
import { useAccessRuleOptionPicker } from '../../../../../content-gate/use-access-rule-option-picker';
import { getAccessRuleValueNotice, getFreeTextAccessRuleHelp, getUntrustedAccessRuleNotice, isAccessRulePickerInert } from '../utils';

/**
 * The picker for a rule whose value is a list of options.
 */
function OptionsRuleControl( { slug, rule, value, onChange }: GateRuleControlProps & { rule: AccessRule } ) {
	const selected = Array.isArray( value ) ? value : [];
	const picker = useAccessRuleOptionPicker( {
		slug,
		value: selected,
		onChange,
		isRemote: Boolean( rule.has_remote_options ),
		localOptions: rule.options ?? [],
	} );
	// Both the caution and the inert state come from the shared module, so this picker
	// and the block editor's reach the same verdict on one stored value.
	const valueNotice = getAccessRuleValueNotice( rule, value, picker.hasOptions );
	const notice = valueNotice ?? getOptionsGrantingNobodyNotice( picker.options, selected );
	return (
		<>
			<AccessRuleValueNotice label={ rule.name } notice={ notice }>
				<FormTokenField
					hideLabelFromVision
					label={ rule.name }
					disabled={ isAccessRulePickerInert( rule, value, picker.hasOptions ) }
					// The line under a list cut short on focus says the same, so it stands in.
					description={
						valueNotice || ( picker.hasMore && ! picker.isSearch ) ? undefined : __( 'Search by name or ID.', 'newspack-plugin' )
					}
					{ ...picker.fieldProps }
					__next40pxDefaultSize
				/>
			</AccessRuleValueNotice>
			{ /* A value of the wrong shape is named above; these name stored IDs the rule
			     cannot describe or marks as ineligible, which is a different state and can
			     coexist with none of the others. */ }
			<AccessRuleOptionsNotices slug={ slug } picker={ picker } value={ selected } />
		</>
	);
}

export default function AccessRuleControl( { slug, value, onChange }: GateRuleControlProps ) {
	const rule = window.newspackAudienceContentGates.available_access_rules[ slug ];

	if ( ! rule ) {
		return null;
	}
	if ( rule.is_boolean ) {
		// No control to render, but a field the server doesn't manage still needs saying.
		const untrustedNotice = getUntrustedAccessRuleNotice( rule, value );
		return untrustedNotice ? <p className="newspack-access-rule-values-notice">{ untrustedNotice }</p> : null;
	}
	if ( 'one_time_purchase' === slug ) {
		return <OneTimePurchaseRuleControl value={ value } onChange={ onChange } TokenField={ FormTokenField } />;
	}
	if ( rule.is_range ) {
		return <RangeRuleControl config={ rule } value={ value } onChange={ onChange } />;
	}
	if ( isOptionBackedAccessRule( rule.options ?? [], rule.has_options ) ) {
		return <OptionsRuleControl slug={ slug } rule={ rule } value={ value } onChange={ onChange } />;
	}
	// Only the untrusted-key verdict applies here; the help text already covers an empty value.
	const valueNotice = getUntrustedAccessRuleNotice( rule, value );
	return (
		<AccessRuleValueNotice label={ rule.name } notice={ valueNotice }>
			<TextControl
				hideLabelFromVision
				label={ rule.name }
				help={ getFreeTextAccessRuleHelp( rule, value ) }
				value={ 'string' === typeof value ? value : '' }
				onChange={ onChange }
				__next40pxDefaultSize
			/>
		</AccessRuleValueNotice>
	);
}
