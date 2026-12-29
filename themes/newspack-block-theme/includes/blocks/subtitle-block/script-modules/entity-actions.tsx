/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { SubtitleForm } from '../components/subtitle-form';

type PostItem = {
	id: number;
	status?: string;
	permissions?: { update?: boolean };
	meta?: Record< string, string | undefined >;
};

type RenderModalProps = {
	items: PostItem[];
	closeModal?: () => void;
	onActionPerformed?: ( items: PostItem[] ) => void;
};

/**
 * The JavaScript parts of the post actions registered in Subtitle_Block, keyed
 * by action id. The conditions are those of core's Rename action. The label is
 * also the modal's title.
 */
export default {
	'newspack-rename-subtitle': {
		label: ( [ { meta } ]: PostItem[] ) =>
			meta && ! meta[ newspack_block_theme_subtitle_block.post_meta_name ]?.trim()
				? __( 'Add subtitle', 'newspack-block-theme' )
				: __( 'Rename subtitle', 'newspack-block-theme' ),
		isEligible: ( post: PostItem ) => post.status !== 'trash' && !! post.permissions?.update,
		RenderModal: ( { items, closeModal, onActionPerformed }: RenderModalProps ) => (
			<SubtitleForm postId={ items[ 0 ].id } closeModal={ closeModal } onSaved={ () => onActionPerformed?.( items ) } />
		),
	},
};
