/**
 * WordPress dependencies
 */
import {
	BlockContextProvider,
	store as blockEditorStore,
	useBlockProps,
	useInnerBlocksProps,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalUseBlockPreview as useBlockPreview,
} from '@wordpress/block-editor';
import { store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
import { memo, useContext, useMemo, useState } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { LoopPostsContext, LoopPost } from '../content-loop/context';
import { HidesSponsorBylineContext } from '../content-loop/hides-sponsor-byline';
import { canBylineShowSponsors, isSponsorBylineSuperseded } from '../content-loop/sponsor-byline';
import { getAllowedBlocks } from './allowed-blocks';
import { hasSeparators, SEPARATOR_CLASS_NAME, type ItemAttributes } from './separator';

type BlockList = unknown[];

const ItemInnerBlocks = () => {
	const allowedBlocks = useMemo( () => {
		const allowed = getAllowedBlocks();
		return allowed.length ? allowed : undefined;
	}, [] );
	const innerBlocksProps = useInnerBlocksProps(
		{ className: 'newspack-content-loop__item' },
		{ allowedBlocks, templateLock: false, __unstableDisableLayoutClassNames: true }
	);
	return <article { ...innerBlocksProps } />;
};

const getPreviewLabel = ( post: LoopPost ): string => {
	const title = ( post.post as { title?: string | { rendered?: string; raw?: string } } | undefined )?.title;
	const text = typeof title === 'string' ? title : title?.rendered ?? title?.raw ?? '';
	const plain = decodeEntities( text.replace( /<[^>]*>/g, '' ) ).trim();
	return plain
		? /* translators: %s: post title. */ sprintf( __( 'Edit the layout on “%s”', 'newspack-content-blocks' ), plain )
		: __( 'Edit the layout on an untitled post', 'newspack-content-blocks' );
};

const ItemPreview = ( {
	blocks,
	post,
	isHidden,
	onActivate,
}: {
	blocks: BlockList;
	post: LoopPost;
	isHidden: boolean;
	onActivate: ( id: number ) => void;
} ) => {
	const blockPreviewProps = useBlockPreview( { blocks, props: { className: 'newspack-content-loop__item' } } );
	const activate = () => onActivate( post.id );
	return (
		<div
			{ ...blockPreviewProps }
			tabIndex={ 0 }
			role="button"
			aria-label={ getPreviewLabel( post ) }
			onClick={ activate }
			onKeyDown={ event => {
				if ( event.key === 'Enter' || event.key === ' ' ) {
					event.preventDefault();
					activate();
				}
			} }
			style={ { display: isHidden ? 'none' : undefined } }
		/>
	);
};

const MemoizedItemPreview = memo( ItemPreview );

const Edit = ( {
	clientId,
	attributes,
	__unstableLayoutClassNames: layoutClassNames,
}: {
	clientId: string;
	attributes?: ItemAttributes;
	__unstableLayoutClassNames?: string;
} ) => {
	const posts = useContext( LoopPostsContext );
	const [ activePostId, setActivePostId ] = useState< number | null >( null );
	const blocks = useSelect(
		select => ( select( blockEditorStore ) as unknown as { getBlocks: ( id: string ) => BlockList } ).getBlocks( clientId ),
		[ clientId ]
	);
	const blockProps = useBlockProps( { className: layoutClassNames } );

	const contexts = useMemo( () => posts.map( post => ( { postId: post.id, postType: post.type } ) ), [ posts ] );
	const firstPost = posts[ 0 ];
	const bylineCanShowSponsors = useSelect(
		select =>
			firstPost
				? canBylineShowSponsors(
						(
							select( coreStore ) as unknown as {
								getEditedEntityRecord: ( kind: string, name: string, id: number ) => object | null;
							}
						 ).getEditedEntityRecord( 'postType', firstPost.type, firstPost.id )
				  )
				: false,
		[ firstPost?.type, firstPost?.id ]
	);
	const hidesSponsorByline = useMemo(
		() => isSponsorBylineSuperseded( blocks as Parameters< typeof isSponsorBylineSuperseded >[ 0 ], bylineCanShowSponsors ),
		[ blocks, bylineCanShowSponsors ]
	);

	if ( ! posts.length ) {
		return (
			<div { ...blockProps }>
				<ItemInnerBlocks />
			</div>
		);
	}

	const editablePostId = posts.some( post => post.id === activePostId ) ? activePostId : posts[ 0 ].id;
	const showsSeparators = hasSeparators( attributes );

	return (
		<div { ...blockProps }>
			<HidesSponsorBylineContext.Provider value={ hidesSponsorByline }>
				{ posts.map( ( post, index ) => (
					<BlockContextProvider key={ post.id } value={ contexts[ index ] }>
						{ showsSeparators && index > 0 ? <hr className={ SEPARATOR_CLASS_NAME } /> : null }
						{ post.id === editablePostId ? <ItemInnerBlocks /> : null }
						<MemoizedItemPreview blocks={ blocks } post={ post } isHidden={ post.id === editablePostId } onActivate={ setActivePostId } />
					</BlockContextProvider>
				) ) }
			</HidesSponsorBylineContext.Provider>
		</div>
	);
};

export default Edit;
