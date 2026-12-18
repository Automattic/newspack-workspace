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
import { useSelect } from '@wordpress/data';
import { memo, useContext, useMemo, useState } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { LoopPostsContext, LoopPost } from '../content-loop/context';
import { getAllowedBlocks } from './allowed-blocks';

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
			onClick={ activate }
			onKeyPress={ activate }
			style={ { display: isHidden ? 'none' : undefined } }
		/>
	);
};

const MemoizedItemPreview = memo( ItemPreview );

const Edit = ( { clientId, __unstableLayoutClassNames: layoutClassNames }: { clientId: string; __unstableLayoutClassNames?: string } ) => {
	const posts = useContext( LoopPostsContext );
	const [ activePostId, setActivePostId ] = useState< number | null >( null );
	const blocks = useSelect(
		select => ( select( blockEditorStore ) as unknown as { getBlocks: ( id: string ) => BlockList } ).getBlocks( clientId ),
		[ clientId ]
	);
	const blockProps = useBlockProps( { className: layoutClassNames } );

	const contexts = useMemo( () => posts.map( post => ( { postId: post.id, postType: post.type } ) ), [ posts ] );

	if ( ! posts.length ) {
		return (
			<div { ...blockProps }>
				<ItemInnerBlocks />
			</div>
		);
	}

	const editablePostId = posts.some( post => post.id === activePostId ) ? activePostId : posts[ 0 ].id;

	return (
		<div { ...blockProps }>
			{ posts.map( ( post, index ) => (
				<BlockContextProvider key={ post.id } value={ contexts[ index ] }>
					{ post.id === editablePostId ? <ItemInnerBlocks /> : null }
					<MemoizedItemPreview blocks={ blocks } post={ post } isHidden={ post.id === editablePostId } onActivate={ setActivePostId } />
				</BlockContextProvider>
			) ) }
		</div>
	);
};

export default Edit;
