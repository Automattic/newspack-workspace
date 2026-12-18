/* eslint-disable @typescript-eslint/no-explicit-any */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps, useInnerBlocksProps } from '@wordpress/block-editor';
import { Notice, PanelBody, Spinner } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo, useRef } from '@wordpress/element';

/**
 * Internal dependencies
 */
import QueryControls from '../../components/query-controls';
import { PostTypesPanel, PostStatusesPanel } from '../../components/editor-panels';
import { postsBlockSelector, shouldReflow } from '../homepage-articles/utils';
import { STORE_NAMESPACE } from '../homepage-articles/store';
import { LoopPostsContext } from './context';

const ITEM_BLOCK = 'newspack-blocks/content-loop-item';
const TEMPLATE = [ [ ITEM_BLOCK ] ];

type EditProps = {
	clientId: string;
	attributes: HomepageArticlesAttributes;
	setAttributes: ( attributes: Partial< HomepageArticlesAttributes > ) => void;
};

const Edit = ( { clientId, attributes, setAttributes }: EditProps ) => {
	const selected = useSelect( ( select: any ) => postsBlockSelector( select, { clientId, attributes } ), [ clientId, attributes ] );
	const { reflow } = useDispatch( STORE_NAMESPACE ) as { reflow: () => void };

	const previous = useRef< ( { attributes: HomepageArticlesAttributes } & typeof selected ) | null >( null );
	useEffect( () => {
		const current = { attributes, ...selected };
		if ( ! selected.isEditorBlock ) {
			return;
		}
		if ( ! previous.current || shouldReflow( previous.current as any, current as any ) ) {
			reflow();
		}
		previous.current = current;
	} );
	useEffect( () => () => reflow(), [] );

	const { latestPosts, error } = selected;
	const loopPosts = useMemo( () => ( latestPosts || [] ).map( post => ( { id: post.id, type: post.post_type || 'post' } ) ), [ latestPosts ] );

	const blockProps = useBlockProps();
	const innerBlocksProps = useInnerBlocksProps(
		{ 'data-posts': '' },
		{ allowedBlocks: [ ITEM_BLOCK ], template: TEMPLATE, templateLock: 'insert' }
	);

	const handleAttributeChange = ( key: HomepageArticlesAttributesKey ) => ( value: any ) => setAttributes( { [ key ]: value } );
	const { specificMode, specificPosts, postsToShow, authors, categories, includeSubcategories, categoryJoinType, tags, customTaxonomies } =
		attributes;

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
				</PanelBody>
				<PostTypesPanel attributes={ attributes } setAttributes={ setAttributes } />
				<PostStatusesPanel attributes={ attributes } setAttributes={ setAttributes } />
			</InspectorControls>
			<div { ...blockProps }>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				{ ! latestPosts && ! error && <Spinner /> }
				<LoopPostsContext.Provider value={ loopPosts }>
					<div { ...innerBlocksProps } />
				</LoopPostsContext.Provider>
			</div>
		</>
	);
};

export default Edit;
