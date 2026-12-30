/**
 * WordPress dependencies.
 */
import { CardBody, CardDivider } from '@wordpress/components';
import { Fragment, useCallback, useMemo } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import ContentRule from './content-rule';
import { getContentRuleConfig } from '../utils';

const availableContentRules = window.newspackAudienceContentGates.available_content_rules || {};

// The newsletter rule is offered only while the ESP answers for its lists, and the newsletter
// wizard owns it, so it never shows as a row of its own here.
const isStoredOnly = ( rule: GateContentRule ) => 'newsletters' !== rule.slug && ! availableContentRules[ rule.slug ];

// Put a rule back where it was saved, so switching it off and on leaves the gate as it was.
// Order counts as a change, both to the form and to the server when it checks whether an
// inactive gate's rules are unchanged.
const insertAtSavedPosition = ( rules: GateContentRule[], rule: GateContentRule, savedRules: GateContentRule[] ) => {
	const positionOf = ( slug: string ) => savedRules.findIndex( saved => saved.slug === slug );
	const position = positionOf( rule.slug );
	const before = position === -1 ? -1 : rules.findIndex( other => positionOf( other.slug ) > position );
	return before === -1 ? [ ...rules, rule ] : [ ...rules.slice( 0, before ), rule, ...rules.slice( before ) ];
};

interface ContentRulesProps {
	rules: GateContentRule[];
	// The rules as last saved on the gate.
	savedRules?: GateContentRule[];
	onChange: ( rules: GateContentRule[] ) => void;
	isNewsletter?: boolean;
	// Whether a premium newsletter gate still needs a list before it can be saved.
	isMissingLists?: boolean;
	// Shown inside the Post types row, even while the rule is off.
	postTypesExtra?: React.ReactNode;
}

export default function ContentRules( {
	rules,
	savedRules = [],
	onChange,
	isNewsletter = false,
	isMissingLists = false,
	postTypesExtra,
}: ContentRulesProps ) {
	// Rules this editor doesn't offer, such as a taxonomy rule from the Woo Memberships migration.
	// They get a row only on the gate that has them, and keep it while switched off, so turning
	// one off and on again before saving brings back what it held.
	const storedOnly = useMemo(
		() =>
			[ ...savedRules, ...rules ].filter(
				( rule, index, all ) => isStoredOnly( rule ) && all.findIndex( other => other.slug === rule.slug ) === index
			),
		[ savedRules, rules ]
	);

	const handleToggle = useCallback(
		( slug: string ) => {
			const hasRule = rules.find( r => r.slug === slug );
			if ( hasRule ) {
				onChange( rules.filter( r => r.slug !== slug ) );
				return;
			}
			const stored = storedOnly.find( r => r.slug === slug );
			onChange(
				stored ? insertAtSavedPosition( rules, stored, savedRules ) : [ ...rules, { slug, value: availableContentRules[ slug ].default } ]
			);
		},
		[ rules, onChange, savedRules, storedOnly ]
	);

	const handleChange = useCallback(
		( slug: string ) => ( v: GateContentRuleValue ) => {
			// The newsletter editor always shows its control, even on a gate stored without the rule.
			onChange(
				rules.some( r => r.slug === slug ) ? rules.map( r => ( r.slug === slug ? { ...r, value: v } : r ) ) : [ ...rules, { slug, value: v } ]
			);
		},
		[ onChange, rules ]
	);

	const handleChangeExclusion = useCallback(
		( slug: string ) => ( e: boolean ) => {
			onChange( rules.map( r => ( r.slug === slug ? { ...r, exclusion: e } : r ) ) );
		},
		[ onChange, rules ]
	);

	const renderRow = ( slug: string, config: ContentRule ) => (
		<ContentRule
			config={ config }
			enabled={ rules.some( r => r.slug === slug ) }
			rule={ rules.find( r => r.slug === slug ) }
			slug={ slug }
			onChange={ handleChange( slug ) }
			onChangeExclusion={ handleChangeExclusion( slug ) }
			onToggle={ handleToggle }
			isNewsletter={ isNewsletter }
			isMissingLists={ isMissingLists }
		>
			{ slug === 'post_types' ? postTypesExtra : null }
		</ContentRule>
	);

	const rows = Object.keys( availableContentRules ).map( slug => ( {
		key: slug,
		includeOnly: !! availableContentRules[ slug ].include_only,
		node: renderRow( slug, availableContentRules[ slug ] ),
	} ) );

	// The newsletter editor has no toggles, so a row here would be a card with nothing to act on.
	const storedRows = ( isNewsletter ? [] : storedOnly ).map( stored => {
		const config = getContentRuleConfig( stored.slug );
		return {
			key: stored.slug,
			includeOnly: false,
			node: renderRow( stored.slug, {
				name: config?.name || stored.slug,
				default: stored.value,
				value: stored.value,
				...config,
				description: config?.unavailable
					? __( 'This taxonomy is no longer on this site.', 'newspack-plugin' )
					: __( 'Not available on new gates. Turning it off removes it once saved.', 'newspack-plugin' ),
			} ),
		};
	} );
	// After the taxonomy rules, ahead of the include-only ones such as Specific posts.
	const firstIncludeOnly = rows.findIndex( row => row.includeOnly );
	rows.splice( firstIncludeOnly === -1 ? rows.length : firstIncludeOnly, 0, ...storedRows );

	// No lists rule is offered when the email provider's lists aren't available.
	if ( isNewsletter && ! rows.length ) {
		return (
			<CardBody size="small">
				<p className="newspack-content-gates__lists-help">
					{ __( 'Lists aren’t available from the email provider. Any already chosen are kept.', 'newspack-plugin' ) }
				</p>
			</CardBody>
		);
	}

	return (
		<>
			{ rows.map( ( row, index ) => (
				<Fragment key={ row.key }>
					{ row.node }
					{ index < rows.length - 1 && <CardDivider /> }
				</Fragment>
			) ) }
		</>
	);
}
