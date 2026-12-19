/**
 * The rules behind the editor's unsupported-feature notices.
 *
 * Kept apart from the component that draws them so they can be read, and
 * tested, as what they are: a list of what a newsletter cannot carry into an
 * email, which depends on the engine the site renders through.
 */

/**
 * External dependencies
 */
import { every, some } from 'lodash';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { isWooRendererActive } from './renderer';

export interface BlockAttributes {
	align?: string;
	verticalAlignment?: string;
	__nestedGroupWarning?: boolean;
	__nestedColumnWarning?: boolean;
	content: string;
	dropCap?: boolean;
	ref?: number;
	[ key: string ]: unknown;
}

export interface EditorBlock {
	name: string;
	clientId: string;
	attributes: BlockAttributes;
	innerBlocks: EditorBlock[];
}

export interface BlockValidationProps {
	name: string;
	attributes: BlockAttributes;
	block: { clientId: string };
}

const handleSideAlignment = ( warnings: string[], props: BlockValidationProps ) => {
	if ( props.attributes.align === 'left' || props.attributes.align === 'right' ) {
		warnings.push( __( 'Side alignment', 'newspack-newsletters' ) );
	}
	return warnings;
};

const isCenterAligned = ( block: EditorBlock ) => block.attributes.verticalAlignment === 'center';

/**
 * The warnings shown on a block, exported for the unit tests.
 *
 * @param {BlockValidationProps} props The block's editor props.
 * @return {string[]} The warnings to show, which is empty for a block with none.
 */
export const getWarnings = ( props: BlockValidationProps ) => {
	let warnings: string[] = [];
	switch ( props.name ) {
		case 'core/group':
			if ( props.attributes.__nestedGroupWarning && ! isWooRendererActive() ) {
				warnings.push( __( 'Nested group', 'newspack-newsletters' ) );
			}
			break;

		// `vertical-align='middle'` will only work if all columns are middle-aligned.
		// This is different in Gutenberg, because it uses flexbox layout (not available in email HTML).
		//
		// If a user chooses middle-alignment of a column, they will be prompted to
		// middle-align all of the columns.
		//
		// Middle alignment option should be removed from the UI for a single column, when that's
		// handled by the block editor filters.
		case 'core/columns':
			const getBlock = select( 'core/block-editor' ).getBlock as ( clientId: string ) => EditorBlock | null;
			const block = getBlock( props.block.clientId );
			if ( block ) {
				const { innerBlocks } = block;
				const isAnyColumnCenterAligned = some( innerBlocks, isCenterAligned );
				const areAllColumnsCenterAligned = every( innerBlocks, isCenterAligned );
				if ( isAnyColumnCenterAligned && ! areAllColumnsCenterAligned ) {
					warnings.push( __( 'Unequal middle alignment. All or none of the columns should be middle-aligned.', 'newspack-newsletters' ) );
				}
			}
			break;

		case 'core/column':
			if ( props.attributes.__nestedColumnWarning && ! isWooRendererActive() ) {
				warnings.push( __( 'Nested columns', 'newspack-newsletters' ) );
			}
			break;

		case 'core/image':
			warnings = handleSideAlignment( warnings, props );
			if ( props.attributes.align === 'full' ) {
				warnings.push( __( 'Full width', 'newspack-newsletters' ) );
			}
			break;

		case 'core/paragraph':
			if ( props.attributes.content.indexOf( '<img' ) >= 0 ) {
				warnings.push( __( 'Inline image', 'newspack-newsletters' ) );
			}
			if ( props.attributes.dropCap ) {
				warnings.push( __( 'Drop cap', 'newspack-newsletters' ) );
			}
			break;
	}
	return warnings;
};
