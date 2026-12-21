/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useBlockProps } from '@wordpress/block-editor';

/**
 * Internal dependencies
 */
import { useLoopPost } from '../content-loop/context';
import { EmptyLabel } from '../content-loop/empty-label';
import { getSponsorFlag, hasLabelData } from '../content-loop/labels';

type EditProps = { context: { postId?: number }; isSelected: boolean };

const Edit = ( { context: { postId }, isSelected }: EditProps ) => {
	const post = useLoopPost( postId );
	const blockProps = useBlockProps( { className: 'cat-links sponsor-label' } );
	const flag = hasLabelData( post ) ? getSponsorFlag( post ) : __( 'Sponsored', 'newspack-content-blocks' );
	if ( flag ) {
		return (
			<div { ...blockProps }>
				<span className="flag">{ flag }</span>
			</div>
		);
	}
	return <EmptyLabel blockProps={ blockProps } isSelected={ isSelected } note={ __( "This post isn't sponsored.", 'newspack-content-blocks' ) } />;
};

export default Edit;
