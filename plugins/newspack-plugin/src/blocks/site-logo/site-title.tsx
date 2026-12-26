/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { getCSSValueFromRawStyle } from '@wordpress/style-engine';

/**
 * Internal dependencies
 */
import { getEditorData } from './use-site-logos';

type Typography = { typography?: { fontFamily?: unknown } };
type Styles = { styles?: { elements?: { h1?: Typography; heading?: Typography } } };

type CoreSelectors = {
	__experimentalGetCurrentGlobalStylesId?: () => string | undefined;
	__experimentalGetCurrentThemeBaseGlobalStyles?: () => Styles | undefined;
	getEditedEntityRecord: ( kind: string, name: string, key?: string ) => unknown;
	getEntityRecord: ( kind: string, name: string, key?: string, query?: object ) => unknown;
	canUser: ( action: string, resource: { kind: string; name: string; id?: string } ) => boolean | undefined;
};

/**
 * A font family from global styles as CSS, with a preset reference turned into its custom property.
 *
 * @param value The value. Anything but a string, such as a reference to another style, is not a font.
 * @return The CSS value, or undefined.
 */
export const toCssFont = ( value: unknown ) => ( typeof value === 'string' && value !== '' ? getCSSValueFromRawStyle( value ) : undefined );

const getFont = ( styles: Styles | undefined, element: 'h1' | 'heading' ) =>
	toCssFont( styles?.styles?.elements?.[ element ]?.typography?.fontFamily );

/**
 * The site title and the font of the theme's top-level headings, with the edits not saved yet, so a style
 * variation picked in the Site Editor shows at once.
 *
 * @param isShown Whether the block shows the title. Nothing is read when it does not.
 * @return The title and the font.
 */
export function useSiteTitle( isShown: boolean ) {
	return useSelect(
		select => {
			if ( ! isShown ) {
				return { title: '', fontFamily: undefined };
			}
			const store = select( coreStore ) as unknown as CoreSelectors;
			const data = getEditorData();
			const site = store.canUser( 'update', { kind: 'root', name: 'site' } )
				? ( store.getEditedEntityRecord( 'root', 'site' ) as { title?: string } | undefined )
				: undefined;
			const title = site?.title ?? data?.site_name ?? '';
			const pageFont = toCssFont( data?.heading_font );

			const stylesId = store.__experimentalGetCurrentGlobalStylesId?.();
			const canEditStyles = stylesId ? store.canUser( 'update', { kind: 'root', name: 'globalStyles', id: stylesId } ) : undefined;
			// Until the permission, the site's styles and the theme's are known, the font the page came with already has its style variation.
			if ( ! stylesId || canEditStyles === undefined ) {
				return { title, fontFamily: pageFont };
			}
			const userStyles = (
				canEditStyles
					? store.getEditedEntityRecord( 'root', 'globalStyles', stylesId )
					: store.getEntityRecord( 'root', 'globalStyles', stylesId, { context: 'view' } )
			) as Styles | undefined;
			const themeStyles = store.__experimentalGetCurrentThemeBaseGlobalStyles?.();
			if ( ! userStyles?.styles || ! themeStyles ) {
				return { title, fontFamily: pageFont };
			}
			return {
				title,
				fontFamily:
					getFont( userStyles, 'h1' ) ??
					getFont( themeStyles, 'h1' ) ??
					getFont( userStyles, 'heading' ) ??
					getFont( themeStyles, 'heading' ),
			};
		},
		[ isShown ]
	);
}

/**
 * The site title as core's Site Title block shows it, in place of a logo that is not set.
 *
 * @param props        Component props.
 * @param props.title  The site title.
 * @param props.isLink Whether the title links to the home page.
 */
export default function SiteTitle( { title, isLink }: { title: string; isLink: boolean } ) {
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
