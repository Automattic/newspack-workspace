/* eslint-disable @typescript-eslint/no-explicit-any */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { InspectorControls, store as blockEditorStore, useBlockProps, useInnerBlocksProps } from '@wordpress/block-editor';
import { createBlocksFromInnerBlocksTemplate } from '@wordpress/blocks';
import { Notice, PanelBody, SelectControl, Spinner, ToggleControl } from '@wordpress/components';
import { store as coreStore } from '@wordpress/core-data';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo, useRef } from '@wordpress/element';

/**
 * Internal dependencies
 */
import QueryControls from '../../components/query-controls';
import { PostTypesPanel, PostStatusesPanel } from '../../components/editor-panels';
import { getContextualEditorSupport, isBlogPrivate, postsBlockSelector, shouldReflow } from '../homepage-articles/utils';
import { STORE_NAMESPACE } from '../homepage-articles/store';
import { LoopPostsContext } from './context';
import { ChangeLayoutControl, LayoutPlaceholder } from './layout-picker';
import { hasItemLayout, PARENT_BLOCK } from './layout';
import { createLoopId, needsNewLoopId } from './loop-id';
import { getLoadMoreBlockTemplate, LOAD_MORE_BLOCK } from '../content-loop-load-more/template';
import { getSamplePosts } from './preview/sample-posts';
import { isInPageEditor, isSamplePreview } from './preview/is-sample-preview';

type ContentLoopAttributes = HomepageArticlesAttributes & { loopId?: string };

type EditProps = {
	clientId: string;
	attributes: ContentLoopAttributes;
	setAttributes: ( attributes: Partial< ContentLoopAttributes > ) => void;
};

