/* globals newspack_email_editor_data */
/**
 * WordPress dependencies
 */
import { registerBlockStyle, unregisterBlockStyle, unregisterBlockVariation } from '@wordpress/blocks';
import domReady from '@wordpress/dom-ready';
import { addFilter, removeFilter } from '@wordpress/hooks';
import { registerPlugin } from '@wordpress/plugins';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import './style.scss';
import registerAdBlock from './blocks/ad';
import registerPostsInserterBlock from './blocks/posts-inserter';
import registerShareBlock from './blocks/share';
import registerEmbedBlockEdit from './blocks/embed';
import registerMergeTagsFilters from './blocks/merge-tags';
import registerVisibilityFilters from './blocks/visibility-attribute';
import registerConditionalContent from './blocks/conditional-content';
import registerTypographySettings from './typography-settings';
import { addBlocksValidationFilter } from './blocks-validation/blocks-filters';
import { NestedColumnsDetection } from './blocks-validation/nesting-detection';
import MJML from './mjml';

addBlocksValidationFilter();
registerAdBlock();
registerPostsInserterBlock();
registerShareBlock();

registerEmbedBlockEdit();
registerMergeTagsFilters();
registerVisibilityFilters();
registerTypographySettings();

if ( newspack_email_editor_data.conditional_tag_support && newspack_email_editor_data.conditional_tag_support.support_url ) {
	registerConditionalContent();
}

domReady( () => {
	/* Unregister core block styles that are unsupported in emails */
	unregisterBlockStyle( 'core/separator', 'dots' );
	unregisterBlockStyle( 'core/social-links', 'logos-only' );
	unregisterBlockStyle( 'core/social-links', 'pill-shape' );
	/* Unregister "row" group block variation */
	unregisterBlockVariation( 'core/group', 'group-row' );
	/* Unregister "grid" group block variation */
	unregisterBlockVariation( 'core/group', 'group-grid' );
	/* Unregister "stretchy" heading and paragraphblock variations */
	unregisterBlockVariation( 'core/heading', 'stretchy-heading' );
	unregisterBlockVariation( 'core/paragraph', 'stretchy-paragraph' );
} );

/* Remove Duotone filters */
removeFilter( 'blocks.registerBlockType', 'core/editor/duotone/add-attributes' );
removeFilter( 'editor.BlockEdit', 'core/editor/duotone/with-editor-controls' );
removeFilter( 'editor.BlockListBlock', 'core/editor/duotone/with-styles' );

addFilter( 'blocks.registerBlockType', 'newspack-newsletters/core-blocks', ( settings, name ) => {
	/* Remove left/right alignment options wherever possible */
	if ( 'core/paragraph' === name || 'core/columns' === name || 'core/separator' === name ) {
		settings.supports = { ...settings.supports, align: [] };
	}
	/* Group and cover are the only blocks whose alignfull bleeds full-width in the
	 * email render (see Full_Bleed_Sections), so they keep the full-width option. */
	if ( 'core/group' === name || 'core/cover' === name ) {
		settings.supports = { ...settings.supports, align: [ 'full' ] };
	}
	/* The remaining WC-native blocks have no full-bleed support, so drop the
	 * wider-than-content alignments (wide/full) rather than offer options that
	 * render at content width anyway. */
	if ( [ 'core/table', 'core/gallery', 'core/media-text', 'core/audio', 'core/video' ].includes( name ) ) {
		const align = settings.supports?.align;
		let current;
		if ( true === align ) {
			current = [ 'left', 'center', 'right', 'wide', 'full' ];
		} else if ( Array.isArray( align ) ) {
			current = align;
		}
		// Only rewrite blocks that already opt into alignment support; writing
		// `align: []` to a block with no align support would opt it in with zero
		// options rather than leave it untouched.
		if ( current ) {
			settings.supports = {
				...settings.supports,
				align: current.filter( alignment => 'wide' !== alignment && 'full' !== alignment ),
			};
		}
	}

	/* This bundle is only enqueued in the email editor (see
	 * Newspack_Newsletters_Editor::enqueue_block_editor_assets), so disabling
	 * these block supports applies to the newsletter and newsletter-ad CPTs only. */
	settings.supports = { ...settings.supports, customCSS: false, visibility: false };

	return settings;
} );

if ( newspack_email_editor_data.supported_social_icon_services ) {
	const supportedSocialIconServices = newspack_email_editor_data.supported_social_icon_services;
	addFilter( 'blocks.registerBlockType', 'newspack-newsletters/core-social-links', ( settings, name ) => {
		if ( 'core/social-link' === name && settings.variations ) {
			settings.variations = settings.variations.filter( ( variation: { name: string } ) =>
				supportedSocialIconServices.includes( variation.name )
			);
		}
		return settings;
	} );
}

registerBlockStyle( 'core/social-links', {
	name: 'circle-black',
	label: __( 'Circle Black', 'newspack-newsletters' ),
} );

registerBlockStyle( 'core/social-links', {
	name: 'circle-white',
	label: __( 'Circle White', 'newspack-newsletters' ),
} );

registerBlockStyle( 'core/social-links', {
	name: 'filled-black',
	label: __( 'Black', 'newspack-newsletters' ),
} );

registerBlockStyle( 'core/social-links', {
	name: 'filled-white',
	label: __( 'White', 'newspack-newsletters' ),
} );

registerPlugin( 'newspack-newsletters-plugin', {
	render: NestedColumnsDetection,
	// `icon` is optional and not `null`-typed; `undefined` renders identically (no icon).
	icon: undefined,
} );

registerPlugin( 'newspack-newsletters-mjml', {
	render: MJML,
	// `icon` is optional and not `null`-typed; `undefined` renders identically (no icon).
	icon: undefined,
} );
