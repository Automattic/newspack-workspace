/**
 * Content Gate component.
 */

/**
 * WordPress dependencies.
 */
import { CardBody, ToggleControl } from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import ContentRuleControl from './content-rule-control';

export default function ContentRule( {
	config,
	enabled,
	onToggle = () => {},
	rule,
	slug,
	onChange,
	onChangeExclusion,
	isNewsletter = false,
	isMissingLists = false,
	children,
}: GateContentRuleProps ) {
	const listsHelpId = useInstanceId( ContentRule, 'newspack-content-gates-lists-help' );
	const control = (
		<ContentRuleControl
			slug={ slug }
			exclusion={ rule?.exclusion ?? false }
			value={ rule?.value ?? config.default }
			onChange={ onChange }
			onChangeExclusion={ onChangeExclusion }
		/>
	);

	return (
		<CardBody size="small">
			{ isNewsletter ? (
				// A named group, because core's FormTokenField takes no description before WordPress 7.1.
				<div role="group" aria-label={ config.name } aria-describedby={ listsHelpId }>
					{ control }
					{ /* Always rendered so it is an established live region by the time the text appears. */ }
					<div id={ listsHelpId } role="status" className="newspack-content-gates__lists-help">
						{ isMissingLists && __( 'Choose at least one list.', 'newspack-plugin' ) }
					</div>
				</div>
			) : (
				<ToggleControl label={ config.name } help={ config.description } checked={ enabled } onChange={ () => onToggle( slug ) } />
			) }
			{ ! isNewsletter && enabled && control }
			{ children && <div className="newspack-content-gates__rule-extra">{ children }</div> }
		</CardBody>
	);
}
