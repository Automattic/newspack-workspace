/**
 * External dependencies
 */
import { times, isEqual, isNull, isUndefined, pick, pickBy } from 'lodash';

/**
 * WordPress dependencies
 */
import { select as selectFromPage } from '@wordpress/data';
import { __ } from '@wordpress/i18n';

import { STORE_NAMESPACE } from './store';

/**
 * Based global WP.com blog_public option, checks whether current blog is
 * private or not.
 */
export const isBlogPrivate = (): boolean => typeof window === 'object' && window.wpcomGutenberg && Number( window.wpcomGutenberg.blogPublic ) === -1;

/**
 * Block attributes which influence posts query
 */
const POST_QUERY_ATTRIBUTES = [
	'postsToShow',
	'authors',
	'categories',
	'includeSubcategories',
	'categoryJoinType',
	'excerptLength',
	'tags',
	'customTaxonomies',
	'showExcerpt',
	'specificPosts',
	'specificMode',
	'contextualMode',
	'stickyFirst',
	'tagExclusions',
	'categoryExclusions',
	'customTaxonomyExclusions',
	'postType',
	'includedPostStatuses',
	'deduplicate',
	'showCaption',
	'showCredit',
];

/**
 * Does the props change necessitate a reflow?
 * A reflow should happen if:
 * 1. Query-changing attributes of a block change
 * 2. The top-level blocks order changes. A Homepage Articles
 *    block might be nested somewhere.
 */
export const shouldReflow = ( prevProps: HomepageArticlesProps, props: HomepageArticlesProps ): boolean =>
	! isEqual( pick( prevProps.attributes, POST_QUERY_ATTRIBUTES ), pick( props.attributes, POST_QUERY_ATTRIBUTES ) ) ||
	! isEqual( prevProps.topBlocksClientIdsInOrder, props.topBlocksClientIdsInOrder ) ||
	( Boolean( props.attributes.contextualMode ) && ! isEqual( prevProps.editedCategories, props.editedCategories ) );

const ARCHIVE_EDITOR_POST_TYPES = [ 'wp_template', 'wp_template_part', 'wp_block' ];

/**
 * Which archive-only contextual settings an editor offers. Templates, template parts
 * and synced patterns can render on archives, where a Pagination block in the template
 * pages their contextual blocks; widgets can render on archives too, but without a
 * block template to hold a Pagination block; posts and pages never page.
 */
export const getContextualEditorSupport = ( postType: string | null | undefined ): ContextualEditorSupport => {
	if ( postType && ARCHIVE_EDITOR_POST_TYPES.includes( postType ) ) {
		return { isArchiveContext: true, isTemplateContext: true };
	}
	if ( ! postType ) {
		return { isArchiveContext: true, isTemplateContext: false };
	}
	return { isArchiveContext: false, isTemplateContext: false };
};

/**
 * Context a contextual block previews in the editor: in a post or page, posts that
 * share the categories picked for it, leaving it out; in a template, the latest posts.
 */
export const getContextualPreviewQuery = (
	postType: string | null | undefined,
	postId: number | null | undefined,
	categories: number[] | null | undefined
): ContextualQuery | undefined => {
	if ( ! postType || getContextualEditorSupport( postType ).isArchiveContext ) {
		return undefined;
	}
	const context: ContextualQuery = {};
	if ( postId ) {
		context.exclude_id = postId;
	}
	if ( Array.isArray( categories ) ) {
		context.post_type = [ postType ];
		if ( categories.length ) {
			context.taxonomy = 'category';
			context.terms = categories;
		}
	}
	return context;
};

/**
 * Builds query criteria from given attributes.
 */
