/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import { settings, name } from '.';
import { QUERY_BLOCK_NAMES, registerQueryStore } from './store';
import { isContentLoopV2Enabled } from '../content-loop/is-enabled';
import './standalone-pagination';

const BLOCK_NAME = `newspack-blocks/${ name }`;

registerBlockType( BLOCK_NAME, {
	...settings,
	supports: { ...settings.supports, ...( isContentLoopV2Enabled() ? { inserter: false } : {} ) },
} );
registerQueryStore( QUERY_BLOCK_NAMES );
