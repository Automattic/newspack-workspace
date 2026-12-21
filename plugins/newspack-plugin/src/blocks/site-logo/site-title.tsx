/**
 * WordPress dependencies
 */
import { useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';

/**
 * Internal dependencies
 */
import { getEditorData } from './use-site-logos';

type Typography = { typography?: { fontFamily?: string } };
type Styles = { styles?: { elements?: { h1?: Typography; heading?: Typography } } };

type CoreSelectors = {
	__experimentalGetCurrentGlobalStylesId?: () => string | undefined;
	__experimentalGetCurrentThemeBaseGlobalStyles?: () => Styles | undefined;
	getEditedEntityRecord: ( kind: string, name: string, key?: string ) => unknown;
	getEntityRecord: ( kind: string, name: string, key?: string, query?: object ) => unknown;
	canUser: ( action: string, resource: { kind: string; name: string; id?: string } ) => boolean | undefined;
};

const kebabCase = ( value: string ) =>
	value
		.replace( /([a-z])([A-Z0-9])/g, '$1-$2' )
		.replace( /([0-9])([a-zA-Z])/g, '$1-$2' )
		.replace( /[^a-zA-Z0-9]+/g, '-' )
		.replace( /^-|-$/g, '' )
		.toLowerCase();

/**
 * A value from global styles as CSS, with a preset reference turned into its custom property as core's style
 * engine does: only the slug is put in kebab case.
 *
 * @param value The value.
 * @return The CSS value.
 */
export const toCssFont = ( value?: string ) => {
	if ( ! value?.startsWith( 'var:' ) ) {
		return value;
	}
	const parts = value.slice( 4 ).split( '|' );
	return `var(--wp--${ [ ...parts.slice( 0, -1 ), kebabCase( parts[ parts.length - 1 ] ) ].join( '--' ) })`;
};

const getFont = ( styles?: Styles ) =>
	styles?.styles?.elements?.h1?.typography?.fontFamily ?? styles?.styles?.elements?.heading?.typography?.fontFamily;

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

			const stylesId = store.__experimentalGetCurrentGlobalStylesId?.();
			let userStyles: Styles | undefined;
			if ( stylesId ) {
				userStyles = store.canUser( 'update', { kind: 'root', name: 'globalStyles', id: stylesId } )
					? ( store.getEditedEntityRecord( 'root', 'globalStyles', stylesId ) as Styles | undefined )
					: ( store.getEntityRecord( 'root', 'globalStyles', stylesId, { context: 'view' } ) as Styles | undefined );
			}
			// Until the site's styles load, the font the page came with already has its style variation.
			const font = userStyles?.styles
				? getFont( userStyles ) ?? getFont( store.__experimentalGetCurrentThemeBaseGlobalStyles?.() )
				: data?.heading_font;

			return {
				title: site?.title ?? data?.site_name ?? '',
				fontFamily: toCssFont( font ) || undefined,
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
