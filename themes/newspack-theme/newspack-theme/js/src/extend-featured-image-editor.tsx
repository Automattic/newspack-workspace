'use strict';

import { addFilter } from '@wordpress/hooks';
import {
	RadioControl,
	TextareaControl,
	ToggleControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { withDispatch, withSelect, select } from '@wordpress/data';
import { Component, ComponentType, Fragment } from '@wordpress/element';
import { compose } from '@wordpress/compose';
import { store as coreStore } from '@wordpress/core-data';
import { decodeEntities } from '@wordpress/html-entities';
import { __ } from '@wordpress/i18n';

interface PostMeta {
	newspack_featured_image_position?: string;
	newspack_post_featured_image_caption?: string;
	newspack_post_featured_image_caption_enabled?: boolean;
	newspack_post_featured_image_caption_include_credit?: boolean;
	[ key: string ]: unknown;
}

/** The subset of the attachment entity record read here, via core-data's getEntityRecord. */
interface AttachmentRecord {
	caption?: { rendered?: string };
}

interface RadioCustomProps {
	meta: PostMeta;
	updateFeaturedImagePosition: ( value: string, meta: PostMeta ) => void;
}

interface RadioCustomState {
	value?: string;
}

interface CaptionControlProps {
	featuredMediaId: number | undefined;
	meta: PostMeta;
	caption: string;
	defaultCaption: string | null;
	updateCaption: ( value: string, meta: PostMeta ) => void;
	updateCaptionEnabled: ( value: boolean, meta: PostMeta ) => void;
	updateIncludeCredit: ( value: boolean, meta: PostMeta ) => void;
}

class RadioCustom extends Component< RadioCustomProps, RadioCustomState > {
	render() {
		const { meta, updateFeaturedImagePosition } = this.props;

		return (
			<RadioControl
				label={ __( 'Featured Image Position' ) }
				selected={ meta.newspack_featured_image_position }
				options={ [
					{
						label: __( 'Default (set in Customizer)', 'newspack-theme' ),
						value: '',
					},
					{ label: __( 'Large', 'newspack-theme' ), value: 'large' },
					{ label: __( 'Small', 'newspack-theme' ), value: 'small' },
					{
						label: __( 'Behind article title', 'newspack-theme' ),
						value: 'behind',
					},
					{
						label: __( 'Beside article title', 'newspack-theme' ),
						value: 'beside',
					},
					{
						label: __( 'Above article title', 'newspack-theme' ),
						value: 'above',
					},
					{ label: __( 'Hidden', 'newspack-theme' ), value: 'hidden' },
				] }
				onChange={ value => {
					this.setState( { value } );
					updateFeaturedImagePosition( value, meta );
				} }
			/>
		);
	}
}

const ComposedRadio = compose(
	withSelect( _select => {
		// The editor selectors are untyped for string-keyed stores; assert at the store boundary.
		const { getCurrentPostAttribute, getEditedPostAttribute } = _select( 'core/editor' ) as {
			getCurrentPostAttribute: ( attribute: string ) => PostMeta | undefined;
			getEditedPostAttribute: ( attribute: string ) => PostMeta | undefined;
		};
		return {
			meta: {
				...getCurrentPostAttribute( 'meta' ),
				...getEditedPostAttribute( 'meta' ),
			},
		};
	} ),
	withDispatch(
		dispatch =>
			( {
				updateFeaturedImagePosition( value: string, meta: PostMeta ) {
					meta = {
						...meta,
						newspack_featured_image_position: value,
					};
					( dispatch( 'core/editor' ) as { editPost: ( edits: Record< string, unknown > ) => void } ).editPost( { meta } );
				},
			} ) as Record< string, ( ...args: unknown[] ) => unknown >
	)
)( RadioCustom ) as ComponentType;

/**
 * Convert rendered caption HTML (wrapped in <p>, possibly with a credit link) to plain placeholder text.
 * DOMParser builds an inert document, so no scripts run and entities are decoded.
 *
 * @param {string} html Rendered HTML.
 * @return {string} Plain text.
 */
const htmlToText = ( html: string ): string =>
	// Non-null: a parsed document body always exposes textContent (empty string at least).
	new window.DOMParser().parseFromString( html, 'text/html' ).body.textContent!.replace( /\s+/g, ' ' ).trim();

/**
 * Placeholder for the caption field, previewing what renders when it's left blank.
 *
 * @param {string|null} defaultCaption Plain-text default caption, or null if the attachment isn't loaded.
 * @return {string} Placeholder text.
 */
const getPlaceholder = ( defaultCaption: string | null ): string => {
	if ( null === defaultCaption ) {
		return __( "Leave blank to use the image's default caption.", 'newspack-theme' );
	}
	return defaultCaption || __( 'No default caption or credit set for this image.', 'newspack-theme' );
};

const CaptionControl = compose(
	withSelect( _select => {
		// The editor selectors are untyped for string-keyed stores; assert at the store boundary.
		const { getCurrentPostAttribute, getEditedPostAttribute } = _select( 'core/editor' ) as {
			getCurrentPostAttribute: ( attribute: string ) => PostMeta | undefined;
			getEditedPostAttribute: ( attribute: string ) => unknown;
		};

		// featured_media updates live when the user swaps the featured image.
		const featuredMediaId = getEditedPostAttribute( 'featured_media' ) as number | undefined;

		// WP 6.9+: getMedia is deprecated; use the attachment entity instead.
		// View context, not edit: edit requires edit_post on the attachment, so it 403s for an
		// Author using someone else's upload. caption.rendered runs through get_the_excerpt, so it
		// already includes the image credit, matching what the front end shows by default.
		// The record resolves async and re-renders this component when the fetch lands.
		const media = featuredMediaId
			? ( _select( coreStore ).getEntityRecord( 'postType', 'attachment', featuredMediaId, { context: 'view' } ) as
					| AttachmentRecord
					| undefined )
			: null;

		const meta = {
			...getCurrentPostAttribute( 'meta' ),
			...( getEditedPostAttribute( 'meta' ) as PostMeta | undefined ),
		};

		// The caption's sanitize_callback (wp_kses_post) stores & and < as entities, so the saved
		// value reads "Smith &amp; Jones". Decode only the saved value for display; text the user is
		// typing is shown untouched, so a literal "&amp;" they type isn't collapsed mid-edit.
		const savedCaption = getCurrentPostAttribute( 'meta' )?.newspack_post_featured_image_caption || '';
		const caption = meta.newspack_post_featured_image_caption || '';

		return {
			featuredMediaId,
			meta,
			caption: caption === savedCaption ? decodeEntities( caption ) : caption,
			// null while loading, or when the record can't be read (e.g. the attachment's parent is a draft the user can't see).
			defaultCaption: media ? htmlToText( media.caption?.rendered ?? '' ) : null,
		};
	} ),
	withDispatch(
		dispatch =>
			( {
				updateCaption( value: string, meta: PostMeta ) {
					( dispatch( 'core/editor' ) as { editPost: ( edits: Record< string, unknown > ) => void } ).editPost( {
						meta: { ...meta, newspack_post_featured_image_caption: value },
					} );
				},
				updateCaptionEnabled( value: boolean, meta: PostMeta ) {
					( dispatch( 'core/editor' ) as { editPost: ( edits: Record< string, unknown > ) => void } ).editPost( {
						meta: { ...meta, newspack_post_featured_image_caption_enabled: value },
					} );
				},
				updateIncludeCredit( value: boolean, meta: PostMeta ) {
					( dispatch( 'core/editor' ) as { editPost: ( edits: Record< string, unknown > ) => void } ).editPost( {
						meta: { ...meta, newspack_post_featured_image_caption_include_credit: value },
					} );
				},
			} ) as Record< string, ( ...args: unknown[] ) => unknown >
	)
)( ( { featuredMediaId, meta, caption, defaultCaption, updateCaption, updateCaptionEnabled, updateIncludeCredit }: CaptionControlProps ) => {
	// Only show these controls once a featured image has been selected.
	if ( ! featuredMediaId ) {
		return null;
	}

	const isEnabled = !! meta.newspack_post_featured_image_caption_enabled;
	const value = caption;
	const hasOverride = value.trim().length > 0;
	const includeCredit = !! meta.newspack_post_featured_image_caption_include_credit;

	return (
		<Fragment>
			<ToggleControl
				label={ __( 'Enable custom caption', 'newspack-theme' ) }
				help={ __( 'Provides flexibility to overwrite the featured image caption.', 'newspack-theme' ) }
				checked={ isEnabled }
				onChange={ () => updateCaptionEnabled( ! isEnabled, meta ) }
				__nextHasNoMarginBottom
			/>
			{ isEnabled && (
				<Fragment>
					<TextareaControl
						label={ __( 'Featured Image Caption', 'newspack-theme' ) }
						value={ value }
						placeholder={ getPlaceholder( defaultCaption ) }
						onChange={ v => updateCaption( v, meta ) }
						help={
							hasOverride
								? __(
										"This caption applies to this article only. Other articles keep the image's default caption.",
										'newspack-theme'
								  )
								: __( "Leave blank to use the image's default caption and credit.", 'newspack-theme' )
						}
						__nextHasNoMarginBottom
					/>
					{ /* Only meaningful with a custom caption: the default caption already includes the credit. */ }
					{ hasOverride && (
						<ToggleControl
							label={ __( 'Include image credit', 'newspack-theme' ) }
							help={ __( 'Append the image credit to the custom caption.', 'newspack-theme' ) }
							checked={ includeCredit }
							onChange={ () => updateIncludeCredit( ! includeCredit, meta ) }
							__nextHasNoMarginBottom
						/>
					) }
				</Fragment>
			) }
		</Fragment>
	);
} ) as ComponentType;

const wrapPostFeaturedImage = ( OriginalComponent: ComponentType ) => {
	// eslint-disable-next-line react/display-name
	return ( props: Record< string, unknown > ) => {
		const post_type = ( select( 'core/editor' ) as Record< string, ( ...args: unknown[] ) => unknown > ).getCurrentPostType() as string;

		if ( ! newspack_theme_featured_image_post_types.includes( post_type ) ) {
			return <OriginalComponent { ...props } />;
		}

		return (
			<VStack spacing={ 4 }>
				<OriginalComponent { ...props } />
				<ComposedRadio />
				<CaptionControl />
			</VStack>
		);
	};
};

addFilter( 'editor.PostFeaturedImage', 'enhance-featured-image/featured-image-position-control', wrapPostFeaturedImage );
