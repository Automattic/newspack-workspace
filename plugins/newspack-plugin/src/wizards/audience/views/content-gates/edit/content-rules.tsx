/**
 * WordPress dependencies.
 */
import { CardDivider } from '@wordpress/components';
import { Fragment, useCallback, useEffect, useState } from '@wordpress/element';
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

interface ContentRulesProps {
	rules: GateContentRule[];
	onChange: ( rules: GateContentRule[] ) => void;
	isNewsletter?: boolean;
	// Shown inside the Post types row, under its options.
	postTypesExtra?: React.ReactNode;
}

export default function ContentRules( { rules, onChange, isNewsletter = false, postTypesExtra }: ContentRulesProps ) {
	// Rules this editor doesn't offer, such as a taxonomy rule from the Woo Memberships migration.
	// They get a row only on the gate that has them, and keep it while switched off, so turning
	// one off and on again before saving brings back what it held.
	const [ storedOnly, setStoredOnly ] = useState< GateContentRule[] >( () => rules.filter( isStoredOnly ) );
	useEffect( () => {
		const missing = rules.filter( rule => isStoredOnly( rule ) && ! storedOnly.some( stored => stored.slug === rule.slug ) );
		if ( missing.length ) {
			setStoredOnly( current => [ ...current, ...missing ] );
		}
	}, [ rules, storedOnly ] );

	const handleToggle = useCallback(
		( slug: string ) => {
			const hasRule = rules.find( r => r.slug === slug );
			if ( hasRule ) {
				onChange( rules.filter( r => r.slug !== slug ) );
				return;
			}
			const stored = storedOnly.find( r => r.slug === slug );
			onChange( [ ...rules, stored ?? { slug, value: availableContentRules[ slug ].default } ] );
		},
		[ rules, onChange, storedOnly ]
	);

	const handleChange = useCallback(
		( slug: string ) => ( v: GateContentRuleValue ) => {
			onChange( rules.map( r => ( r.slug === slug ? { ...r, value: v } : r ) ) );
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
		>
			{ slug === 'post_types' ? postTypesExtra : null }
		</ContentRule>
	);

	const rows = Object.keys( availableContentRules ).map( slug => ( {
		key: slug,
		includeOnly: !! availableContentRules[ slug ].include_only,
		node: renderRow( slug, availableContentRules[ slug ] ),
	} ) );

	const storedRows = storedOnly.map( stored => {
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
					: __( 'Set up outside this screen.', 'newspack-plugin' ),
			} ),
		};
	} );
	// After the taxonomy rules, ahead of the include-only ones such as Specific posts.
	const firstIncludeOnly = rows.findIndex( row => row.includeOnly );
	rows.splice( firstIncludeOnly === -1 ? rows.length : firstIncludeOnly, 0, ...storedRows );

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
