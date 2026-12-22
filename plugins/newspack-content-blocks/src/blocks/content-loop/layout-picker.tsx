/* eslint-disable @typescript-eslint/no-explicit-any */

/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	BlockControls,
	BlockIcon,
	BlockPreview,
	store as blockEditorStore,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalBlockVariationPicker as BlockVariationPicker,
} from '@wordpress/block-editor';
import { cloneBlock, createBlock, createBlocksFromInnerBlocksTemplate, store as blocksStore } from '@wordpress/blocks';
import { Button, Composite, Modal, Placeholder, ToolbarButton } from '@wordpress/components';
import { useInstanceId, useMergeRefs, useViewportMatch } from '@wordpress/compose';
import { useDispatch, useSelect } from '@wordpress/data';
import { useLayoutEffect, useMemo, useRef, useState } from '@wordpress/element';
import type { MouseEvent, RefObject } from 'react';

/**
 * Internal dependencies
 */
import { blockIcon } from './icon';
import { filterTemplate, ItemTemplate } from '../content-loop-item/variations';
import {
	findLoops,
	getLayoutAttributes,
	getLayoutPatterns,
	getStoryCount,
	isSingleLoopPattern,
	ITEM_BLOCK,
	LayoutBlock,
	LayoutPattern,
	PARENT_BLOCK,
	withFirstLoop,
	withItem,
	withLoadMore,
	withoutPatternMetadata,
} from './layout';

type PickerProps = {
	clientId: string;
	attributes: Record< string, unknown >;
};

const EMPTY_PATTERNS: LayoutPattern[] = [];

const LAYOUT_PARENTS = [ 'core/column', 'core/columns' ];

const useLayoutPatterns = ( clientId: string ): LayoutPattern[] => {
	const { patterns, isInLayout } = useSelect(
		( select: any ) => {
			const {
				getBlockParentsByBlockName,
				getBlockRootClientId,
				__experimentalGetAllowedPatterns: getAllowedPatterns,
			} = select( blockEditorStore );
			return {
				patterns: ( getAllowedPatterns( getBlockRootClientId( clientId ) ) ?? EMPTY_PATTERNS ) as LayoutPattern[],
				isInLayout: getBlockParentsByBlockName( clientId, LAYOUT_PARENTS ).length > 0,
			};
		},
		[ clientId ]
	);
	return useMemo( () => {
		const layouts = getLayoutPatterns( patterns );
		return isInLayout ? layouts.filter( isSingleLoopPattern ) : layouts;
	}, [ patterns, isInLayout ] );
};

const useApplyPattern = ( clientId: string, attributes: Record< string, unknown >, isFirstLayout: boolean ) => {
	const { replaceBlocks, replaceInnerBlocks, selectBlock, updateBlockAttributes } = useDispatch( blockEditorStore ) as any;
	const currentBlocks: LayoutBlock[] = useSelect( ( select: any ) => select( blockEditorStore ).getBlocks( clientId ), [ clientId ] );
	const clone = ( block: LayoutBlock ): LayoutBlock => cloneBlock( block as any ) as LayoutBlock;
	return ( pattern: LayoutPattern ) => {
		const blocks = pattern.blocks ?? [];
		if ( ! blocks.length ) {
			return;
		}
		if ( isSingleLoopPattern( pattern ) ) {
			const [ patternBlock ] = blocks;
			updateBlockAttributes( clientId, getLayoutAttributes( attributes, patternBlock.attributes, { isFirstLayout } ) );
			replaceInnerBlocks( clientId, withLoadMore( patternBlock.innerBlocks.map( clone ), currentBlocks ), false );
			selectBlock( clientId, 0 );
			return;
		}
		const layoutBlocks = withFirstLoop(
			blocks.map( block => withoutPatternMetadata( clone( block ), pattern ) ),
			loop => ( {
				...loop,
				attributes: { ...attributes, ...getLayoutAttributes( attributes, loop.attributes, { isFirstLayout } ) },
				innerBlocks: withLoadMore( loop.innerBlocks, currentBlocks ),
			} )
		);
		replaceBlocks( clientId, layoutBlocks );
		const [ firstLoop ] = findLoops( layoutBlocks );
		if ( firstLoop?.clientId ) {
			selectBlock( firstLoop.clientId, 0 );
		}
	};
};

