/**
 * WordPress dependencies
 */
import { useBlockProps } from '@wordpress/block-editor';
import { registerBlockVariation, unregisterBlockVariation } from '@wordpress/blocks';
import { Button } from '@wordpress/components';
import { select, subscribe } from '@wordpress/data';
import domReady from '@wordpress/dom-ready';
import { addFilter } from '@wordpress/hooks';
import { Icon } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { bookmark } from '../../packages/icons';

const BLOCK = 'jetpack/sharing-button';
const SERVICE = 'newspack-save-story';
const TEMPLATE_POST_TYPES = [ 'wp_template', 'wp_template_part' ];
const { is_site_editor: isSiteEditor = '', label = '', description = '' } = window.newspack_saved_stories_editor || {};

type SharingButtonContext = {
	styleType?: string;
	iconColorValue?: string;
	iconBackgroundColorValue?: string;
};

type SharingButtonEditProps = {
	name: string;
	attributes: { service?: string };
	context: SharingButtonContext;
	[ key: string ]: unknown;
};

const SaveSharingButton = ( { context }: { context: SharingButtonContext } ) => {
	const styleType = context.styleType || 'icon-text';
	const blockProps = useBlockProps( { className: 'jetpack-sharing-button__list-item' } );
	return (
		<li { ...blockProps }>
			<Button
				className={ `jetpack-sharing-button__button style-${ styleType } share-${ SERVICE }` }
				style={ { color: context.iconColorValue, backgroundColor: context.iconBackgroundColorValue } }
			>
				{ styleType !== 'text' && <Icon icon={ bookmark } size={ 24 } /> }
				<span className="jetpack-sharing-button__service-label">{ label }</span>
			</Button>
		</li>
	);
};

const withSaveButton = ( BlockEdit: React.ComponentType< SharingButtonEditProps > ) => ( props: SharingButtonEditProps ) => {
	if ( props.name === BLOCK && props.attributes.service === SERVICE ) {
		return <SaveSharingButton context={ props.context } />;
	}
	return <BlockEdit { ...props } />;
};

addFilter( 'editor.BlockEdit', 'newspack/saved-stories-sharing-button', withSaveButton );

/**
 * Name the button in the editor, and say where it can be added. A button placed in a story
 * doesn't turn saved stories on, so only templates offer it.
 *
 * @param canInsert Whether the inserter offers the button.
 */
const registerSaveButton = ( canInsert: boolean ) => {
	unregisterBlockVariation( BLOCK, SERVICE );
	registerBlockVariation( BLOCK, {
		name: SERVICE,
		title: label,
		description,
		icon: bookmark,
		attributes: { service: SERVICE },
		isActive: [ 'service' ],
		scope: canInsert ? [ 'block', 'inserter' ] : [],
	} );
};

domReady( () => {
	let canInsert: boolean | undefined;
	const update = () => {
		const editor = select( 'core/editor' ) as { getCurrentPostType?: () => string | null } | undefined;
		const postType = editor?.getCurrentPostType?.();
		const isOffered = postType ? TEMPLATE_POST_TYPES.includes( postType ) : !! isSiteEditor;
		if ( isOffered !== canInsert ) {
			canInsert = isOffered;
			registerSaveButton( isOffered );
		}
	};
	update();
	// Editing a story's template happens in the same editor, without a page load.
	subscribe( update );
} );
