/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import { metadata, settings } from '.';

registerBlockType( metadata as never, settings as never );