const getStoryLabel = ( pattern: LayoutPattern ): string => {
	const count = getStoryCount( pattern );
	// translators: %d: number of stories the layout shows.
	return sprintf( _n( '%d story', '%d stories', count, 'newspack-content-blocks' ), count );
};

const makeInert = ( element: HTMLDivElement | null ) => element?.setAttribute( 'inert', '' );

type FitBox = { width: number; height: number; ratio: number; inset?: number; max?: number };

/**
 * Widest a preview of the given height-to-width ratio can be while it still fits the box, plus any inset around it.
 */
export const getFitWidth = ( { width, height, ratio, inset = 0, max = Infinity }: FitBox ): number =>
	Math.floor( Math.min( width, ( height - inset ) / ratio + inset, max + inset ) );

/**
 * Whether a newly fitted width is worth applying. Sub-pixel rounding of the scaled preview would otherwise
 * resize it back and forth by a pixel forever.
 */
export const isWidthChange = ( current: number | undefined, next: number ): boolean => current === undefined || Math.abs( next - current ) > 1;

const useFitWidth = (
	frameRef: RefObject< HTMLDivElement >,
	sizedRef: RefObject< HTMLDivElement >,
	preview: HTMLDivElement | null,
	{ sheetRef, max }: { sheetRef?: RefObject< HTMLDivElement >; max?: number } = {}
) => {
	useLayoutEffect( () => {
		const frame = frameRef.current;
		const sized = sizedRef.current;
		if ( ! frame || ! sized || ! preview || typeof window.ResizeObserver === 'undefined' ) {
			return;
		}
		let current: number | undefined;
		let frameRequest: number | undefined;
		const fit = () => {
			if ( ! preview.offsetHeight || ! preview.offsetWidth ) {
				return;
			}
			const style = window.getComputedStyle( frame );
			const sheet = sheetRef?.current;
			const next = getFitWidth( {
				width: frame.clientWidth - parseFloat( style.paddingInlineStart ) - parseFloat( style.paddingInlineEnd ),
				height: frame.clientHeight - parseFloat( style.paddingBlockStart ) - parseFloat( style.paddingBlockEnd ),
				ratio: preview.offsetHeight / preview.offsetWidth,
				inset: sheet ? parseFloat( window.getComputedStyle( sheet ).paddingInlineStart ) * 2 : 0,
				max,
			} );
			if ( isWidthChange( current, next ) ) {
				current = next;
				sized.style.inlineSize = `${ next }px`;
			}
		};
		const scheduleFit = () => {
			if ( frameRequest !== undefined ) {
				window.cancelAnimationFrame( frameRequest );
			}
			frameRequest = window.requestAnimationFrame( () => {
				frameRequest = undefined;
				fit();
			} );
		};
		const observer = new window.ResizeObserver( scheduleFit );
		observer.observe( frame );
		observer.observe( preview );
		return () => {
			observer.disconnect();
			if ( frameRequest !== undefined ) {
				window.cancelAnimationFrame( frameRequest );
			}
		};
	}, [ frameRef, sizedRef, preview, sheetRef, max ] );
};

const Thumbnail = ( { pattern }: { pattern: LayoutPattern } ) => {
	const frameRef = useRef< HTMLDivElement >( null );
	const sizedRef = useRef< HTMLDivElement >( null );
	const [ preview, setPreview ] = useState< HTMLDivElement | null >( null );
	useFitWidth( frameRef, sizedRef, preview );
	return (
		<div className="newspack-content-loop-layout-picker__thumbnail" aria-hidden="true" ref={ useMergeRefs( [ frameRef, makeInert ] ) }>
			<div ref={ useMergeRefs( [ sizedRef, setPreview ] ) } className="newspack-content-loop-layout-picker__thumbnail-preview">
				<BlockPreview.Async placeholder={ null }>
					<BlockPreview blocks={ pattern.blocks } viewportWidth={ pattern.viewportWidth ?? 1200 } />
				</BlockPreview.Async>
			</div>
		</div>
	);
};

