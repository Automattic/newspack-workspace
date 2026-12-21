/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { registerBlockType } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import { metadata, settings } from '.';
import { isContentLoopV2Available } from './is-available';
import { sampleRecordsMiddleware } from './preview/sample-posts';
import './editor.scss';

registerBlockType(
	{ ...metadata, supports: { ...metadata.supports, ...( isContentLoopV2Available() ? {} : { inserter: false } ) } } as never,
	settings as never
);

apiFetch.use( sampleRecordsMiddleware );