export const queryCriteriaFromAttributes = ( attributes: Block[ 'attributes' ] ): PostsQuery => {
	const {
		postsToShow,
		authors,
		categories,
		includeSubcategories,
		categoryJoinType,
		excerptLength,
		postType,
		showExcerpt,
		showCaption,
		showCredit,
		tags,
		customTaxonomies,
		specificPosts = [],
		specificMode,
		contextualMode,
		stickyFirst,
		tagExclusions,
		categoryExclusions,
		customTaxonomyExclusions,
		includedPostStatuses,
	} = pick( attributes, POST_QUERY_ATTRIBUTES );

	const cleanPosts = sanitizePostList( specificPosts );
	const isSpecificPostModeActive = specificMode && cleanPosts && cleanPosts.length;
	const isContextualModeActive = ! specificMode && contextualMode;
	let query: Record< string, unknown >;
	if ( isSpecificPostModeActive ) {
		query = {
			include: cleanPosts,
			postsToShow: specificPosts.length,
			postType,
			includedPostStatuses,
		};
	} else if ( isContextualModeActive ) {
		query = { postsToShow, contextualMode: true, stickyFirst };
	} else {
		query = {
			postsToShow,
			categories: validateAttributeCollection( categories ),
			includeSubcategories,
			categoryJoinType,
			authors: validateAttributeCollection( authors ),
			tags: validateAttributeCollection( tags ),
			tagExclusions: validateAttributeCollection( tagExclusions ),
			categoryExclusions: validateAttributeCollection( categoryExclusions ),
			customTaxonomyExclusions,
			customTaxonomies,
			postType,
			includedPostStatuses,
			stickyFirst,
		};
	}
	const criteria: PostsQuery = pickBy( query, ( value: unknown ) => ! isUndefined( value ) );
	criteria.excerptLength = excerptLength;
	criteria.showExcerpt = showExcerpt;
	criteria.showCaption = showCaption;
	criteria.showCredit = showCredit;
	return criteria;
};

export const sanitizePostList = ( postList: HomepageArticlesAttributes[ 'specificPosts' ] ) =>
	postList.map( id => parseInt( id ) ).filter( id => id > 0 );

export const validateAttributeCollection = ( attr: Array< number > ) =>
	pickBy( attr, ( value: unknown ) => ! isUndefined( value ) && ! isNull( value ) );

/**
 * Each eligible block's attributes can be used to create a posts query.
 * This function is recursively traversing an array of blocks and creating an aray
 * of {postsQuery, clientId} objects.
 * The eligible blocks are identified by block name, passed in the second argument.
 */
export const getBlockQueries = ( blocks: Block[], blockNames: Block[ 'name' ][] ): { postsQuery: PostsQuery; clientId: Block[ 'clientId' ] }[] =>
	blocks.flatMap( ( block: Block ) => {
		const homepageArticleBlocks = [];
		if ( blockNames.indexOf( block.name ) >= 0 ) {
			const postsQuery = queryCriteriaFromAttributes( block.attributes );
			homepageArticleBlocks.push( { postsQuery, clientId: block.clientId } );
		}
		return homepageArticleBlocks.concat( getBlockQueries( block.innerBlocks, blockNames ) );
	} );

export const getEditorBlocksIds = ( blocks: Block[] ): Block[ 'clientId' ][] =>
	blocks.flatMap( ( block: Block ) => {
		const homepageArticleBlocks = [];
		homepageArticleBlocks.push( block.clientId );
		return homepageArticleBlocks.concat( getEditorBlocksIds( block.innerBlocks ) );
	} );

const PREVIEW_IMAGE_BASE = window.newspack_content_blocks_data.assets_path;
const generatePreviewPost = ( id: PostId ) => {
	const now = new Date();
	now.setHours( 12, 0, 0, 0 );
	return {
		author: 1,
		content: {
			rendered: '<p>' + __( 'The post content.', 'newspack-content-blocks' ) + '</p>',
		},
		date: now.toISOString(),
		date_formatted: now.toLocaleString(),
		article_meta_footer: '',
		excerpt: {
			rendered: '<p>' + __( 'The post excerpt.', 'newspack-content-blocks' ) + '</p>',
		},
		full_content: __( 'Full post content.', 'newspack-content-blocks' ),
		post_link: '/',
		featured_media: '1',
		id,
		post_type: 'post',
		meta: {
			newspack_post_subtitle: __( 'Post Subtitle', 'newspack-content-blocks' ),
		},
		title: {
			rendered: __( 'Post Title', 'newspack-content-blocks' ),
		},
		newspack_article_classes: 'type-post',
		newspack_post_avatars: `<div style="background: #e8e8e8;width: 40px;height: 40px;display: block;overflow: hidden;border-radius: 50%; max-width: 100%; max-height: 100%;" class="avatar"></div>`,
		newspack_post_byline: `<span class="byline">
			<span class="author-prefix">${ __( 'by', 'newspack-content-blocks' ) }</span>
			<span class="author vcard">
				<a class="url fn n" href="/">Author Name</a>
			</span>
		</span>`,
		newspack_category_info: __( 'Category', 'newspack-content-blocks' ),
		newspack_featured_image_caption: __( 'Featured image caption', 'newspack-content-blocks' ),
		newspack_featured_image_src: {
			large: `${ PREVIEW_IMAGE_BASE }/placeholder-1024x536.jpg`,
			landscape: `${ PREVIEW_IMAGE_BASE }/placeholder-800x600.jpg`,
			portrait: `${ PREVIEW_IMAGE_BASE }/placeholder-600x800.jpg`,
			square: `${ PREVIEW_IMAGE_BASE }/placeholder-800x800.jpg`,
			uncropped: `${ PREVIEW_IMAGE_BASE }/placeholder-1024x536.jpg`,
		},
		newspack_has_custom_excerpt: false,
		newspack_sponsors_show_categories: false,
		newspack_sponsors_show_author: false,
	};
};

