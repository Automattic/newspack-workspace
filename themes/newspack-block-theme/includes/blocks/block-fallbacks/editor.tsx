/**
 * WordPress dependencies
 */
import { getBlockType, registerBlockType, type BlockConfiguration } from '@wordpress/blocks';

declare global {
	/* eslint-disable-next-line no-var */
	var newspackBlockThemeBlockFallbacks: string[] | undefined;
}

// Title, attributes and supports come from the server registration, which the editor bootstraps.
const settings = {
	edit: () => null,
	save: () => null,
} as unknown as BlockConfiguration;

( window.newspackBlockThemeBlockFallbacks ?? [] ).forEach( name => {
	if ( ! getBlockType( name ) ) {
		registerBlockType( name, settings );
	}
} );
