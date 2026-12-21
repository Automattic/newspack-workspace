/**
 * WordPress dependencies
 */
import { getBlockType, registerBlockType, type BlockConfiguration } from '@wordpress/blocks';
import { InnerBlocks, useBlockProps, useInnerBlocksProps } from '@wordpress/block-editor';
import { RawHTML, useEffect, useState } from '@wordpress/element';
import { useServerSideRender } from '@wordpress/server-side-render';

type Fallback = {
	edit: 'none' | 'preview' | 'placeholder' | 'avatar' | 'inner' | 'desktop';
	save: 'null' | 'inner' | 'wrapper' | 'site-logo';
	className: string;
	placeholder: string;
};

type Attributes = Record< string, unknown >;

type EditProps = {
	name: string;
	attributes: Attributes;
	context?: { postId?: number };
};

declare global {
	/* eslint-disable-next-line no-var */
	var newspackBlockThemeBlockFallbacks: Record< string, Fallback > | undefined;
}

// Keep in sync with newspack-plugin's src/blocks/site-logo/constants.ts.
const SITE_LOGO_DEFAULT_WIDTH = 120;

const fillClassName = ( template: string, attributes: Attributes ) =>
	template.replace( /\{(\w+)\}/g, ( match, key: string ) => String( attributes[ key ] ?? '' ) );

const InnerEdit = () => <div { ...useInnerBlocksProps( useBlockProps() ) } />;

const makePlaceholderEdit = ( placeholder: string ) => {
	const PlaceholderEdit = () => <div { ...useBlockProps() }>{ placeholder }</div>;
	return PlaceholderEdit;
};

const AvatarEdit = ( { attributes }: EditProps ) => {
	const size = Number( attributes.size ) || 48;
	return (
		<div { ...useBlockProps() }>
			<span style={ { display: 'block', width: size, height: size, borderRadius: '50%', background: 'currentColor', opacity: 0.15 } } />
		</div>
	);
};

const makePreviewEdit = ( placeholder: string ) => {
	const PreviewEdit = ( { name, attributes, context }: EditProps ) => {
		const blockProps = useBlockProps();
		const { status, content } = useServerSideRender( {
			block: name,
			attributes,
			skipBlockSupportAttributes: true,
			urlQueryArgs: context?.postId ? { post_id: context.postId } : {},
		} );
		const [ lastContent, setLastContent ] = useState< string | null >( null );
		useEffect( () => {
			if ( status === 'success' || status === 'error' ) {
				setLastContent( status === 'success' && content ? content : '' );
			}
		}, [ status, content ] );
		if ( lastContent ) {
			return (
				<div { ...blockProps }>
					<RawHTML>{ lastContent }</RawHTML>
				</div>
			);
		}
		return <div { ...blockProps }>{ lastContent === '' ? placeholder : null }</div>;
	};
	return PreviewEdit;
};

const makeEdit = ( fallback: Fallback ) => {
	switch ( fallback.edit ) {
		case 'preview':
			return makePreviewEdit( fallback.placeholder );
		case 'placeholder':
			return makePlaceholderEdit( fallback.placeholder );
		case 'avatar':
			return AvatarEdit;
		case 'inner':
			return InnerEdit;
		case 'desktop':
			return ( { attributes }: EditProps ) => ( 'mobile' === attributes.view ? null : <InnerEdit /> );
		default:
			return () => null;
	}
};

const SiteLogoSave = ( { attributes }: { attributes: Attributes } ) => {
	const { fallbackUrl, fallbackAlt, fallbackHref, width, isLink, linkTarget } = attributes as {
		fallbackUrl?: string;
		fallbackAlt?: string;
		fallbackHref?: string;
		width?: number;
		isLink?: boolean;
		linkTarget?: string;
	};
	if ( ! fallbackUrl ) {
		return null;
	}
	const image = <img src={ fallbackUrl } alt={ fallbackAlt ?? '' } width={ width ?? SITE_LOGO_DEFAULT_WIDTH } />;
	return (
		<div { ...useBlockProps.save() }>
			{ isLink && fallbackHref ? (
				// eslint-disable-next-line react/jsx-no-target-blank -- The link goes to the site's own home page.
				<a href={ fallbackHref } rel="home" target={ linkTarget === '_blank' ? '_blank' : undefined }>
					{ image }
				</a>
			) : (
				image
			) }
		</div>
	);
};

const makeSave = ( fallback: Fallback ) => {
	switch ( fallback.save ) {
		case 'inner':
			return () => <InnerBlocks.Content />;
		case 'wrapper':
			return ( { attributes }: { attributes: Attributes } ) => {
				const className = fillClassName( fallback.className, attributes );
				return (
					<div { ...useBlockProps.save( className ? { className } : {} ) }>
						<InnerBlocks.Content />
					</div>
				);
			};
		case 'site-logo':
			return SiteLogoSave;
		default:
			return () => null;
	}
};

// Title, attributes, supports and context come from the server registration, which the editor bootstraps.
Object.entries( window.newspackBlockThemeBlockFallbacks ?? {} ).forEach( ( [ name, fallback ] ) => {
	if ( getBlockType( name ) ) {
		return;
	}
	registerBlockType( name, {
		edit: makeEdit( fallback ),
		save: makeSave( fallback ),
	} as unknown as BlockConfiguration );
} );
