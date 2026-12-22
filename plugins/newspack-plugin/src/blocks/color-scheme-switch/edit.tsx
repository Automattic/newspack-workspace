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

// Matches Newspack_UI::get_icon_image(), which builds the front end's images.
const iconImage = ( icon: React.ReactElement ) =>
	`url("data:image/svg+xml,${ encodeURIComponent( renderToString( icon ).replace( 'stroke-width="1.5"', 'stroke-width="1.75"' ) ) }")`;

const icons = {
	'--newspack-ui-switch-icon-off': iconImage( sun ),
	'--newspack-ui-switch-icon-on': iconImage( moon ),
} as React.CSSProperties;

const Switch = ( { hasIcons = false }: { hasIcons?: boolean } ) => (
	<span
		className={ `newspack-ui__switch newspack-ui__switch--inherit-color newspack-color-scheme-switch__toggle${
			hasIcons ? ' newspack-ui__switch--icons' : ''
		}` }
		style={ hasIcons ? icons : undefined }
	>
		<span className={ `newspack-ui__switch__label${ hasIcons ? ' screen-reader-text' : '' }` }>{ __( 'Dark mode', 'newspack-plugin' ) }</span>
		<span className="newspack-ui__switch__track">
			<span className="newspack-ui__switch__fill" />
			<span className="newspack-ui__switch__knob" />
			<span className="newspack-ui__switch__mark" />
		</span>
	</span>
);

const Toggle = () => <Switch />;

const DayNight = () => <Switch hasIcons />;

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
