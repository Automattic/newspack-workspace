/**
 * WordPress dependencies
 */
import { useBlockProps } from '@wordpress/block-editor';
import { registerBlockVariation } from '@wordpress/blocks';
import { Button } from '@wordpress/components';
import domReady from '@wordpress/dom-ready';
import { addFilter } from '@wordpress/hooks';
import { __, _x } from '@wordpress/i18n';
import { Icon } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { bookmark } from '../../packages/icons';

const SERVICE = 'newspack-save-story';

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
				<span className="jetpack-sharing-button__service-label">{ _x( 'Save', 'save a story to read later', 'newspack-plugin' ) }</span>
			</Button>
		</li>
	);
};

const withSaveButton = ( BlockEdit: React.ComponentType< SharingButtonEditProps > ) => ( props: SharingButtonEditProps ) => {
	if ( props.name === 'jetpack/sharing-button' && props.attributes.service === SERVICE ) {
		return <SaveSharingButton context={ props.context } />;
	}
	return <BlockEdit { ...props } />;
};

addFilter( 'editor.BlockEdit', 'newspack/saved-stories-sharing-button', withSaveButton );

domReady( () => {
	registerBlockVariation( 'jetpack/sharing-button', {
		name: SERVICE,
		title: __( 'Save Story', 'newspack-plugin' ),
		icon: bookmark,
		attributes: { service: SERVICE },
		isActive: [ 'service' ],
	} );
} );
