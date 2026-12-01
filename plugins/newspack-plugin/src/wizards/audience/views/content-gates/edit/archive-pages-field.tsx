/**
 * WordPress dependencies.
 */
import { useInstanceId } from '@wordpress/compose';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { FormTokenField } from '../../../../../../packages/components/src';
import type { TokenItem } from '../../../../../content-gate/access-rule-options';
import { POST_TYPE_ARCHIVES_RULE, getArchivePageOptions, getStoredArchivePages } from '../utils';

interface ArchivePagesFieldProps {
	rules: GateArchiveRule[];
	onChange: ( rules: GateArchiveRule[] ) => void;
	selectedPostTypes: string[];
}

type ArchivePagesPickerProps = Omit< ArchivePagesFieldProps, 'selectedPostTypes' > & {
	offered: ReturnType< typeof getArchivePageOptions >;
};

function ArchivePagesPicker( { rules, onChange, offered }: ArchivePagesPickerProps ) {
	const descriptionId = useInstanceId( ArchivePagesPicker, 'newspack-archive-pages-description' );
	const stored = getStoredArchivePages( rules );

	// Tokens are matched back to post types by label, so names that repeat carry the slug.
	const labelFor = ( option: { label: string; value: string } ) => {
		const label = sprintf(
			// translators: %s: post type name, e.g. Collections.
			__( '%s page', 'newspack-plugin' ),
			option.label
		);
		return offered.filter( other => other.label === option.label ).length > 1
			? sprintf(
					// translators: 1: archive page name, e.g. Collections page, 2: post type slug.
					__( '%1$s (%2$s)', 'newspack-plugin' ),
					label,
					option.value
			  )
			: label;
	};
	const value = offered.filter( option => stored.includes( option.value ) ).map( labelFor );

	const handleChange = ( tokens: ( string | TokenItem )[] ) => {
		const labels = tokens.map( token => ( typeof token === 'string' ? token : token.value ) );
		const chosen = offered.filter( option => labels.includes( labelFor( option ) ) ).map( option => option.value );
		const kept = stored.filter( v => ! offered.some( option => option.value === v ) );
		const next = [ ...kept, ...chosen ];
		const others = rules.filter( rule => rule.slug !== POST_TYPE_ARCHIVES_RULE );
		onChange( next.length ? [ ...others, { slug: POST_TYPE_ARCHIVES_RULE, value: next } ] : others );
	};

	const label = __( 'Archive pages', 'newspack-plugin' );
	return (
		// A named group, because core's FormTokenField takes no description of its own.
		<div role="group" aria-label={ label } aria-describedby={ descriptionId }>
			<FormTokenField
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				__experimentalAutoSelectFirstMatch
				__experimentalExpandOnFocus
				__experimentalShowHowTo={ false }
				label={ label }
				placeholder={ __( 'Click to select, type to search', 'newspack-plugin' ) }
				value={ value }
				suggestions={ offered.map( labelFor ) }
				messages={ {
					added: __( 'Item added.', 'newspack-plugin' ),
					removed: __( 'Item removed.', 'newspack-plugin' ),
					remove: __( 'Remove item', 'newspack-plugin' ),
					__experimentalInvalid: __( 'Not a selectable archive page. Pick one from the list.', 'newspack-plugin' ),
				} }
				__experimentalValidateInput={ ( token: string ) => offered.some( option => labelFor( option ) === token ) }
				onChange={ handleChange }
			/>
			<p id={ descriptionId } className="newspack-form-token-field__help">
				{ __( 'Readers without access see the gate instead of the list on these pages.', 'newspack-plugin' ) }
			</p>
		</div>
	);
}

/**
 * The archive pages a gate stands in for, chosen under the Post types rule. Offers the archive
 * pages of post types the rule includes, plus any the gate already stores, so a stored choice
 * stays visible and removable. Values the site doesn't offer right now stay stored, so a choice
 * survives a module being switched off and on.
 */
export default function ArchivePagesField( { rules, onChange, selectedPostTypes }: ArchivePagesFieldProps ) {
	const offered = getArchivePageOptions( selectedPostTypes, rules );
	return offered.length ? <ArchivePagesPicker rules={ rules } onChange={ onChange } offered={ offered } /> : null;
}
