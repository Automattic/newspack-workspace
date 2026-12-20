/* globals newspack_content_gate */

/**
 * WordPress dependencies
 */
import { sprintf, __ } from '@wordpress/i18n';
import { useSelect, useDispatch } from '@wordpress/data';
import { Fragment, useEffect } from '@wordpress/element';
import { Button, CheckboxControl, SelectControl, TextControl } from '@wordpress/components';
import { PluginDocumentSettingPanel, PluginPostStatusInfo } from '@wordpress/edit-post';
import { registerPlugin } from '@wordpress/plugins';

/**
 * Internal dependencies
 */
import PositionControl from '../../../packages/components/src/position-control';
import utils from '../../../packages/components/src/utils';
import GatePreview from './preview';
import './editor.scss';

const { addToolbarBackButton } = utils;

const CANVAS_SELECTOR = 'iframe[name="editor-canvas"]';

const getCanvasWrapper = (): Element | null => {
	const iframe = document.querySelector< HTMLIFrameElement >( CANVAS_SELECTOR );
	return ( iframe?.contentDocument ?? document ).querySelector( '.editor-styles-wrapper' );
};

/**
 * Runs `callback` for each editor canvas wrapper. On WordPress 7.0+ the wrapper lives in the
 * canvas iframe, which loads after this effect first runs and is rebuilt when the editor
 * switches back from the code editor.
 *
 * @param callback Applies attributes to the canvas wrapper.
 * @return Cleanup for useEffect.
 */
const onCanvasWrapper = ( callback: ( wrapper: Element ) => void ): ( () => void ) => {
	let current: Element | null = null;
	const check = () => {
		const wrapper = getCanvasWrapper();
		if ( wrapper && wrapper !== current ) {
			current = wrapper;
			callback( wrapper );
		}
	};
	check();
	const interval = window.setInterval( check, 250 );
	return () => window.clearInterval( interval );
};

const styles = [
	{ value: 'inline', label: __( 'Inline', 'newspack-plugin' ) },
	{ value: 'overlay', label: __( 'Overlay', 'newspack-plugin' ) },
];

const overlayPositionsLabels = {
	center: __( 'center', 'newspack-plugin' ),
	bottom: __( 'bottom', 'newspack-plugin' ),
};

const overlaySizes = [
	{ value: 'x-small', label: __( 'Extra Small', 'newspack-plugin' ) },
	{ value: 'small', label: __( 'Small', 'newspack-plugin' ) },
	{ value: 'medium', label: __( 'Medium', 'newspack-plugin' ) },
	{ value: 'large', label: __( 'Large', 'newspack-plugin' ) },
	{ value: 'x-large', label: __( 'Extra Large', 'newspack-plugin' ), blockThemeOnly: true },
	{ value: 'xx-large', label: __( 'Extra Extra Large', 'newspack-plugin' ), blockThemeOnly: true },
	{ value: 'full-width', label: __( 'Full Width', 'newspack-plugin' ) },
];

/** The gate CPT meta consumed by this panel. */
type GateMeta = {
	style: string;
	inline_fade: boolean;
	overlay_size: string;
	overlay_position: string;
	visible_paragraphs: number | string;
	use_more_tag: boolean;
};

