/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { close as closeIcon } from '@wordpress/icons';
import { useLayoutEffect, useRef, useState } from '@wordpress/element';
import { useDispatch, useSelect } from '@wordpress/data';
import { synchronizeBlocksWithTemplate } from '@wordpress/blocks';
import {
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalColorGradientSettingsDropdown as ColorGradientSettingsDropdown,
	InnerBlocks,
	InspectorControls,
	useBlockProps,
	useSettings,
} from '@wordpress/block-editor';

/**
 * Internal dependencies
 */
import PanelPreviewToggle from '../panel-preview-toggle';
import { panelToggles, notifySubscribers } from '../preview-refs';

const PANEL_CLASSES = 'comments-panel__panel is-layout-constrained comments-panel__panel--right';

// `@wordpress/blocks` doesn't export its template item type, so take it from the function that reads one.
type BlockTemplate = NonNullable< Parameters< typeof synchronizeBlocksWithTemplate >[ 1 ] >;

const INNER_BLOCKS_TEMPLATE: BlockTemplate = [
	[
		'core/comments',
		{ className: 'wp-block-comments-query-loop' },
		[
			[ 'core/post-comments-form' ],
			[ 'core/comments-title', { showPostTitle: false, level: 3 } ],
			[
				'core/comment-template',
				{},
				[
					[
						'core/group',
						{ layout: { type: 'flex', orientation: 'vertical' }, style: { spacing: { blockGap: '0' } } },
						[
							[
								'core/group',
								{ layout: { type: 'flex', flexWrap: 'wrap' }, style: { spacing: { blockGap: 'var:preset|spacing|20' } } },
								[
									[ 'core/avatar', { size: 24 } ],
									[ 'core/comment-author-name' ],
									[ 'core/comment-date', { format: 'M j, Y g:i A' } ],
									[ 'core/comment-edit-link' ],
								],
							],
							[ 'core/comment-content' ],
							[ 'core/comment-reply-link' ],
						],
					],
				],
			],
			[
				'core/comments-pagination',
				{ layout: { type: 'flex', justifyContent: 'center' } },
				[ [ 'core/comments-pagination-previous' ], [ 'core/comments-pagination-numbers' ], [ 'core/comments-pagination-next' ] ],
			],
		],
	],
];

const ALLOWED_BLOCKS = [ 'core/comments' ];

/**
 * Fills the panel with the comments template if it is empty when it mounts.
 *
 * This stands in for the InnerBlocks template prop, which WP 7.2 deprecates.
 * Only the first panel on a page renders, so this mounts beside its
 * InnerBlocks alone; a template in the block settings would fill every
 * inserted panel. The check runs once, so a panel an editor empties stays
 * empty, as it did with the prop.
 *
 * @return Renders nothing.
 */
function FillEmptyPanel( { clientId }: { clientId: string } ) {
	const hasChecked = useRef( false );
	const isEmpty = useSelect(
		// The string-keyed block-editor store is untyped; assert the selector we read at the boundary.
		select => ! ( select( 'core/block-editor' ) as { getBlockCount: ( rootClientId: string ) => number } ).getBlockCount( clientId ),
		[ clientId ]
	);
	const { replaceInnerBlocks, __unstableMarkNextChangeAsNotPersistent } = useDispatch( 'core/block-editor' );
	useLayoutEffect( () => {
		if ( hasChecked.current ) {
			return;
		}
		hasChecked.current = true;
		if ( ! isEmpty ) {
			return;
		}
		__unstableMarkNextChangeAsNotPersistent();
		replaceInnerBlocks( clientId, synchronizeBlocksWithTemplate( [], INNER_BLOCKS_TEMPLATE ), false );
	}, [ clientId, isEmpty, replaceInnerBlocks, __unstableMarkNextChangeAsNotPersistent ] );
	return null;
}

type CommentsPanelContentAttributes = {
	overlayColor: string;
};

/**
 * Edit component for the Comments Panel Content block.
 *
 * @return The block editor UI.
 */
