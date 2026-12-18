/**
 * WordPress dependencies
 */
import { registerBlockType } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import { settings, name } from '.';
import { QUERY_BLOCK_NAMES, registerQueryStore } from './store';
import './standalone-pagination';

const BLOCK_NAME = `newspack-blocks/${ name }`;

registerBlockType( BLOCK_NAME, settings );
registerQueryStore( QUERY_BLOCK_NAMES );
