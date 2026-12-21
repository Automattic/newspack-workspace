/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { InspectorControls } from '@wordpress/block-editor';
import { PanelBody, SelectControl } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { getUpdatedDatePosition, hasCustomDate, isModifiedDate, UPDATED_DATE_POSITIONS } from './utils';
import type { PostDateAttributes, UpdatedDatePosition } from './utils';

type UpdatedDateControlProps = {
	attributes: PostDateAttributes;
	setAttributes: ( attributes: Partial< PostDateAttributes > ) => void;
};

/**
 * Choose whether a published date block also shows the post's updated date.
 * Not offered on a block that already shows the updated date, or on a date set by hand.
 *
 * @param props               Component props.
 * @param props.attributes    Block attributes.
 * @param props.setAttributes Block attribute setter.
 */
export const UpdatedDateControl = ( { attributes, setAttributes }: UpdatedDateControlProps ) => {
	if ( isModifiedDate( attributes ) || hasCustomDate( attributes ) ) {
		return null;
	}
	return (
		<InspectorControls group="settings">
			<PanelBody>
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Updated date', 'newspack-plugin' ) }
					help={ __( 'Shows only if the post was edited after it was published.', 'newspack-plugin' ) }
					value={ getUpdatedDatePosition( attributes ) }
					options={ [
						{ value: 'hide', label: __( 'Hide', 'newspack-plugin' ) },
						{ value: 'same-line', label: __( 'Same line', 'newspack-plugin' ) },
						{ value: 'next-line', label: __( 'Next line', 'newspack-plugin' ) },
					] }
					onChange={ value => {
						if ( UPDATED_DATE_POSITIONS.includes( value as UpdatedDatePosition ) ) {
							setAttributes( { newspackUpdatedDate: value as UpdatedDatePosition } );
						}
					} }
				/>
			</PanelBody>
		</InspectorControls>
	);
};
