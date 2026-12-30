/* globals newspack_blocks */

/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';
import type { BlockConfiguration } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import * as readerRegistration from './reader-registration';
import * as myAccountButton from './my-account-button';
import * as correctionBox from './correction-box';
import * as correctionItem from './correction-item';
import * as avatar from './avatar';
import * as byline from './byline';
import * as featuredImageCaption from './featured-image-caption';
import * as authorProfileSocial from './author-profile-social';
import * as authorSocialLink from './author-social-link';
import * as collections from './collections';
import * as contentGateCountdown from './content-gate/countdown';
import * as contentGateCountdownBox from './content-gate/countdown-box';
import * as copyright from './copyright';
import * as overlayMenu from './overlay-menu';
import * as overlayMenuTrigger from './overlay-menu/trigger';
import * as overlayMenuPanel from './overlay-menu/panel';
import * as overlaySearch from './overlay-search';
import * as colorSchemeSwitch from './color-scheme-switch';
import * as commentsPanel from './comments-panel';
import * as commentsPanelTrigger from './comments-panel/trigger';
import * as commentsPanelContent from './comments-panel/content';
import * as responsiveContainer from './responsive-container';
import * as siteLogo from './site-logo';
import * as responsiveContainerBreakpoint from './responsive-container/breakpoint';

/**
 * Block Scripts
 */
import './core-image';
import './core-post-date';
import './site-logo/core-site-logo';

/**
 * The shape of a block module as exported by each block directory: the
 * block.json metadata (when exported separately from the settings), the block
 * name, and the settings passed to registerBlockType().
 */
interface BlockModule {
	metadata?: Record< string, unknown >;
	name: string;
	settings: Record< string, unknown >;
}

export const blocks: BlockModule[] = [
	readerRegistration,
	myAccountButton,
	correctionBox,
	correctionItem,
	avatar,
	byline,
	featuredImageCaption,
	authorProfileSocial,
	authorSocialLink,
	collections,
	contentGateCountdown,
	contentGateCountdownBox,
	copyright,
	overlayMenu,
	overlayMenuTrigger,
	overlayMenuPanel,
	overlaySearch,
	colorSchemeSwitch,
	commentsPanel,
	commentsPanelTrigger,
	commentsPanelContent,
	responsiveContainer,
	responsiveContainerBreakpoint,
	siteLogo,
];

const readerActivationBlocks = [ 'newspack/reader-registration' ];
const correctionBlocks = [ 'newspack/correction-box', 'newspack/correction-item' ];
const collectionsBlocks = [ 'newspack/collections' ];
const contentGateBlocks = [ 'newspack/content-gate-countdown', 'newspack/content-gate-countdown-box' ];
const blockThemeBlocks = [
	'newspack/author-profile-social',
	'newspack/author-social-link',
	'newspack/copyright',
	'newspack/featured-image-caption',
	'newspack/overlay-menu',
	'newspack/overlay-menu-trigger',
	'newspack/overlay-menu-panel',
	'newspack/my-account-button',
	'newspack/overlay-search',
	'newspack/comments-panel',
	'newspack/comments-panel-trigger',
	'newspack/comments-panel-content',
	'newspack/responsive-container',
	'newspack/responsive-container-breakpoint',
];
const darkModeBlocks = [ 'newspack/color-scheme-switch' ];

/**
 * Function to register an individual block.
 *
 * @param block The block to be registered.
 */
const registerBlock = ( block: BlockModule ) => {
	if ( ! block ) {
		return;
	}

	const { metadata, settings, name } = block;
	let blockMetadata: Record< string, unknown > = { name, ...metadata };

	/** Do not register reader activation blocks if it's disabled. */
	if ( readerActivationBlocks.includes( name ) && ! newspack_blocks.has_reader_activation ) {
		return;
	}
	/** Do not register the My Account button if the site uses WooCommerce's own My Account. */
	if ( name === 'newspack/my-account-button' && ! newspack_blocks.has_newspack_account ) {
		return;
	}
	/** Do not register correction blocks if it's disabled. */
	if ( correctionBlocks.includes( name ) && ! newspack_blocks.corrections_enabled ) {
		return;
	}
	/** Do not register collections blocks if Collections module is disabled. */
	if ( collectionsBlocks.includes( name ) && ! newspack_blocks.collections_enabled ) {
		return;
	}
	/** Do not register content gate blocks if the feature or Memberships is not active. */
	if ( contentGateBlocks.includes( name ) && ( ! newspack_blocks.has_memberships || ! newspack_blocks.is_content_gate_countdown_active ) ) {
		return;
	}
	/** Do not register the Site Logo block where it has no use. */
	if ( name === 'newspack/site-logo' && ! newspack_blocks.site_logo?.is_available ) {
		return;
	}
	/** Do not register block theme blocks if not using a block theme. */
	if ( blockThemeBlocks.includes( name ) && ! newspack_blocks.is_block_theme ) {
		return;
	}

	/** Do not register dark mode blocks if the theme has no dark mode. */
	if ( darkModeBlocks.includes( name ) && ! newspack_blocks.has_dark_mode ) {
		return;
	}

	// Fallback for when the server definition, which already hides these blocks, isn't bootstrapped.
	if ( newspack_blocks.block_theme_inserter_blocks?.includes( name ) && ! newspack_blocks.is_block_theme ) {
		blockMetadata = {
			...blockMetadata,
			supports: { ...( metadata?.supports as Record< string, unknown > | undefined ), inserter: false },
		};
	}

	registerBlockType( blockMetadata as BlockConfiguration, settings as Partial< BlockConfiguration > );
};

for ( const block of blocks ) {
	registerBlock( block );
}
