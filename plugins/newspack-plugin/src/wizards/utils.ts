/**
 * A list in the page's language, such as "A and B".
 *
 * @param {string[]} items Items.
 * @return {string} Joined list.
 */
export const formatList = ( items: string[] ): string => {
	// WordPress locales such as pt_PT_ao90 become tags Intl rejects, and a throw
	// here would unmount the screen.
	try {
		return new Intl.ListFormat( document.documentElement.lang || 'en', { type: 'conjunction' } ).format( items );
	} catch ( e ) {
		return items.join( ', ' );
	}
};
