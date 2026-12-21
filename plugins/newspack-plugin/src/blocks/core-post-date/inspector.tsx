/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { InspectorControls } from '@wordpress/block-editor';
import {
	PanelBody,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControl as ToggleGroupControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption,
} from '@wordpress/components';

/**
 * Internal dependencies
 */
import { getUpdatedDatePosition, isModifiedDate, UPDATED_DATE_POSITIONS } from './utils';
import type { PostDateAttributes, UpdatedDatePosition } from './utils';

type UpdatedDateControlProps = {
	attributes: PostDateAttributes;
	setAttributes: ( attributes: Partial< PostDateAttributes > ) => void;
};

/**
 * Choose whether a published date block also shows the post's updated date.
 * Not offered on a block that already shows the updated date.
 *
 * @param props               Component props.
 * @param props.attributes    Block attributes.
 * @param props.setAttributes Block attribute setter.
 */
export const UpdatedDateControl = ( { attributes, setAttributes }: UpdatedDateControlProps ) => {
	if ( isModifiedDate( attributes ) ) {
		return null;
	}
	return (
		<InspectorControls group="settings">
			<PanelBody>
				<ToggleGroupControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					isBlock
					label={ __( 'Updated date', 'newspack-plugin' ) }
					help={ __( 'Shows only if the post was edited after it was published.', 'newspack-plugin' ) }
					value={ getUpdatedDatePosition( attributes ) }
					onChange={ value => {
						if ( UPDATED_DATE_POSITIONS.includes( value as UpdatedDatePosition ) ) {
							setAttributes( { newspackUpdatedDate: value as UpdatedDatePosition } );
						}
					} }
				>
					<ToggleGroupControlOption value="hide" label={ __( 'Hide', 'newspack-plugin' ) } />
					<ToggleGroupControlOption value="same-line" label={ __( 'Same line', 'newspack-plugin' ) } />
					<ToggleGroupControlOption value="next-line" label={ __( 'Next line', 'newspack-plugin' ) } />
				</ToggleGroupControl>
			</PanelBody>
		</InspectorControls>
	);
};
