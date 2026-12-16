/**
 * Internal dependencies
 */
import { resolveSlot } from '../../shared/logos';
import type { LogoImages, LogoSlot } from '../../shared/logos';
import { getEditorData } from './use-site-logos';
import type { SiteLogoAttributes } from './types';

/**
 * The attributes of the plain image in the saved markup.
 *
 * @param logos The site's logos.
 * @param slot  The logo the block shows.
 * @return The attributes. Empty when no logo is set.
 */
export default function getFallback( logos: LogoImages, slot: LogoSlot ): Partial< SiteLogoAttributes > {
	const shownSlot = resolveSlot( logos, slot );
	const image = shownSlot && logos[ shownSlot ];
	if ( ! image ) {
		return {};
	}
	return {
		fallbackUrl: image.url,
		fallbackAlt: image.alt || getEditorData()?.site_name,
		fallbackHref: getEditorData()?.home_url,
	};
}
