/**
 * WordPress dependencies
 */
import { __experimentalSpacer as Spacer, __experimentalText as Text, VisuallyHidden } from '@wordpress/components'; // eslint-disable-line @wordpress/no-unsafe-wp-apis
import { useSelect } from '@wordpress/data';
import { createPortal, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { useSubtitle } from '../utils/use-subtitle';

/**
 * Find the card with the post's title in the editor's Post sidebar. Going through
 * the title's actions button leaves out the card of the revisions screen, which
 * shows another version of the post.
 */
const findTitleCard = () => document.querySelector( '.editor-post-summary .editor-all-actions-button' )?.closest( '.editor-post-card-panel' ) ?? null;

/**
 * The title's card, or null while the sidebar doesn't show it. The editor makes a
 * new card each time the sidebar or its Post tab opens, and has no event for it.
 */
const useTitleCard = () => {
	const [ card, setCard ] = useState< Element | null >( null );
	useEffect( () => {
		const update = () => setCard( findTitleCard() );
		update();
		const observer = new MutationObserver( update );
		observer.observe( document.body, { childList: true, subtree: true } );
		return () => observer.disconnect();
	}, [] );
	return card;
};

/**
 * The portal adds the text after the card's own content, so no core node moves.
 * The side margins are the width of the title's icon and of its actions button,
 * each with its gap, so the text lines up with the title.
 */
const Subtitle = ( { subtitle }: { subtitle: string } ) => {
	const card = useTitleCard();
	return (
		card &&
		createPortal(
			<Spacer marginX={ 8 } marginBottom={ 0 }>
				<Text as="p" lineHeight="20px" style={ { overflowWrap: 'anywhere' } }>
					<VisuallyHidden as="span">{ __( 'Subtitle:', 'newspack-block-theme' ) } </VisuallyHidden>
					{ subtitle }
				</Text>
			</Spacer>,
			card
		)
	);
};

/**
 * Shows the post's subtitle, with its unsaved changes, under the title in the
 * editor's Post sidebar. Only posts have a subtitle.
 */
export const SidebarSubtitle = () => {
	const postId = useSelect( select => {
		// The editor selectors are untyped for string-keyed stores; assert at the store boundary.
		const editor = select( 'core/editor' ) as {
			getCurrentPostType: () => string | null;
			getCurrentPostId: () => number | null;
		};
		return editor.getCurrentPostType() === 'post' ? editor.getCurrentPostId() : null;
	}, [] );
	return postId ? <PostSubtitle postId={ postId } /> : null;
};

const PostSubtitle = ( { postId }: { postId: number } ) => {
	const subtitle = useSubtitle( postId ).trim();
	return subtitle ? <Subtitle subtitle={ subtitle } /> : null;
};