export default function CommentsPanelContentEdit( {
	attributes,
	clientId,
	setAttributes,
}: {
	attributes: CommentsPanelContentAttributes;
	clientId: string;
	setAttributes: ( attributes: Partial< CommentsPanelContentAttributes > ) => void;
} ) {
	const { overlayColor } = attributes;

	// Only the first content block in document order renders a real panel — mirrors
	// the PHP `static $rendered` guard so the editor matches the frontend.
	const isFirstInstance = useSelect(
		select => {
			// The string-keyed block-editor store is untyped; assert the selector we read at the boundary.
			const { getBlocksByName } = select( 'core/block-editor' ) as { getBlocksByName: ( blockName: string ) => string[] };
			const ids = getBlocksByName( 'newspack/comments-panel-content' );
			return ! ids.length || ids[ 0 ] === clientId;
		},
		[ clientId ]
	);

	const [ isPreviewOpen, setIsPreviewOpen ] = useState( false );

	const isOpenRef = useRef( false );
	isOpenRef.current = isPreviewOpen;

	const parentClientId = useSelect(
		select =>
			( select( 'core/block-editor' ) as { getBlockRootClientId: ( clientId: string ) => string | null } ).getBlockRootClientId( clientId ),
		[ clientId ]
	);

	const toggleFnRef = useRef< ( () => void ) | null >( null );
	toggleFnRef.current = () => {
		const next = ! isOpenRef.current;
		setIsPreviewOpen( next );
		if ( parentClientId ) {
			notifySubscribers( parentClientId, next );
		}
	};

	// Register the toggle (and clean it up) in the commit phase.
	useLayoutEffect( () => {
		if ( ! parentClientId ) {
			return;
		}
		panelToggles.set( parentClientId, () => toggleFnRef.current?.() );
		// Map.delete returns a boolean, which React's Destructor type rejects; the cleanup discards it.
		return ( () => panelToggles.delete( parentClientId ) ) as () => void;
	}, [ parentClientId ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const togglePreview = ( open: boolean ) => {
		setIsPreviewOpen( open );
		if ( parentClientId ) {
			notifySubscribers( parentClientId, open );
		}
	};

	const [ colorSettings ] = useSettings( 'color.palette' );

	// Hooks must run unconditionally and useBlockProps exactly once — so the
	// first-instance vs. placeholder choice is computed here and branched only in JSX.
	const panelClassName = isPreviewOpen ? `${ PANEL_CLASSES } comments-panel__panel--open` : 'comments-panel__editor-panel-hidden';
	const panelStyle = isPreviewOpen
		? {
				// Force fixed positioning — Gutenberg can override class-based position on
				// block root elements, so an inline style guarantees it takes effect.
				position: 'fixed',
		  }
		: {};

	const blockProps = useBlockProps( isFirstInstance ? { className: panelClassName, style: panelStyle } : {} );

	return (
		<>
			{ isFirstInstance && (
				<>
					<PanelPreviewToggle isOpen={ isPreviewOpen } onToggle={ () => togglePreview( ! isPreviewOpen ) } />

					<InspectorControls group="color">
						<ColorGradientSettingsDropdown
							settings={ [
								{
									colorValue: overlayColor,
									label: __( 'Overlay', 'newspack-plugin' ),
									onColorChange: ( value: string | undefined ) => setAttributes( { overlayColor: value || '' } ),
									hasValue: () => !! overlayColor,
									onDeselect: () => setAttributes( { overlayColor: '' } ),
									isShownByDefault: true,
									resetAllFilter: () => ( { overlayColor: '' } ),
								},
							] }
							panelId={ clientId }
							colors={ colorSettings }
							gradients={ [] }
							enableAlpha
							disableCustomGradients
							__experimentalIsRenderedInSidebar
						/>
					</InspectorControls>

					{ /* Scrim — outside block wrapper so it covers the full editor canvas. */ }
					{ isPreviewOpen && (
						<div
							className="comments-panel__scrim comments-panel__scrim--open alignfull"
							style={ overlayColor ? { background: overlayColor } : {} }
							onClick={ () => togglePreview( false ) }
							aria-hidden="true"
						/>
					) }
				</>
			) }

			<div { ...blockProps }>
				{ isFirstInstance && (
					<>
						<div className="comments-panel__close-wrapper">
							<button type="button" className="comments-panel__close" onClick={ () => togglePreview( false ) }>
								<span className="comments-panel__icon" aria-hidden="true">
									{ closeIcon }
								</span>
								<span className="screen-reader-text">{ __( 'Close Comments', 'newspack-plugin' ) }</span>
							</button>
						</div>
						<div className="comments-panel__content">
							<FillEmptyPanel clientId={ clientId } />
							<InnerBlocks templateLock={ false } allowedBlocks={ ALLOWED_BLOCKS } />
						</div>
					</>
				) }
			</div>
		</>
	);
}
