/**
 * Changes to core's Site Logo block while the Newspack one is available.
 */

/**
 * WordPress dependencies
 */
import { addFilter } from '@wordpress/hooks';
import { createHigherOrderComponent } from '@wordpress/compose';
import type { ComponentType, CSSProperties } from 'react';

/**
 * Internal dependencies
 */
import { resolveSlot } from '../../shared/logos';
import useSiteLogos, { getEditorData } from './use-site-logos';

const CORE_BLOCK = 'core/site-logo';

type BlockSettings = { supports?: Record< string, unknown > };

type ListBlockProps = {
	name: string;
	wrapperProps?: { className?: string; style?: CSSProperties };
};

/**
 * Leave core's block out of the inserter. Blocks already on the site keep working.
 */
addFilter( 'blocks.registerBlockType', 'newspack-plugin/site-logo/hide-core-block', ( settings: BlockSettings, name: string ) =>
	name === CORE_BLOCK && getEditorData()?.replaces_core ? { ...settings, supports: { ...settings.supports, inserter: false } } : settings
);

function SwitchingBlock( { Block, ...props }: ListBlockProps & { Block: ComponentType< ListBlockProps > } ) {
	const { logos } = useSiteLogos();
	const darkUrl = resolveSlot( logos, 'logo-reversed' ) === 'logo-reversed' && logos.logo ? logos[ 'logo-reversed' ]?.url : undefined;
	if ( ! darkUrl ) {
		return <Block { ...props } />;
	}
	const wrapperProps = {
		...props.wrapperProps,
		style: { ...props.wrapperProps?.style, '--newspack-logo-dark': `url(${ JSON.stringify( darkUrl ) })` } as CSSProperties,
	};
	return <Block { ...props } wrapperProps={ wrapperProps } />;
}

/**
 * Show the reversed logo in core's block when the canvas is dark, as the site does.
 */
addFilter(
	'editor.BlockListBlock',
	'newspack-plugin/site-logo/switch-core-block',
	createHigherOrderComponent(
		( Block: ComponentType< ListBlockProps > ) => ( props: ListBlockProps ) => {
			const { has_dark_mode: hasDarkMode, is_email: isEmail } = getEditorData() ?? {};
			return props.name === CORE_BLOCK && hasDarkMode && ! isEmail ? <SwitchingBlock { ...props } Block={ Block } /> : <Block { ...props } />;
		},
		'withDarkSiteLogo'
	)
);