const getPreviewPosts = ( attributes: HomepageArticlesAttributes ) => times( attributes.postsToShow, generatePreviewPost );

type Select = ( namespace: string ) => {
	// core/blocks-editor
	getBlocks: ( clientId?: string ) => Block[];
	// core/editor
	getEditedPostAttribute: ( attribute: string ) => Block[];
	// core
	getPostTypes: ( query: object ) => null | PostType[];
	// STORE_NAMESPACE - TODO: move these to src/blocks/homepage-articles/store.js once it's TS
	getPosts: ( query: object ) => Post[];
	getError: ( config: { clientId: Block[ 'clientId' ] } ) => undefined | string;
	isUIDisabled: () => boolean;
};

/**
 * wordpress/data selector for blocks using this custom store.
 */
export const postsBlockSelector = (
	select: Select,
	{ clientId, attributes }: { clientId: Block[ 'clientId' ]; attributes: HomepageArticlesAttributes }
): HomepageArticlesPropsFromDataSelector => {
	const { getBlocks } = select( 'core/block-editor' );
	const { getEditedPostAttribute } = select( 'core/editor' );

	const blocks = getBlocks();
	const isWidgetEditor = blocks.some( block => block.name === 'core/widget-area' );

	// The posts store collects queries through the global block-editor selector, so only blocks in the page's own
	// registry ever get posts. Template-locked rendering clones blocks with new clientIds, so a clientId test is not enough.
	const isInPageEditor = Object.is( select( 'core/block-editor' ), selectFromPage( 'core/block-editor' ) );

	let isEditorBlock = true;
	if ( ! isInPageEditor ) {
		const editorBlocks = getEditedPostAttribute( 'blocks' ) || [];
		const allEditorBlocks = [];

		for ( const block of editorBlocks ) {
			// Get pattern blocks as well.
			if ( block.name === 'core/block' ) {
				allEditorBlocks.push( ...getBlocks( block.clientId ) );
			} else {
				allEditorBlocks.push( block );
			}
		}

		const editorBlocksIds = getEditorBlocksIds( allEditorBlocks );
		isEditorBlock = editorBlocksIds.length === 0 || editorBlocksIds.indexOf( clientId ) >= 0 || isWidgetEditor;
	}

	const { getPosts, getError, isUIDisabled } = select( STORE_NAMESPACE );
	const props = {
		isEditorBlock,
		isUIDisabled: isUIDisabled(),
		error: getError( { clientId } ),
		topBlocksClientIdsInOrder: blocks.map( block => block.clientId ),
		editedCategories: ( getEditedPostAttribute( 'categories' ) as unknown as number[] | undefined ) || [],
		latestPosts: isEditorBlock ? getPosts( { clientId } ) : getPreviewPosts( attributes ), // For block preview, display static content.
	};

	return props;
};

// STORE_NAMESPACE - TODO: move this to src/blocks/homepage-articles/store.js once it's TS.
type Dispatch = ( namespace: string ) => {
	reflow: () => void;
};

/**
 * wordpress/data dispatch for blocks using this custom store.
 */
export const postsBlockDispatch = ( dispatch: Dispatch, { isEditorBlock }: { isEditorBlock: boolean } ) => {
	return {
		// Only editor blocks can trigger reflows.
		triggerReflow: isEditorBlock ? dispatch( STORE_NAMESPACE ).reflow : () => undefined,
	};
};

// Ensure innerBlocks are populated for some blocks (e.g. `widget-area` and `post-content`).
// See https://github.com/WordPress/gutenberg/issues/32607#issuecomment-890728216.
// See https://github.com/Automattic/wp-calypso/issues/91839.
export const recursivelyGetBlocks = ( getBlocks: ( clientId?: string ) => Block[], blocks: Block[] = getBlocks() ) => {
	return blocks.map( block => {
		let innerBlocks = block.innerBlocks.length === 0 ? getBlocks( block.clientId ) : block.innerBlocks;
		innerBlocks = recursivelyGetBlocks( getBlocks, innerBlocks );
		return {
			...block,
			innerBlocks,
		};
	} );
};
