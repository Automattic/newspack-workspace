/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import type { LogoImage } from './slots';

/**
 * Open the media library to upload or pick a logo.
 *
 * @param onSelect Called with the picked image.
 * @param onClose  Called when the library closes, with or without a picked image.
 */
export default function selectImage( onSelect: ( image: LogoImage ) => void, onClose?: () => void ) {
	const frame = window.wp.media( {
		title: __( 'Select or upload a logo', 'newspack-plugin' ),
		button: { text: __( 'Select', 'newspack-plugin' ) },
		library: { type: 'image' },
		multiple: false,
	} );
	frame.on( 'select', () => {
		const { id, url, width, height, alt } = frame.state().get( 'selection' ).first().toJSON() as LogoImage;
		onSelect( { id, url, width, height, alt } );
	} );
	if ( onClose ) {
		frame.on( 'close', onClose );
	}
	frame.open();
}
