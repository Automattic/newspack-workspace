/* globals newspack_blocks */

/**
 * External dependencies
 */
import classnames from 'classnames';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useBlockProps, Warning } from '@wordpress/block-editor';
import { Button, Icon } from '@wordpress/components';
import { shadow as sun } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import { moon } from '../../../packages/icons';

const OPTIONS = [
	{ scheme: 'light', label: __( 'Light', 'newspack-plugin' ), icon: sun },
	{ scheme: 'dark', label: __( 'Dark', 'newspack-plugin' ), icon: moon },
];

/**
 * A still picture of the switch. The stylesheet selects the scheme the canvas shows.
 *
 * @param props                      Component props.
 * @param props.attributes           Block attributes.
 * @param props.attributes.className The block's extra classes, which carry its style.
 */
export default function ColorSchemeSwitchEdit( { attributes: { className } }: { attributes: { className?: string } } ) {
	const isEnabled = newspack_blocks.is_dark_mode_enabled;
	const blockProps = useBlockProps( { className: isEnabled ? 'newspack-color-scheme-switch' : undefined } );
	const isIconOnly = ( className || '' ).split( ' ' ).includes( 'is-style-icon-only' );

	if ( ! isEnabled ) {
		const settingsUrl = newspack_blocks.dark_mode_settings_url;
		const actions = settingsUrl && [
			<Button key="settings" __next40pxDefaultSize variant="secondary" href={ settingsUrl } target="_blank">
				{ __( 'Open settings', 'newspack-plugin' ) }
			</Button>,
		];
		return (
			<div { ...blockProps }>
				<Warning actions={ actions || [] }>
					{ __( 'Dark mode is off, so readers don’t see the Light and Dark Switch.', 'newspack-plugin' ) }
				</Warning>
			</div>
		);
	}

	return (
		<div { ...blockProps }>
			<div className="newspack-color-scheme-switch__options">
				{ OPTIONS.map( ( { scheme, label, icon } ) => (
					<span key={ scheme } className={ `newspack-color-scheme-switch__option newspack-color-scheme-switch__option--${ scheme }` }>
						<Icon icon={ icon } size={ 24 } />
						<span className={ classnames( 'newspack-color-scheme-switch__label', { 'screen-reader-text': isIconOnly } ) }>{ label }</span>
					</span>
				) ) }
			</div>
		</div>
	);
}