const Edit = ( { clientId, attributes, setAttributes }: EditProps ) => {
	const selected = useSelect( ( select: any ) => postsBlockSelector( select, { clientId, attributes } ), [ clientId, attributes ] );
	const { isPreview, isInPage } = useSelect(
		( _select: any, registry: any ) => ( { isPreview: isSamplePreview( registry ), isInPage: isInPageEditor( registry ) } ),
		[]
	);
	const isEditorBlock = selected.isEditorBlock && isInPage;
	const isInPageRef = useRef( isInPage );
	isInPageRef.current = isInPage;
	const { reflow } = useDispatch( STORE_NAMESPACE ) as { reflow: () => void };
	const { isArchiveContext, isTemplateContext } = useSelect(
		( select: any ) => getContextualEditorSupport( select( 'core/editor' )?.getCurrentPostType?.() ),
		[]
	);

	const previous = useRef< ( { attributes: HomepageArticlesAttributes } & typeof selected ) | null >( null );
	useEffect( () => {
		const current = { attributes, ...selected };
		if ( ! isEditorBlock ) {
			return;
		}
		if ( ! previous.current || shouldReflow( previous.current as any, current as any ) ) {
			reflow();
		}
		previous.current = current;
	} );
	useEffect(
		() => () => {
			if ( isInPageRef.current ) {
				reflow();
			}
		},
		[]
	);

	const earlierLoopIds = useSelect(
		( select: any ) => {
			const store = select( blockEditorStore );
			const clientIds: string[] = store.getBlocksByName?.( PARENT_BLOCK ) ?? [];
			return clientIds
				.slice( 0, Math.max( 0, clientIds.indexOf( clientId ) ) )
				.map( id => store.getBlockAttributes( id )?.loopId ?? '' )
				.join( ' ' );
		},
		[ clientId ]
	);
	const { __unstableMarkNextChangeAsNotPersistent: markNotPersistent } = useDispatch( blockEditorStore ) as any;
	useEffect( () => {
		if ( needsNewLoopId( attributes.loopId, earlierLoopIds.split( ' ' ).filter( Boolean ) ) ) {
			markNotPersistent?.();
			setAttributes( { loopId: createLoopId() } );
		}
	}, [ attributes.loopId, earlierLoopIds ] );

	const previewPosts = useSelect(
		( select: any ) =>
			isEditorBlock || isPreview
				? null
				: select( coreStore ).getEntityRecords( 'postType', 'post', { per_page: attributes.postsToShow, status: 'publish' } ),
		[ isEditorBlock, isPreview, attributes.postsToShow ]
	);
	const sampleOffset = useSelect(
		( select: any ) => {
			if ( ! isPreview ) {
				return 0;
			}
			const store = select( blockEditorStore );
			const clientIds: string[] = store.getBlocksByName?.( PARENT_BLOCK ) ?? [];
			return clientIds
				.slice( 0, Math.max( 0, clientIds.indexOf( clientId ) ) )
				.reduce( ( total, id ) => total + ( store.getBlockAttributes( id )?.postsToShow ?? 0 ), 0 );
		},
		[ isPreview, clientId ]
	);
	const samplePosts = useMemo(
		() => ( isPreview ? getSamplePosts( attributes.postsToShow, sampleOffset ) : null ),
		[ isPreview, attributes.postsToShow, sampleOffset ]
	);
	const error = isPreview ? undefined : selected.error;
	const latestPosts = samplePosts ?? ( isEditorBlock ? selected.latestPosts : previewPosts );
	const loopPosts = useMemo(
		() => samplePosts ?? ( latestPosts || [] ).map( ( post: any ) => ( { id: post.id, type: post.post_type || post.type || 'post', post } ) ),
		[ samplePosts, latestPosts ]
	);

	const innerBlocksProps = useInnerBlocksProps( { 'data-posts': '' } );
	const hasLayout = useSelect( ( select: any ) => hasItemLayout( select( blockEditorStore ).getBlocks( clientId ) ), [ clientId ] );
	const loadMoreClientId: string | undefined = useSelect(
		( select: any ) =>
			select( blockEditorStore )
				.getBlocks( clientId )
				.find( ( block: any ) => block.name === LOAD_MORE_BLOCK )?.clientId,
		[ clientId ]
	);
	const { insertBlocks, removeBlock } = useDispatch( blockEditorStore ) as any;

	const handleAttributeChange = ( key: HomepageArticlesAttributesKey ) => ( value: any ) => setAttributes( { [ key ]: value } );
	const {
		specificMode,
		specificPosts,
		postsToShow,
		authors,
		categories,
		includeSubcategories,
		categoryJoinType,
		tags,
		customTaxonomies,
		contextualMode,
		hideOnPaged,
		stickyFirst,
		moreButton,
		infiniteScroll,
	} = attributes;

	const isContextual = ! specificMode && contextualMode;
	const isPagedByTemplate = isContextual && isTemplateContext;
	let pagination = 'none';
	if ( moreButton && loadMoreClientId ) {
		pagination = infiniteScroll ? 'infinite-scroll' : 'load-more';
	}
	const showsMoreButton = 'none' !== pagination && ! specificMode && ! isPagedByTemplate && ! isBlogPrivate();
	const blockProps = useBlockProps( { className: hasLayout && showsMoreButton ? 'has-more-button' : undefined } );

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Settings', 'newspack-content-blocks' ) } className="newspack-block__panel is-content">
					<QueryControls
						numberOfItems={ postsToShow }
						onNumberOfItemsChange={ ( value: number ) => setAttributes( { postsToShow: value || 1 } ) }
						specificMode={ specificMode }
						onSpecificModeChange={ () => setAttributes( { specificMode: true, contextualMode: false } ) }
						onLoopModeChange={ () => setAttributes( { specificMode: false, contextualMode: false } ) }
						contextualMode={ contextualMode }
						onContextualModeChange={ () =>
							setAttributes( { specificMode: false, contextualMode: true, ...( isArchiveContext ? { hideOnPaged: true } : {} ) } )
						}
						contextualHelp={ ( () => {
							if ( isTemplateContext ) {
								return __(
									'Shows content from the page being viewed, such as its category or author. Add a Pagination block to the template so readers can reach older content.',
									'newspack-content-blocks'
								);
							}
							return isArchiveContext ? undefined : __( 'Shows related content from the same categories.', 'newspack-content-blocks' );
						} )() }
						specificPosts={ specificPosts }
						onSpecificPostsChange={ handleAttributeChange( 'specificPosts' ) }
						authors={ authors }
						onAuthorsChange={ handleAttributeChange( 'authors' ) }
						categories={ categories }
						onCategoriesChange={ handleAttributeChange( 'categories' ) }
						includeSubcategories={ includeSubcategories }
						onIncludeSubcategoriesChange={ handleAttributeChange( 'includeSubcategories' ) }
						categoryJoinType={ categoryJoinType }
						onCategoryJoinTypeChange={ handleAttributeChange( 'categoryJoinType' ) }
						tags={ tags }
						onTagsChange={ handleAttributeChange( 'tags' ) }
						customTaxonomies={ customTaxonomies }
						onCustomTaxonomiesChange={ handleAttributeChange( 'customTaxonomies' ) }
						tagExclusions={ attributes.tagExclusions }
						onTagExclusionsChange={ handleAttributeChange( 'tagExclusions' ) }
						categoryExclusions={ attributes.categoryExclusions }
						onCategoryExclusionsChange={ handleAttributeChange( 'categoryExclusions' ) }
						customTaxonomyExclusions={ attributes.customTaxonomyExclusions }
						onCustomTaxonomyExclusionsChange={ handleAttributeChange( 'customTaxonomyExclusions' ) }
						postType={ attributes.postType }
						includedPostStatuses={ attributes.includedPostStatuses }
						allowDedupeCurrentValue={ ! attributes.deduplicate }
						onAllowDedupeChange={ ( value: boolean ) => setAttributes( { deduplicate: ! value } ) }
					/>
					{ ! specificMode && (
						<SelectControl
							label={ __( 'Pagination', 'newspack-content-blocks' ) }
							help={
								( isBlogPrivate() && __( "Pagination isn't available on private sites.", 'newspack-content-blocks' ) ) ||
								( isPagedByTemplate && __( 'Ignored when the template has a Pagination block.', 'newspack-content-blocks' ) ) ||
								undefined
							}
							value={ isBlogPrivate() ? 'none' : pagination }
							disabled={ isBlogPrivate() }
							options={ [
								{ label: __( 'None', 'newspack-content-blocks' ), value: 'none' },
								{ label: __( 'Load more button', 'newspack-content-blocks' ), value: 'load-more' },
								{ label: __( 'Infinite scroll', 'newspack-content-blocks' ), value: 'infinite-scroll' },
							] }
							onChange={ ( value: string ) => {
								const paginates = 'load-more' === value || 'infinite-scroll' === value;
								setAttributes( { moreButton: paginates, infiniteScroll: 'infinite-scroll' === value } );
								if ( paginates && ! loadMoreClientId ) {
									insertBlocks(
										createBlocksFromInnerBlocksTemplate( [ getLoadMoreBlockTemplate() ] as never ),
										undefined,
										clientId,
										false
									);
								} else if ( ! paginates && loadMoreClientId ) {
									removeBlock( loadMoreClientId, false );
								}
							} }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					) }
					{ ! specificMode && (
						<ToggleControl
							label={ __( 'Show sticky posts first', 'newspack-content-blocks' ) }
							checked={ stickyFirst }
							onChange={ () => setAttributes( { stickyFirst: ! stickyFirst } ) }
						/>
					) }
					{ ( isArchiveContext || hideOnPaged ) && (
						<ToggleControl
							label={ __( 'Hide on page 2 and later', 'newspack-content-blocks' ) }
							help={ __( 'Shows this block only on page 1 of an archive.', 'newspack-content-blocks' ) }
							checked={ hideOnPaged }
							onChange={ () => setAttributes( { hideOnPaged: ! hideOnPaged } ) }
						/>
					) }
				</PanelBody>
				<PostTypesPanel attributes={ attributes } setAttributes={ setAttributes } />
				<PostStatusesPanel attributes={ attributes } setAttributes={ setAttributes } />
			</InspectorControls>
			{ hasLayout && <ChangeLayoutControl clientId={ clientId } attributes={ attributes } /> }
			<div { ...blockProps }>
				{ ! hasLayout && <LayoutPlaceholder clientId={ clientId } attributes={ attributes } /> }
				{ hasLayout && error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				{ hasLayout && ! latestPosts && ! error && <Spinner /> }
				{ hasLayout && (
					<LoopPostsContext.Provider value={ loopPosts }>
						<div { ...innerBlocksProps } />
					</LoopPostsContext.Provider>
				) }
			</div>
		</>
	);
};

export default Edit;
