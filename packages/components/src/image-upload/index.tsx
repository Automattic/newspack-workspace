/**
 * Image Upload
 */

/**
 * WordPress dependencies.
 */
import { Component } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { BaseControl } from '@wordpress/components';

/**
 * Internal dependencies.
 */
import Button from '../button';
import './style.scss';

/**
 * External dependencies.
 */
import classnames from 'classnames';
import type { CSSProperties, ReactNode } from 'react';

/**
 * An image reference accepted by the `image` prop: an attachment-like object,
 * or a raw value (id, url) — only objects with a url render a preview.
 * No index signature, so interface-typed attachments remain assignable.
 */
export type ImageAttachment = {
	id?: number;
	url?: string;
};

/**
 * An attachment as serialized by the WP media modal on selection.
 */
export type SelectedImageAttachment = {
	id: number;
	url: string;
	[ key: string ]: unknown;
};

type MediaFrame = {
	open: () => void;
	on: ( event: string, handler: () => void ) => void;
	state: () => {
		get: ( key: string ) => {
			first: () => {
				toJSON: () => SelectedImageAttachment;
			};
		};
	};
};

declare global {
	// The classic-editor media library global, loaded via the 'media' script dependency.
	// Declared as an interface + var (not an inline const) so it merges with other units'
	// `wp` globals (e.g. newspack-plugin's shared admin-globals declaration) rather than
	// colliding when both are pulled into one program.
	interface NewspackWpGlobal {
		media: ( options: { title: string; button: { text: string }; library: { type: string }; multiple: boolean } ) => MediaFrame;
	}
	// eslint-disable-next-line no-var
	var wp: NewspackWpGlobal;
}

type ImageUploadProps = {
	/** Accessible labels for the replace, remove and upload buttons. */
	actionLabels?: { replace?: string; remove?: string; upload?: string };
	buttonLabel?: ReactNode;
	className?: string;
	disabled?: boolean;
	help?: ReactNode;
	image?: ImageAttachment | string | number | null;
	imageStyle?: CSSProperties;
	isCovering?: boolean;
	label?: ReactNode;
	onChange: ( image: SelectedImageAttachment | null ) => void;
	style?: CSSProperties;
	withMargin?: boolean;
};

type ImageUploadState = {
	frame: MediaFrame | false;
};

class ImageUpload extends Component< ImageUploadProps, ImageUploadState > {
	/**
	 * Constructor.
	 */
	constructor( props: ImageUploadProps ) {
		super( props );
		this.state = {
			frame: false,
		};
	}

	/**
	 * Open the WP media modal.
	 */
	openModal = () => {
		if ( this.state.frame ) {
			this.state.frame.open();
			return;
		}

		const frame = wp.media( {
			title: __( 'Select or upload image' ),
			button: {
				text: __( 'Select' ),
			},
			library: {
				type: 'image',
			},
			multiple: false,
		} );
		this.setState( { frame }, () => {
			frame.on( 'select', this.handleImageSelect );
			frame.open();
		} );
	};

	/**
	 * Update the state when an image is selected from the media modal.
	 */
	handleImageSelect = () => {
		const { onChange } = this.props;
		const { frame } = this.state;
		if ( ! frame ) {
			return;
		}
		const attachment = frame.state().get( 'selection' ).first().toJSON();
		onChange( attachment );
	};

	/**
	 * Render.
	 */
	render = () => {
		const {
			actionLabels = {},
			buttonLabel,
			className,
			disabled,
			help,
			image,
			imageStyle,
			isCovering,
			label,
			onChange,
			style = {},
			withMargin = true,
		} = this.props;
		// Raw (id/url) image values never carry a previewable url property.
		const imageObject = image && typeof image === 'object' ? image : undefined;
		const classes = classnames(
			'newspack-image-upload__image',
			{ 'newspack-image-upload__image--has-image': image },
			{ 'newspack-image-upload__image--covering': isCovering }
		);
		return (
			<BaseControl
				__nextHasNoMarginBottom
				className={ classnames( 'newspack-image-upload', { 'newspack-image-upload--no-margin': ! withMargin }, className ) }
				help={ help }
			>
				{ label && <BaseControl.VisualLabel>{ label }</BaseControl.VisualLabel> }
				<div className={ classes } style={ style }>
					{ imageObject?.url ? (
						<>
							<img
								data-testid="image-upload"
								src={ imageObject.url }
								alt={ __( 'Image preview', 'newspack-plugin' ) }
								style={ imageStyle }
							/>
							<div className="newspack-image-upload__controls">
								<Button disabled={ disabled } onClick={ this.openModal } variant="tertiary" aria-label={ actionLabels.replace }>
									{ __( 'Replace', 'newspack-plugin' ) }
								</Button>
								<Button
									disabled={ disabled }
									onClick={ () => onChange( null ) }
									variant="tertiary"
									isDestructive
									aria-label={ actionLabels.remove }
								>
									{ __( 'Remove', 'newspack-plugin' ) }
								</Button>
							</div>
						</>
					) : (
						<Button disabled={ disabled } onClick={ this.openModal } variant="tertiary" aria-label={ actionLabels.upload }>
							{ buttonLabel ? buttonLabel : __( 'Upload', 'newspack-plugin' ) }
						</Button>
					) }
				</div>
			</BaseControl>
		);
	};
}
export default ImageUpload;
