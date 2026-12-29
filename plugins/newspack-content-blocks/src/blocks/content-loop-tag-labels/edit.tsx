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
import { getTagLabels, hasLabelData, TagLabel } from '../content-loop/labels';

type EditProps = { context: { postId?: number }; isSelected: boolean };

const Edit = ( { context: { postId }, isSelected }: EditProps ) => {
	const post = useLoopPost( postId );
	const blockProps = useBlockProps( { className: 'newspack-tag-labels tag-labels' } );
	const labels: TagLabel[] = hasLabelData( post ) ? getTagLabels( post ) : [ { flag: __( 'Tag Label', 'newspack-content-blocks' ) } ];
	if ( ! labels.length ) {
		return (
			<EmptyLabel
				blockProps={ blockProps }
				isSelected={ isSelected }
				note={ __( 'This post has no tag labels.', 'newspack-content-blocks' ) }
			/>
		);
	}
	return (
		<div { ...blockProps }>
			{ labels.map( ( label, index ) =>
				label.link ? (
					<a key={ index } className="newspack-tag-label tag-label flag" href={ label.link } onClick={ event => event.preventDefault() }>
						{ label.flag }
					</a>
				) : (
					<span key={ index } className="newspack-tag-label tag-label flag">
						{ label.flag }
					</span>
				)
			) }
		</div>
	);
};

export default Edit;
