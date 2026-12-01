/**
 * WordPress dependencies.
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import FormTokenField from '../../../../../../packages/components/src/form-token-field';

const ARCHIVE_SLUG = 'post_type_archives';

interface ArchivePagesFieldProps {
	rules: GateArchiveRule[];
	onChange: ( rules: GateArchiveRule[] ) => void;
	selectedPostTypes: string[];
}

/**
 * The archive pages a gate stands in for, chosen under the Post types rule. Offers the archive
 * pages of post types the rule includes, plus any the gate already stores, so a stored choice
 * stays visible and removable. Values the site doesn't offer right now stay stored, so a choice
 * survives a module being switched off and on.
 */
export default function ArchivePagesField( { rules, onChange, selectedPostTypes }: ArchivePagesFieldProps ) {
	const options = window.newspackAudienceContentGates?.available_archive_rules?.[ ARCHIVE_SLUG ]?.options ?? [];
	const stored = rules.find( rule => rule.slug === ARCHIVE_SLUG )?.value ?? [];
	const offered = options.filter( option => selectedPostTypes.includes( option.value ) || stored.includes( option.value ) );
	if ( ! offered.length ) {
		return null;
	}

	const labelFor = ( option: { label: string } ) =>
		sprintf(
			// translators: %s: post type name, e.g. Collections.
			__( '%s page', 'newspack-plugin' ),
			option.label
		);
	const value = offered.filter( option => stored.includes( option.value ) ).map( labelFor );

	const handleChange = ( tokens: ( string | { value: string } )[] ) => {
		const labels = tokens.map( token => ( typeof token === 'string' ? token : token.value ) );
		const chosen = offered.filter( option => labels.includes( labelFor( option ) ) ).map( option => option.value );
		const kept = stored.filter( v => ! offered.some( option => option.value === v ) );
		const next = [ ...kept, ...chosen ];
		const others = rules.filter( rule => rule.slug !== ARCHIVE_SLUG );
		onChange( next.length ? [ ...others, { slug: ARCHIVE_SLUG, value: next } ] : others );
	};

	return (
		<FormTokenField
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			__experimentalExpandOnFocus
			__experimentalShowHowTo={ false }
			label={ __( 'Archive pages', 'newspack-plugin' ) }
			description={ __( 'Readers without access see the gate instead of the list on these pages.', 'newspack-plugin' ) }
			value={ value }
			suggestions={ offered.map( labelFor ) }
			__experimentalValidateInput={ ( token: string ) => offered.some( option => labelFor( option ) === token ) }
			onChange={ handleChange }
		/>
	);
}
