/**
 * WordPress dependencies
 */
import { getBlockType, registerBlockType, type BlockConfiguration } from '@wordpress/blocks';
import { InnerBlocks, useBlockProps, useInnerBlocksProps } from '@wordpress/block-editor';
import ServerSideRender from '@wordpress/server-side-render';

type Fallback = {
	edit: 'none' | 'preview' | 'inner' | 'desktop';
	save: 'null' | 'inner' | 'wrapper';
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

const fillClassName = ( template: string, attributes: Attributes ) =>
	template.replace( /\{(\w+)\}/g, ( match, key: string ) => String( attributes[ key ] ?? '' ) );

const InnerEdit = () => <div { ...useInnerBlocksProps( useBlockProps() ) } />;

const makePreviewEdit = ( placeholder: string ) => {
	const Placeholder = () => <div { ...useBlockProps() }>{ placeholder }</div>;
	const PreviewEdit = ( { name, attributes, context }: EditProps ) => (
		<div { ...useBlockProps() }>
			<ServerSideRender
				block={ name }
				attributes={ attributes }
				skipBlockSupportAttributes
				urlQueryArgs={ context?.postId ? { post_id: context.postId } : {} }
				EmptyResponsePlaceholder={ placeholder ? Placeholder : () => null }
			/>
		</div>
	);
	return PreviewEdit;
};

const makeEdit = ( fallback: Fallback ) => {
	switch ( fallback.edit ) {
		case 'preview':
			return makePreviewEdit( fallback.placeholder );
		case 'inner':
			return InnerEdit;
		case 'desktop':
			return ( { attributes }: EditProps ) => ( 'mobile' === attributes.view ? null : <InnerEdit /> );
		default:
			return () => null;
	}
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
