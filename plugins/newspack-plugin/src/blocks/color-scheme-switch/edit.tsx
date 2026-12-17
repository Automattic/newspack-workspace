/* globals newspack_blocks */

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

const getStyle = ( className = '' ) => {
	const classes = className.split( ' ' );
	if ( classes.includes( 'is-style-toggle' ) ) {
		return 'toggle';
	}
	return classes.includes( 'is-style-segmented' ) ? 'segmented' : 'simple';
};

const Simple = () => (
	<span className="newspack-color-scheme-switch__button">
		<span className="newspack-color-scheme-switch__to-light">
			<Icon icon={ sun } size={ 24 } />
			<span className="screen-reader-text">{ __( 'Switch to light mode', 'newspack-plugin' ) }</span>
		</span>
		<span className="newspack-color-scheme-switch__to-dark">
			<Icon icon={ moon } size={ 24 } />
			<span className="screen-reader-text">{ __( 'Switch to dark mode', 'newspack-plugin' ) }</span>
		</span>
	</span>
);

const Toggle = () => (
	<span className="newspack-color-scheme-switch__toggle">
		<span className="newspack-color-scheme-switch__track">
			<span className="newspack-color-scheme-switch__thumb" />
		</span>
		<span className="newspack-color-scheme-switch__label">{ __( 'Dark mode', 'newspack-plugin' ) }</span>
	</span>
);

const Segmented = () => (
	<div className="newspack-ui newspack-ui__segmented-control__tabs newspack-color-scheme-switch__options">
		{ [
			{ scheme: 'light', label: __( 'Light', 'newspack-plugin' ), icon: sun },
			{ scheme: 'dark', label: __( 'Dark', 'newspack-plugin' ), icon: moon },
		].map( ( { scheme, label, icon } ) => (
			<span
				key={ scheme }
				className={ `newspack-ui__button newspack-ui__button--small newspack-color-scheme-switch__option newspack-color-scheme-switch__option--${ scheme }` }
			>
				<Icon icon={ icon } size={ 24 } />
				<span>{ label }</span>
			</span>
		) ) }
	</div>
);

const PREVIEWS = { simple: Simple, toggle: Toggle, segmented: Segmented };

/**
 * A still picture of the switch. The stylesheet shows the state of the scheme the canvas shows.
 *
 * @param props                      Component props.
 * @param props.attributes           Block attributes.
 * @param props.attributes.className The block's extra classes, which carry its style.
 */
export default function ColorSchemeSwitchEdit( { attributes: { className } }: { attributes: { className?: string } } ) {
	const isEnabled = newspack_blocks.is_dark_mode_enabled;
	const blockProps = useBlockProps( { className: isEnabled ? 'newspack-color-scheme-switch' : undefined } );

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

	const Preview = PREVIEWS[ getStyle( className ) ];

	return (
		<div { ...blockProps }>
			<Preview />
		</div>
	);
}