const Stage = ( { pattern }: { pattern: LayoutPattern } ) => {
	const frameRef = useRef< HTMLDivElement >( null );
	const sheetRef = useRef< HTMLDivElement >( null );
	const [ preview, setPreview ] = useState< HTMLDivElement | null >( null );
	const viewportWidth = pattern.viewportWidth ?? 1200;
	useFitWidth( frameRef, sheetRef, preview, { sheetRef, max: viewportWidth } );

	useLayoutEffect( () => {
		preview?.getAnimations?.().forEach( animation => {
			animation.cancel();
			animation.play();
		} );
	}, [ preview, pattern.name ] );

	return (
		<div className="newspack-content-loop-layout-picker__stage" aria-hidden="true" ref={ makeInert }>
			<div className="newspack-content-loop-layout-picker__stage-header">
				<span className="newspack-content-loop-layout-picker__stage-title">{ pattern.title }</span>
				<span className="newspack-content-loop-layout-picker__count">{ getStoryLabel( pattern ) }</span>
			</div>
			<div className="newspack-content-loop-layout-picker__frame" ref={ frameRef }>
				<div className="newspack-content-loop-layout-picker__sheet" ref={ sheetRef }>
					<div ref={ setPreview } className="newspack-content-loop-layout-picker__sheet-preview">
						<BlockPreview blocks={ pattern.blocks } viewportWidth={ viewportWidth } />
					</div>
				</div>
			</div>
		</div>
	);
};

const LayoutModal = ( { clientId, attributes, isFirstLayout, onClose }: PickerProps & { isFirstLayout: boolean; onClose: () => void } ) => {
	const patterns = useLayoutPatterns( clientId );
	const applyPattern = useApplyPattern( clientId, attributes, isFirstLayout );
	const hasStage = useViewportMatch( 'medium', '>=' );
	const instanceId = useInstanceId( LayoutModal, 'newspack-content-loop-layout' );
	const getItemId = ( index: number ) => `${ instanceId }-${ index }`;
	const [ activeId, setActiveId ] = useState< string | null | undefined >( getItemId( 0 ) );
	const activeIndex = Math.max(
		0,
		patterns.findIndex( ( _pattern, index ) => getItemId( index ) === activeId )
	);
	const stagedPattern = patterns[ activeIndex ];
	const pointer = useRef< { x: number; y: number } >();
	const followPointer = ( event: MouseEvent< HTMLDivElement > ) => {
		const last = pointer.current;
		pointer.current = { x: event.clientX, y: event.clientY };
		if ( ! last || ( last.x === event.clientX && last.y === event.clientY ) ) {
			return;
		}
		const option = event.currentTarget;
		if ( option.ownerDocument.activeElement !== option ) {
			option.focus( { preventScroll: true } );
		}
	};

	return (
		<Modal
			title={ __( 'Choose a Layout', 'newspack-content-blocks' ) }
			onRequestClose={ onClose }
			isFullScreen
			focusOnMount="firstContentElement"
			className={ `newspack-content-loop-layout-picker${ hasStage ? ' has-stage' : '' }` }
		>
			<div className="newspack-content-loop-layout-picker__body">
				<Composite
					role="listbox"
					aria-label={ __( 'Layouts', 'newspack-content-blocks' ) }
					className="newspack-content-loop-layout-picker__rail"
					activeId={ activeId }
					setActiveId={ setActiveId }
				>
					{ patterns.map( ( pattern, index ) => {
						const id = getItemId( index );
						return (
							<Composite.Item
								key={ pattern.name }
								id={ id }
								render={ <div /> }
								role="option"
								aria-selected={ index === activeIndex }
								aria-labelledby={ `${ id }-name` }
								aria-describedby={ `${ id }-count` }
								className="newspack-content-loop-layout-picker__option"
								onMouseMove={ followPointer }
								onClick={ () => {
									applyPattern( pattern );
									onClose();
								} }
							>
								<Thumbnail pattern={ pattern } />
								<span className="newspack-content-loop-layout-picker__label">
									<span id={ `${ id }-name` } className="newspack-content-loop-layout-picker__name">
										{ pattern.title }
									</span>
									<span id={ `${ id }-count` } className="newspack-content-loop-layout-picker__count">
										{ getStoryLabel( pattern ) }
									</span>
								</span>
							</Composite.Item>
						);
					} ) }
				</Composite>
				{ hasStage && stagedPattern && <Stage pattern={ stagedPattern } /> }
			</div>
		</Modal>
	);
};

/**
 * After a layout fills the loop, the placeholder and its button are gone, so the modal has nowhere to return focus.
 * Focus the loop's own block instead; a layout that replaced the loop is focused through its selection.
 */
