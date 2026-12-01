/**
 * WordPress dependencies
 */
import { addFilter } from '@wordpress/hooks';

/**
 * Hides Typography options the email can't reproduce: registered fonts may not
 * load in email clients, and neither email renderer outputs text shadow.
 *
 * Set in JS rather than through block editor settings because block themes
 * rebuild those settings from global styles once the editor loads.
 *
 * @param value Setting value from earlier filters.
 * @param path  Setting path, e.g. 'typography.textShadow'.
 * @return Override for hidden options, otherwise the value unchanged.
 */
export const hideUnsupportedTypographySettings = ( value: unknown, path?: string ): unknown => {
	if ( 'typography.textShadow' === path ) {
		return false;
	}
	if ( path?.startsWith( 'typography.fontFamilies' ) ) {
		return [];
	}
	return value;
};

export default () => {
	addFilter( 'blockEditor.useSetting.before', 'newspack-newsletters/hide-typography-settings', hideUnsupportedTypographySettings );
};
