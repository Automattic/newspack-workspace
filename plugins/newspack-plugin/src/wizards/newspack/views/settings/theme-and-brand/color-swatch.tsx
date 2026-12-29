/**
 * One palette color, shown as a swatch that opens a color picker.
 */

/**
 * External dependencies.
 */
import classnames from 'classnames';

/**
 * WordPress dependencies.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	ColorIndicator,
	ColorPicker,
	Dropdown,
	__experimentalDropdownContentWrapper as DropdownContentWrapper, // eslint-disable-line @wordpress/no-unsafe-wp-apis
} from '@wordpress/components';
import { Stack, Text } from '@wordpress/ui';
import { reset as resetIcon } from '@wordpress/icons';

/**
 * Internal dependencies.
 */
import { Button } from '../../../../../../packages/components/src';
import './style.scss';

/**
 * @param props              Props.
 * @param props.name         Color name.
 * @param props.color        Color shown.
 * @param props.isChanged    Whether it differs from where it started, which Reset goes back to.
 * @param props.changedLabel Says what changed it, in the tooltip.
 * @param props.onChange     Sets the color; an empty value resets it.
 */
export default function ColorSwatch( {
	name,
	color,
	isChanged,
	changedLabel,
	onChange,
}: {
	name: string;
	color: string;
	isChanged: boolean;
	changedLabel: string;
	onChange: ( value: string ) => void;
} ) {
	return (
		<Dropdown
			className="newspack-color-swatch"
			popoverProps={ { placement: 'bottom-start', shift: true } }
			renderToggle={ ( { isOpen, onToggle } ) => (
				<Button
					className={ classnames( 'newspack-color-swatch__toggle', { 'is-changed': isChanged } ) }
					onClick={ onToggle }
					aria-expanded={ isOpen }
					label={ name }
					description={ isChanged ? changedLabel : undefined }
					showTooltip
				>
					<ColorIndicator colorValue={ color } />
				</Button>
			) }
			renderContent={ () => (
				<DropdownContentWrapper paddingSize="medium">
					<Stack direction="column" gap="sm">
						<Stack direction="row" gap="sm" align="center" justify="space-between">
							<Text variant="body-md">{ name }</Text>
							<Button
								size="small"
								icon={ resetIcon }
								onClick={ () => onChange( '' ) }
								disabled={ ! isChanged }
								accessibleWhenDisabled
								/* translators: %s: color name. */
								label={ sprintf( __( 'Reset %s', 'newspack-plugin' ), name ) }
							/>
						</Stack>
						<ColorPicker color={ color } onChange={ onChange } />
					</Stack>
				</DropdownContentWrapper>
			) }
		/>
	);
}
