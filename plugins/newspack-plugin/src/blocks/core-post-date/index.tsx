/**
 * WordPress dependencies
 */
import { addFilter } from '@wordpress/hooks';
import { createHigherOrderComponent } from '@wordpress/compose';
import { useSelect } from '@wordpress/data';
import { dateI18n, humanTimeDiff, getSettings as getDateSettings } from '@wordpress/date';

/**
 * Internal dependencies
 */
import { isModifiedDate, hasCustomDate, getLabelParts, getUpdatedDatePosition, getUpdatedDatePreview, UPDATED_DATE_POSITIONS } from './utils';
import type { PostDateAttributes } from './utils';
import { UpdatedDateControl } from './inspector';

type NewspackBlocksData = {
	post_date_updated_label?: string;
	post_date_separator?: string;
};

/**
 * Props the `editor.BlockListBlock` filter passes through, limited to the
 * members this label filter reads and forwards.
 */
type BlockListBlockProps = {
	name: string;
	clientId: string;
	attributes: PostDateAttributes;
	wrapperProps?: Record< string, unknown >;
	[ key: string ]: unknown;
};

type BlockEditProps = {
	name: string;
	attributes: PostDateAttributes;
	setAttributes: ( attributes: Partial< PostDateAttributes > ) => void;
	[ key: string ]: unknown;
};

type BlockSettings = {
	attributes?: Record< string, unknown >;
	[ key: string ]: unknown;
};

const getBlocksData = (): NewspackBlocksData => ( window as Window & { newspack_blocks?: NewspackBlocksData } ).newspack_blocks ?? {};

addFilter( 'blocks.registerBlockType', 'newspack-plugin/core-post-date/updated-date-attribute', ( settings: BlockSettings, name: string ) => {
	if ( name !== 'core/post-date' ) {
		return settings;
	}
	return {
		...settings,
		attributes: {
			...settings.attributes,
			newspackUpdatedDate: {
				type: 'string',
				enum: UPDATED_DATE_POSITIONS,
				default: 'hide',
			},
		},
	};
} );

addFilter(
	'editor.BlockEdit',
	'newspack-plugin/core-post-date/updated-date-control',
	createHigherOrderComponent( ( BlockEdit: React.ComponentType< BlockEditProps > ) => {
		return ( props: BlockEditProps ) => {
			if ( props.name !== 'core/post-date' ) {
				return <BlockEdit { ...props } />;
			}
			return (
				<>
					<BlockEdit { ...props } />
					<UpdatedDateControl attributes={ props.attributes } setAttributes={ props.setAttributes } />
				</>
			);
		};
	}, 'withUpdatedDateControl' )
);

/**
 * The modified date to preview in a published date block: the post being
 * edited, or the block's own placeholder date in a template or query loop,
 * where the published date shows a placeholder too.
 *
 * @param clientId   Block client ID.
 * @param attributes Block attributes.
 * @param enabled    Whether the block previews an updated date at all.
 * @return Date to preview.
 */
const usePreviewModifiedDate = (
	clientId: string,
	attributes: PostDateAttributes,
	enabled: boolean
): { date: string | Date; siteFormat: string } => {
	const { modified, siteFormat } = useSelect(
		select => {
			if ( ! enabled ) {
				return { modified: undefined, siteFormat: '' };
			}
			const editor = select( 'core/editor' ) as
				| { getCurrentPostType?: () => string | null; getEditedPostAttribute?: ( key: string ) => string | undefined }
				| undefined;
			const core = select( 'core' ) as { getEntityRecord: ( kind: string, name: string ) => { date_format?: string } | undefined };
			const { getBlockParentsByBlockName } = select( 'core/block-editor' ) as {
				getBlockParentsByBlockName: ( id: string, name: string ) => string[];
			};
			const postType = editor?.getCurrentPostType?.();
			const inQueryLoop = getBlockParentsByBlockName( clientId, 'core/post-template' ).length > 0;
			return {
				modified: ! inQueryLoop && postType && ! postType.startsWith( 'wp_' ) ? editor?.getEditedPostAttribute?.( 'modified' ) : undefined,
				siteFormat: core.getEntityRecord( 'root', 'site' )?.date_format || getDateSettings().formats.date,
			};
		},
		[ clientId, enabled ]
	);
	return { date: modified || attributes.datetime || new Date(), siteFormat };
};

/**
 * Show the "Updated" label on modified dates in the editor, and the updated
 * date a published date block adds, matching the front end. Both are drawn by
 * CSS from these data attributes and custom property (see
 * Post_Date::enqueue_block_assets()), since core's edit component owns the
 * date markup. The updated date hangs off the <time> element because the
 * block wrapper's own ::after draws the editor's selection outline.
 */
addFilter(
	'editor.BlockListBlock',
	'newspack-plugin/core-post-date/updated-label',
	createHigherOrderComponent( ( BlockListBlock: React.ComponentType< BlockListBlockProps > ) => {
		const PostDate = ( props: BlockListBlockProps ) => {
			const { post_date_updated_label: label = '', post_date_separator: separator = '' } = getBlocksData();
			const isModified = isModifiedDate( props.attributes );
			const position = getUpdatedDatePosition( props.attributes );
			const showsUpdatedDate = !! label && ! isModified && position !== 'hide' && ! hasCustomDate( props.attributes );
			const { date, siteFormat } = usePreviewModifiedDate( props.clientId, props.attributes, showsUpdatedDate );
			if ( ! label ) {
				return <BlockListBlock { ...props } />;
			}
			if ( isModified ) {
				const { before, after } = getLabelParts( label );
				const wrapperProps = {
					...props.wrapperProps,
					'data-newspack-updated-before': before || undefined,
					'data-newspack-updated-after': after || undefined,
				};
				return <BlockListBlock { ...props } wrapperProps={ wrapperProps } />;
			}
			if ( ! showsUpdatedDate ) {
				return <BlockListBlock { ...props } />;
			}
			const format = props.attributes.format;
			const dateText = format === 'human-diff' ? humanTimeDiff( date ) : dateI18n( format || siteFormat, date, undefined );
			const preview = getUpdatedDatePreview( position, label, separator, dateText );
			const wrapperProps = {
				...props.wrapperProps,
				'data-newspack-updated-date': position,
				style: {
					...( props.wrapperProps?.style as Record< string, string > | undefined ),
					'--newspack-updated-date': JSON.stringify( preview ),
				},
			};
			return <BlockListBlock { ...props } wrapperProps={ wrapperProps } />;
		};
		return ( props: BlockListBlockProps ) => ( props.name === 'core/post-date' ? <PostDate { ...props } /> : <BlockListBlock { ...props } /> );
	}, 'withUpdatedDateLabel' )
);
