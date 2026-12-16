/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { useInstanceId } from '@wordpress/compose';
import { useEffect, useRef, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { plus } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import ConfirmDialog from '../../../packages/components/src/confirm-dialog';
import LogoPicker from './logo-picker';
import type { TileColors } from './logo-picker';
import { ALT_SLOTS, MAIN_SLOTS, SLOTS, hasAltLogo } from './slots';
import type { LogoImages } from './slots';

/**
 * A full set of logos to edit in a settings form: a site's, or a brand's.
 *
 * @param props                Component props.
 * @param props.logos          The image of each logo, or null.
 * @param props.onChange       Called with the logos that changed. A removed logo is null.
 * @param props.tileColors     Colors behind the thumbnails.
 * @param props.isLogoOptional Whether the main logo can be removed.
 */
export default function LogoSet( {
	logos,
	onChange,
	tileColors,
	isLogoOptional,
}: {
	logos: LogoImages;
	onChange: ( changes: LogoImages ) => void;
	tileColors?: TileColors;
	isLogoOptional?: boolean;
} ) {
	const helpId = useInstanceId( LogoSet, 'newspack-logos-alt-help' );
	const [ isAltAdded, setIsAltAdded ] = useState( false );
	const [ isRemovingAlt, setIsRemovingAlt ] = useState( false );
	const hasAlt = hasAltLogo( logos );
	const showAlt = hasAlt || isAltAdded;

	// The button that adds or removes the alt logo is gone after it, so focus goes to what takes its place.
	const setRef = useRef< HTMLDivElement >( null );
	const movesFocus = useRef( false );
	useEffect( () => {
		if ( ! movesFocus.current ) {
			return;
		}
		movesFocus.current = false;
		const selector = showAlt ? '[data-slot="alt"]' : '.newspack-logo-set__alt button';
		// A dialog puts focus back as it closes, hence the wait.
		const timeout = setTimeout( () => setRef.current?.querySelector< HTMLElement >( selector )?.focus() );
		return () => clearTimeout( timeout );
	}, [ showAlt ] );

	const addAlt = () => {
		movesFocus.current = true;
		setIsAltAdded( true );
		speak( __( 'Alt logo added.', 'newspack-plugin' ) );
	};
	const removeAlt = () => {
		movesFocus.current = true;
		if ( hasAlt ) {
			onChange( { alt: null, 'alt-reversed': null } );
		}
		setIsAltAdded( false );
		setIsRemovingAlt( false );
		speak( __( 'Alt logo removed.', 'newspack-plugin' ) );
	};

	return (
		<div ref={ setRef } className="newspack-logo-set">
			<div role="group" aria-label={ __( 'Logos', 'newspack-plugin' ) }>
				<LogoPicker
					isSpacious
					slots={ showAlt ? SLOTS : MAIN_SLOTS }
					logos={ logos }
					onChange={ ( slot, image ) => {
						// Keeps the pair in place when its last image is removed on its own.
						if ( ALT_SLOTS.includes( slot ) ) {
							setIsAltAdded( true );
						}
						onChange( { [ slot ]: image } );
					} }
					tileColors={ tileColors }
					isLogoOptional={ isLogoOptional }
				/>
			</div>
			<div className="newspack-logo-set__alt">
				{ showAlt ? (
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						isDestructive
						onClick={ () => ( hasAlt ? setIsRemovingAlt( true ) : removeAlt() ) }
					>
						{ __( 'Remove alt logo', 'newspack-plugin' ) }
					</Button>
				) : (
					<>
						<Button __next40pxDefaultSize variant="secondary" icon={ plus } aria-describedby={ helpId } onClick={ addAlt }>
							{ __( 'Add alt logo', 'newspack-plugin' ) }
						</Button>
						<p id={ helpId } className="newspack-logos__help">
							{ __( 'A second version of your logo, such as an icon.', 'newspack-plugin' ) }
						</p>
					</>
				) }
			</div>
			<ConfirmDialog
				isOpen={ isRemovingAlt }
				isDestructive
				title={ __( 'Remove alt logo', 'newspack-plugin' ) }
				confirmButtonText={ __( 'Remove', 'newspack-plugin' ) }
				onConfirm={ removeAlt }
				onCancel={ () => setIsRemovingAlt( false ) }
			>
				{ __(
					'Remove “Alt logo” and “Alt logo, reversed”? Site Logo blocks that show one will show “Logo” or “Logo, reversed” instead.',
					'newspack-plugin'
				) }
			</ConfirmDialog>
		</div>
	);
}
