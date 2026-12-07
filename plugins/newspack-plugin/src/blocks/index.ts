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
import * as commentsPanel from './comments-panel';
import * as commentsPanelTrigger from './comments-panel/trigger';
import * as commentsPanelContent from './comments-panel/content';
import * as responsiveContainer from './responsive-container';
import * as responsiveContainerBreakpoint from './responsive-container/breakpoint';

/**
 * Block Scripts
 */
import './core-image';
import './core-post-date';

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
	commentsPanel,
	commentsPanelTrigger,
	commentsPanelContent,
	responsiveContainer,
	responsiveContainerBreakpoint,
];

const readerActivationBlocks = [ 'newspack/reader-registration', 'newspack/my-account-button' ];
const correctionBlocks = [ 'newspack/correction-box', 'newspack/correction-item' ];
const collectionsBlocks = [ 'newspack/collections' ];
const contentGateBlocks = [ 'newspack/content-gate-countdown', 'newspack/content-gate-countdown-box' ];
const blockThemeBlocks = [
	'newspack/author-profile-social',
	'newspack/author-social-link',
	'newspack/avatar',
	'newspack/byline',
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
/**
 * Template layout blocks: registered everywhere so templates shown around post
 * content still render, but kept out of the inserter in post, page and CPT editors.
 */
const templateOnlyInserterBlocks = [ 'newspack/responsive-container' ];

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
	const blockMetadata = { name, ...metadata };

	/** Do not register reader activation blocks if it's disabled. */
	if ( readerActivationBlocks.includes( name ) && ! newspack_blocks.has_reader_activation ) {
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
	/** Do not register block theme blocks if not using a block theme. */
	if ( blockThemeBlocks.includes( name ) && ! newspack_blocks.is_block_theme ) {
		return;
	}

	// Set in settings, not metadata: the server-side definition from block.json
	// takes precedence over metadata passed here, while settings override it.
	const blockSettings =
		templateOnlyInserterBlocks.includes( name ) && newspack_blocks.is_post_editor
			? { ...settings, supports: { ...( metadata?.supports as Record< string, unknown > ), inserter: false } }
			: settings;

	registerBlockType( blockMetadata as BlockConfiguration, blockSettings as Partial< BlockConfiguration > );
};

for ( const block of blocks ) {
	registerBlock( block );
}
