/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useBlockProps } from '@wordpress/block-editor';
import { RawHTML } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';

/**
 * Internal dependencies
 */
import { useLoopPost } from '../content-loop/context';
import { EmptyLabel } from '../content-loop/empty-label';
import { getCategoryLabel, hasLabelData } from '../content-loop/labels';

type EditProps = { context: { postId?: number }; isSelected: boolean };

const Edit = ( { context: { postId }, isSelected }: EditProps ) => {
	const post = useLoopPost( postId );
	const blockProps = useBlockProps( { className: 'cat-links' } );
	if ( ! hasLabelData( post ) ) {
		return (
			<div { ...blockProps }>
				<span>{ __( 'Category', 'newspack-content-blocks' ) }</span>
			</div>
		);
	}
	const category = getCategoryLabel( post );
	if ( category ) {
		return (
			<div { ...blockProps }>
				<RawHTML>{ decodeEntities( category ) }</RawHTML>
			</div>
		);
	}
	return <EmptyLabel blockProps={ blockProps } isSelected={ isSelected } note={ __( 'This post has no category.', 'newspack-content-blocks' ) } />;
};

export default Edit;
