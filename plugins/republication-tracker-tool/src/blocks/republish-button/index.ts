/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';
import type { BlockConfiguration } from '@wordpress/blocks';
import { button as icon } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import metadata from './block.json';
import Edit, { type RepublishButtonAttributes } from './edit';
import './style.scss';
import './sharing-button';

// The generic is pinned to the block's own attributes so it isn't inferred from
// `edit` alone, which would leave `metadata`'s attributes incompatible.
registerBlockType< RepublishButtonAttributes >( metadata as BlockConfiguration< RepublishButtonAttributes >, {
	edit: Edit,
	icon,
	save: () => null,
} );
