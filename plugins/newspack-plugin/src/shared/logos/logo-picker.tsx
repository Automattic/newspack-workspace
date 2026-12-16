/**
 * External dependencies
 */
import classnames from 'classnames';
import type { ComponentProps } from 'react';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { useRef, useState } from '@wordpress/element';
import { Button, DropdownMenu, MenuGroup, MenuItem } from '@wordpress/components';
import { moreVertical } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import ConfirmDialog from '../../../packages/components/src/confirm-dialog';
import { getSlotLabel, isReversed, resolveSlot } from './slots';
import type { LogoImage, LogoImages, LogoSlot } from './slots';
import selectImage from './select-image';
import './style.scss';

/**
 * Colors behind the thumbnails.
 */
export type TileColors = { light?: string; dark?: string };

type LogoPickerProps = {
	slots: LogoSlot[];
	logos: LogoImages;
	selected?: LogoSlot;
	onSelect?: ( slot: LogoSlot ) => void;
	/** Without it, the logos can be looked at and picked but not changed. */
	onChange?: ( slot: LogoSlot, image: LogoImage | null ) => void;
	tileColors?: TileColors;
	isSpacious?: boolean;
	/** Whether the main logo can be removed too. A site needs one, a brand can go without. */
	isLogoOptional?: boolean;
};

/**
 * Thumbnails of the site's logos, to pick one, and to upload, replace or remove them.
 *
 * @param props                Component props.
 * @param props.slots          The logos to show.
 * @param props.logos          The image of each logo.
 * @param props.selected       The picked logo.
 * @param props.onSelect       Called with the logo that was picked.
 * @param props.onChange       Called with a logo and its new image, or null.
 * @param props.tileColors     Colors behind the thumbnails.
 * @param props.isSpacious     Whether there is room for wide gaps.
 * @param props.isLogoOptional Whether the main logo can be removed.
 */
export default function LogoPicker( { slots, logos, selected, onSelect, onChange, tileColors, isSpacious, isLogoOptional }: LogoPickerProps ) {
	const [ removing, setRemoving ] = useState< LogoSlot | null >( null );

	const itemsRef = useRef< HTMLDivElement >( null );

	const upload = ( slot: LogoSlot ) =>
		selectImage(
			image => onChange?.( slot, image ),
			// The menu item or tile that opened the library can be gone by now, so focus goes to the logo's menu. The
			// library moves focus as it closes, hence the wait.
			() => setTimeout( () => itemsRef.current?.querySelector< HTMLElement >( `[data-slot="${ slot }"]` )?.focus() )
		);

	const renderTile = ( slot: LogoSlot ) => {
		const label = getSlotLabel( slot );
		const shownSlot = resolveSlot( logos, slot );
		const isEmpty = shownSlot !== slot;
		const backgroundColor = isReversed( slot ) ? tileColors?.dark : tileColors?.light;
		const tileProps = {
			className: classnames( 'newspack-logos__tile', { 'is-empty': isEmpty, 'is-reversed': isReversed( slot ) } ),
			style: backgroundColor ? { backgroundColor } : undefined,
		};

		if ( ! shownSlot ) {
			return onChange ? (
				<Button
					{ ...tileProps }
					aria-label={ sprintf( /* translators: %s: Logo name. */ __( 'Upload %s', 'newspack-plugin' ), label ) }
					onClick={ () => upload( slot ) }
				>
					{ __( 'Upload', 'newspack-plugin' ) }
				</Button>
			) : (
				<div { ...tileProps } />
			);
		}

		const description = isEmpty
			? sprintf(
					/* translators: 1: Logo name. 2: Name of the logo shown in its place. */
					__( '%1$s, not set, shows %2$s', 'newspack-plugin' ),
					label,
					getSlotLabel( shownSlot )
			  )
			: label;
		const image = <img src={ logos[ shownSlot ]?.url } alt="" />;

		return onSelect ? (
			<Button { ...tileProps } aria-label={ description } isPressed={ slot === selected } onClick={ () => onSelect( slot ) }>
				{ image }
			</Button>
		) : (
			<div { ...tileProps } role="img" aria-label={ description }>
				{ image }
			</div>
		);
	};

	return (
		<>
			<div ref={ itemsRef } className={ classnames( 'newspack-logos', { 'is-spacious': isSpacious } ) }>
				{ slots.map( slot => {
					const isSet = !! logos[ slot ]?.url;
					const label = getSlotLabel( slot );
					return (
						<div key={ slot } className="newspack-logos__item">
							{ renderTile( slot ) }
							<div className="newspack-logos__meta">
								<span className="newspack-logos__name">
									{ isSet ? label : sprintf( /* translators: %s: Logo name. */ __( '%s (not set)', 'newspack-plugin' ), label ) }
								</span>
								{ onChange && (
									<DropdownMenu
										icon={ moreVertical }
										label={ sprintf( /* translators: %s: Logo name. */ __( 'Actions for %s', 'newspack-plugin' ), label ) }
										toggleProps={ { size: 'small', 'data-slot': slot } as ComponentProps< typeof DropdownMenu >[ 'toggleProps' ] }
										popoverProps={ { placement: 'bottom-end' } }
									>
										{ ( { onClose } ) => (
											<MenuGroup>
												<MenuItem
													onClick={ () => {
														onClose();
														upload( slot );
													} }
												>
													{ isSet ? __( 'Replace', 'newspack-plugin' ) : __( 'Upload', 'newspack-plugin' ) }
												</MenuItem>
												{ isSet && ( isLogoOptional || slot !== 'logo' ) && (
													<MenuItem
														isDestructive
														onClick={ () => {
															onClose();
															setRemoving( slot );
														} }
													>
														{ __( 'Remove', 'newspack-plugin' ) }
													</MenuItem>
												) }
											</MenuGroup>
										) }
									</DropdownMenu>
								) }
							</div>
						</div>
					);
				} ) }
			</div>
			<ConfirmDialog
				isOpen={ !! removing }
				isDestructive
				title={ __( 'Remove logo', 'newspack-plugin' ) }
				confirmButtonText={ __( 'Remove', 'newspack-plugin' ) }
				onConfirm={ () => {
					if ( removing ) {
						onChange?.( removing, null );
					}
					setRemoving( null );
				} }
				onCancel={ () => setRemoving( null ) }
			>
				{ removing &&
					sprintf(
						/* translators: %s: Logo name. */
						__( 'Remove “%s”? Site Logo blocks that show it will show the closest logo that’s set instead.', 'newspack-plugin' ),
						getSlotLabel( removing )
					) }
			</ConfirmDialog>
		</>
	);
}