function GateEdit() {
	const { meta } = useSelect( select => {
		// The editor selectors are untyped for string-keyed stores; assert at the store boundary.
		const { getEditedPostAttribute } = select( 'core/editor' ) as {
			getEditedPostAttribute: ( attribute: string ) => unknown;
		};
		return {
			meta: getEditedPostAttribute( 'meta' ) as GateMeta,
		};
	} );
	const { editPost } = useDispatch( 'core/editor' );
	useEffect( () => {
		addToolbarBackButton( 'admin.php?page=newspack-audience-access-control#/' );
	}, [] );
	useEffect( () => {
		const apply = ( wrapper: Element ) => {
			wrapper.toggleAttribute( 'data-block-theme', Boolean( newspack_content_gate.is_block_theme ) );
			if ( meta.style === 'overlay' ) {
				wrapper.setAttribute( 'data-overlay-size', meta.overlay_size );
			} else {
				wrapper.removeAttribute( 'data-overlay-size' );
			}
		};
		return onCanvasWrapper( apply );
	}, [ meta.style, meta.overlay_size ] );
	return (
		<Fragment>
			<PluginPostStatusInfo>
				<GatePreview />
			</PluginPostStatusInfo>
			{ newspack_content_gate.has_campaigns && (
				<PluginPostStatusInfo>
					<p>{ __( "Newspack Campaign prompts won't be displayed when rendering gated content.", 'newspack-plugin' ) }</p>
				</PluginPostStatusInfo>
			) }
			<PluginDocumentSettingPanel
				name="content-gate-styles-panel"
				className="newspack-content-gate-panel"
				title={ __( 'Styles', 'newspack-plugin' ) }
			>
				<div className="newspack-content-gate-style-selector">
					{ styles.map( style => (
						<Button
							key={ style.value }
							variant={ meta.style === style.value ? 'primary' : 'secondary' }
							isPressed={ meta.style === style.value }
							onClick={ () => editPost( { meta: { style: style.value } } ) }
							aria-current={ meta.style === style.value }
						>
							{ style.label }
						</Button>
					) ) }
				</div>
				{ meta.style === 'inline' && (
					<CheckboxControl
						label={ __( 'Apply fade to last paragraph', 'newspack-plugin' ) }
						checked={ meta.inline_fade }
						onChange={ value => editPost( { meta: { inline_fade: value } } ) }
						help={ __( 'Whether to apply a gradient fade effect before rendering the gate.', 'newspack-plugin' ) }
					/>
				) }
				{ meta.style === 'overlay' && (
					<Fragment>
						<SelectControl
							label={ __( 'Size', 'newspack-plugin' ) }
							value={ meta.overlay_size }
							options={ overlaySizes
								.filter( size => ! size.blockThemeOnly || newspack_content_gate.is_block_theme || size.value === meta.overlay_size )
								.map( ( { value, label } ) => ( { value, label } ) ) }
							onChange={ value => editPost( { meta: { overlay_size: value } } ) }
						/>
						<PositionControl
							label={ __( 'Position', 'newspack-plugin' ) }
							value={ meta.overlay_position }
							size={ meta.overlay_size }
							allowedPositions={ [ 'bottom', 'center' ] }
							onChange={ value => editPost( { meta: { overlay_position: value } } ) }
							help={ sprintf(
								// translators: %s is the placement of the gate.
								__( 'The gate will be displayed at the %s of the screen.', 'newspack-plugin' ),
								overlayPositionsLabels[ meta.overlay_position as keyof typeof overlayPositionsLabels ]
							) }
						/>
					</Fragment>
				) }
			</PluginDocumentSettingPanel>
			<PluginDocumentSettingPanel
				name="content-gate-settings-panel"
				className="newspack-content-gate-panel"
				title={ __( 'Settings', 'newspack-plugin' ) }
			>
				<TextControl
					type="number"
					min="0"
					value={ meta.visible_paragraphs }
					label={ __( 'Default paragraph count', 'newspack-plugin' ) }
					onChange={ value => editPost( { meta: { visible_paragraphs: value } } ) }
					help={ __( 'Number of paragraphs that readers can see above the content gate.', 'newspack-plugin' ) }
				/>
				<hr />
				<CheckboxControl
					label={ __( 'Use “More” tag to manually place content gate', 'newspack-plugin' ) }
					checked={ meta.use_more_tag }
					onChange={ value => editPost( { meta: { use_more_tag: value } } ) }
					help={ __( 'Override the default paragraph count on pages where a “More” block has been placed.', 'newspack-plugin' ) }
				/>
			</PluginDocumentSettingPanel>
		</Fragment>
	);
}

registerPlugin( 'newspack-content-gate', {
	render: GateEdit,
	// An explicit falsy icon overrides registerPlugin's default plugins icon via object spread.
	icon: undefined,
} );