export const focusBlockOnceDetached = ( opener: HTMLElement | null, clientId: string ) => {
	const block = opener?.closest< HTMLElement >( `[data-block="${ clientId }"]` );
	const view = opener?.ownerDocument.defaultView;
	if ( ! opener || ! block || ! view ) {
		return;
	}
	view.requestAnimationFrame( () => {
		if ( ! opener.isConnected && block.isConnected && ! block.contains( block.ownerDocument.activeElement ) ) {
			block.focus();
		}
	} );
};

const useBlockTitle = (): string => useSelect( ( select: any ) => select( blocksStore ).getBlockType( PARENT_BLOCK )?.title ?? '', [] );

const ItemVariationPicker = ( { clientId }: { clientId: string } ) => {
	const variations = useSelect( ( select: any ) => select( blocksStore ).getBlockVariations( ITEM_BLOCK, 'block' ) ?? [], [] );
	const innerBlocks = useSelect( ( select: any ) => select( blockEditorStore ).getBlocks( clientId ), [ clientId ] );
	const { replaceInnerBlocks } = useDispatch( blockEditorStore ) as any;
	return (
		<BlockVariationPicker
			icon={ <BlockIcon icon={ blockIcon } showColors /> }
			label={ useBlockTitle() }
			instructions={ __( 'Pick what each post shows. You can add blocks later.', 'newspack-content-blocks' ) }
			variations={ variations }
			onSelect={ ( variation: { attributes?: Record< string, unknown >; innerBlocks?: ItemTemplate } ) => {
				const item = createBlock(
					ITEM_BLOCK,
					variation?.attributes ?? {},
					createBlocksFromInnerBlocksTemplate( filterTemplate( variation?.innerBlocks ?? [] ) as any )
				);
				replaceInnerBlocks( clientId, withItem( innerBlocks, item ), false );
			} }
		/>
	);
};

/**
 * Shown in place of the loop's posts until its item template has blocks.
 */
export const LayoutPlaceholder = ( { clientId, attributes }: PickerProps ) => {
	const [ isStartingBlank, setIsStartingBlank ] = useState( false );
	const [ isModalOpen, setIsModalOpen ] = useState( false );
	const opener = useRef< HTMLElement | null >( null );
	const hasPatterns = useLayoutPatterns( clientId ).length > 0;
	const label = useBlockTitle();

	if ( isStartingBlank ) {
		return <ItemVariationPicker clientId={ clientId } />;
	}
	return (
		<>
			<Placeholder
				icon={ <BlockIcon icon={ blockIcon } showColors /> }
				label={ label }
				instructions={ __( 'Pick how these posts look, or start blank and build it from blocks.', 'newspack-content-blocks' ) }
			>
				{ hasPatterns && (
					<Button
						__next40pxDefaultSize
						variant="primary"
						onClick={ ( event: MouseEvent< HTMLButtonElement > ) => {
							opener.current = event.currentTarget;
							setIsModalOpen( true );
						} }
					>
						{ __( 'Choose Layout', 'newspack-content-blocks' ) }
					</Button>
				) }
				<Button __next40pxDefaultSize variant="secondary" onClick={ () => setIsStartingBlank( true ) }>
					{ __( 'Start Blank', 'newspack-content-blocks' ) }
				</Button>
			</Placeholder>
			{ isModalOpen && (
				<LayoutModal
					clientId={ clientId }
					attributes={ attributes }
					isFirstLayout
					onClose={ () => {
						setIsModalOpen( false );
						focusBlockOnceDetached( opener.current, clientId );
					} }
				/>
			) }
		</>
	);
};

/**
 * Toolbar button that swaps the layout of a loop that already has one.
 */
export const ChangeLayoutControl = ( { clientId, attributes }: PickerProps ) => {
	const [ isModalOpen, setIsModalOpen ] = useState( false );
	const hasPatterns = useLayoutPatterns( clientId ).length > 0;
	if ( ! hasPatterns ) {
		return null;
	}
	return (
		<>
			<BlockControls group="other">
				<ToolbarButton onClick={ () => setIsModalOpen( true ) }>{ __( 'Change Layout', 'newspack-content-blocks' ) }</ToolbarButton>
			</BlockControls>
			{ isModalOpen && (
				<LayoutModal clientId={ clientId } attributes={ attributes } isFirstLayout={ false } onClose={ () => setIsModalOpen( false ) } />
			) }
		</>
	);
};
