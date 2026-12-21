/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';

/**
 * Internal dependencies
 */
import { getEditorData } from './use-site-logos';

type Styles = { styles?: { elements?: { heading?: { typography?: { fontFamily?: string } } } } };

type GlobalStylesSelectors = {
	__experimentalGetCurrentGlobalStylesId?: () => string | undefined;
	__experimentalGetCurrentThemeBaseGlobalStyles?: () => Styles | undefined;
	getEditedEntityRecord: ( kind: string, name: string, key?: string ) => unknown;
	canUser: ( action: string, resource: { kind: string; name: string } ) => boolean | undefined;
};

/**
 * A font family from global styles as CSS.
 *
 * @param value The value, which may be a preset reference.
 * @return The CSS value.
 */
export const toCssFont = ( value?: string ) => value?.replace( /^var:preset\|font-family\|([a-z0-9-]+)$/i, 'var(--wp--preset--font-family--$1)' );

/**
 * The site title and the font of the theme's headings, with the edits not saved yet, so a style variation
 * picked in the Site Editor shows at once.
 *
 * @return The title and the font.
 */
export function useSiteTitle() {
	return useSelect( select => {
		const store = select( coreStore ) as unknown as GlobalStylesSelectors;
		const data = getEditorData();
		const canEditSite = store.canUser( 'update', { kind: 'root', name: 'site' } );
		const site = canEditSite ? ( store.getEditedEntityRecord( 'root', 'site' ) as { title?: string } | undefined ) : undefined;
		const stylesId = store.__experimentalGetCurrentGlobalStylesId?.();
		const userStyles = stylesId ? ( store.getEditedEntityRecord( 'root', 'globalStyles', stylesId ) as Styles | undefined ) : undefined;
		const themeStyles = store.__experimentalGetCurrentThemeBaseGlobalStyles?.();
		const font =
			userStyles?.styles?.elements?.heading?.typography?.fontFamily ??
			themeStyles?.styles?.elements?.heading?.typography?.fontFamily ??
			data?.heading_font;
		return {
			title: site?.title ?? data?.site_name ?? '',
			fontFamily: toCssFont( font ) || undefined,
		};
	}, [] );
}

/**
 * The site title as core's Site Title block shows it, in place of a logo that is not set.
 *
 * @param props        Component props.
 * @param props.isLink Whether the title links to the home page.
 */
export default function SiteTitle( { isLink }: { isLink: boolean } ) {
	const { title } = useSiteTitle();
	return (
		<p className="wp-block-site-title">
			{ isLink ? (
				<a href={ getEditorData()?.home_url } rel="home" onClick={ event => event.preventDefault() }>
					{ title }
				</a>
			) : (
				title
			) }
		</p>
	);
}
