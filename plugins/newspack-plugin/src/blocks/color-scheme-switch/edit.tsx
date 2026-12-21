/* globals newspack_blocks */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { renderToString } from '@wordpress/element';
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
	return classes.includes( 'is-style-day-night' ) ? 'day-night' : 'simple';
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

const Track = ( { children }: { children?: React.ReactNode } ) => (
	<span className="newspack-color-scheme-switch__track">
		<span className="newspack-color-scheme-switch__fill" />
		<span className="newspack-color-scheme-switch__knob" />
		<span className="newspack-color-scheme-switch__mark">{ children }</span>
	</span>
);

const Toggle = () => (
	<span className="newspack-color-scheme-switch__toggle newspack-color-scheme-switch__toggle--capsule">
		<span className="newspack-color-scheme-switch__label">{ __( 'Dark mode', 'newspack-plugin' ) }</span>
		<Track />
	</span>
);

// Matches the front end's mask, which the PHP builds from the same drawing.
const sunMask = `url("data:image/svg+xml,${ encodeURIComponent( renderToString( sun ).replace( 'stroke-width="1.5"', 'stroke-width="2"' ) ) }")`;

const DayNight = () => (
	<span
		className="newspack-color-scheme-switch__toggle newspack-color-scheme-switch__toggle--day-night"
		style={ { '--newspack-color-scheme-switch-sun': sunMask } as React.CSSProperties }
	>
		<span className="screen-reader-text">{ __( 'Dark mode', 'newspack-plugin' ) }</span>
		<Track>
			<Icon icon={ moon } size={ 24 } />
		</Track>
	</span>
);

const PREVIEWS = { simple: Simple, toggle: Toggle, 'day-night': DayNight };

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
