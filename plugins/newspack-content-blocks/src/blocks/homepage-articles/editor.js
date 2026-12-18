/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { settings, name } from '.';
import { QUERY_BLOCK_NAMES, registerQueryStore } from './store';
import { isContentLoopV2Enabled } from '../content-loop/is-enabled';
import './standalone-pagination';

const BLOCK_NAME = `newspack-blocks/${ name }`;

const isV2 = isContentLoopV2Enabled();

registerBlockType( BLOCK_NAME, {
	...settings,
	...( isV2 ? { title: __( 'Content Loop (Legacy)', 'newspack-content-blocks' ) } : {} ),
	supports: { ...settings.supports, ...( isV2 ? { inserter: false } : {} ) },
} );
registerQueryStore( QUERY_BLOCK_NAMES );
