/**
 * Content Gate component.
 */

/**
 * WordPress dependencies.
 */
import { __, _x, sprintf } from '@wordpress/i18n';
import {
	CheckboxControl,
	__experimentalToggleGroupControl as ToggleGroupControl, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack, // eslint-disable-line @wordpress/no-unsafe-wp-apis
} from '@wordpress/components';

/**
 * Internal dependencies
 */
import ContentRuleControlTokenField from './content-rule-control-tokenfield';
import UnavailableRule from './unavailable-rule';
import { getContentRuleConfig } from '../utils';
import { Grid } from '../../../../../../packages/components/src';
import PublishedAgeRuleControl from '../../../../../content-gate/components/published-age-rule-control';
import { PUBLISHED_AGE_RULE, formatPublishedAge } from '../../../../../content-gate/utils/published-age';

export default function ContentRuleControl( { slug, value, exclusion, onChange, onChangeExclusion, isStatic = false }: GateRuleControlProps ) {
	const rule = getContentRuleConfig( slug );
	if ( rule?.unavailable ) {
		return <UnavailableRule slug={ slug } value={ value } showHelp={ ! isStatic } />;
	}
	if ( rule && PUBLISHED_AGE_RULE === slug ) {
		return isStatic ? (
			<p>
				<strong>
					{ sprintf(
						// translators: %s: rule name, "Publication date".
						_x( '%s:', 'content rule label', 'newspack-plugin' ),
						rule.name
					) }
				</strong>{ ' ' }
				{ formatPublishedAge( value ) }
			</p>
		) : (
			<PublishedAgeRuleControl className="newspack-content-gates__content-rule-control" value={ value } onChange={ onChange } />
		);
	}
	// How "Restrict all lists" is stored on a premium newsletter gate. The site offers no lists
	// rule while the email provider's lists can't be loaded, and the gate still covers them all.
	if ( isStatic && slug === 'newsletters' && Array.isArray( value ) && value.length === 0 ) {
		return (
			<p>
				<strong>
					{ sprintf(
						// translators: 1: rule name, 2: includes or excludes
						__( '%1$s %2$s:', 'newspack-plugin' ),
						rule?.name ?? __( 'Lists', 'newspack-plugin' ),
						__( 'include', 'newspack-plugin' )
					) }
				</strong>{ ' ' }
				{ __( 'All lists', 'newspack-plugin' ) }
			</p>
		);
	}
	if ( ! rule || ! Array.isArray( value ) ) {
		return null;
	}
	// No REST route to look the names up: a taxonomy that isn't show_in_rest. Print the raw IDs rather than guess an endpoint.
	const hasNoLookup = ! rule.endpoint && ! ( rule.options && rule.options.length > 0 ) && ! [ 'category', 'post_tag' ].includes( slug );
	const showStoredIds = hasNoLookup && ! window.newspackAudienceContentGates?.available_content_rules?.[ slug ];
	if ( isStatic ) {
		if ( hasNoLookup ) {
			return (
				<p>
					<strong>
						{ sprintf(
							// translators: 1: rule name, 2: includes or excludes
							__( '%1$s %2$s:', 'newspack-plugin' ),
							rule.name,
							exclusion ? __( 'exclude', 'newspack-plugin' ) : __( 'include', 'newspack-plugin' )
						) }
					</strong>{ ' ' }
					{ value.join( ', ' ) }
				</p>
			);
		}
		return rule.options && rule.options.length > 0 ? (
			<p>
				<strong>
					{ sprintf(
						// translators: 1: rule name, 2: includes or excludes
						__( '%1$s %2$s:', 'newspack-plugin' ),
						rule.name,
						exclusion ? __( 'exclude', 'newspack-plugin' ) : __( 'include', 'newspack-plugin' )
					) }
				</strong>{ ' ' }
				{ value.map( v => rule.options?.find( option => option.value === v )?.label ).join( ', ' ) }
			</p>
		) : (
			<ContentRuleControlTokenField slug={ slug } value={ value } exclusion={ exclusion } onChange={ onChange } isStatic={ true } />
		);
	}
	return (
		<VStack className="newspack-content-gates__content-rule-control" spacing={ 4 }>
			{ ! rule.include_only && (
				<ToggleGroupControl
					label={ __( 'Mode', 'newspack-plugin' ) }
					value={ exclusion ? 'exclude' : 'include' }
					onChange={ () => onChangeExclusion?.( exclusion ? false : true ) }
					hideLabelFromVision
					isBlock
					__next40pxDefaultSize
				>
					<ToggleGroupControlOption label={ __( 'Include', 'newspack-plugin' ) } value="include" />
					<ToggleGroupControlOption label={ __( 'Exclude', 'newspack-plugin' ) } value="exclude" />
				</ToggleGroupControl>
			) }
			{ showStoredIds && (
				<p>
					{ sprintf(
						// translators: %s: comma-separated term IDs.
						__( 'Stored terms: %s', 'newspack-plugin' ),
						value.join( ', ' )
					) }
				</p>
			) }
			{ rule.options && rule.options.length > 0 && (
				<Grid columns={ 2 } gutter={ 8 }>
					{ ( rule.options || [] ).map( ( option: { value: string; label: string; help?: string } ) => (
						<CheckboxControl
							key={ option.value }
							label={ option.label }
							help={ option.help }
							checked={ value.includes( option.value ) }
							onChange={ () =>
								onChange( value.includes( option.value ) ? value.filter( v => v !== option.value ) : [ ...value, option.value ] )
							}
						/>
					) ) }
				</Grid>
			) }
			{ ! showStoredIds && ! ( rule.options && rule.options.length > 0 ) && (
				<ContentRuleControlTokenField slug={ slug } value={ value } onChange={ onChange } exclusion={ exclusion } />
			) }
		</VStack>
	);
}
