import { debug, getRawId } from './prompts';
import { getCriteria } from '../../criteria/utils';

const day = 1000 * 60 * 60 * 24;
export const periods: Record< string, number > = {
	day,
	week: day * 7,
	month: day * 30,
};

/** Parsed `view_as` query param: `segment:ID`/`all` style flags. */
type ViewAs = Record< string, string | true >;

/** The reader-activation pageview counters, keyed by period ('day'/'week'/'month'). */
export type Pageviews = Record< string, { count: number; start: number } >;

/**
 * Checks if the current page request is a segment or campaign preview.
 *
 * @param {string|null} queryString Query string to parse for view_as param. If not given, get from the current URL.
 *
 * @return {Object|null} View_as object or null.
 */
const parseViewAs = ( queryString: string | null = null ): ViewAs | null => {
	if ( ! queryString ) {
		queryString = window.location.search;
	}
	const params = new URLSearchParams( queryString );
	if ( params.get( 'view_as' ) ) {
		const viewAs = params
			.get( 'view_as' )!
			.split( ';' )
			.reduce< ViewAs >( ( acc, item ) => {
				const parts = item.split( ':' );
				if ( 1 === parts.length ) {
					acc[ parts[ 0 ] ] = true;
				} else {
					acc[ parts[ 0 ] ] = parts[ 1 ];
				}
				return acc;
			}, {} );
		return viewAs;
	}

	return null;
};

/**
 * Checks if the current page request is a single prompt preview.
 *
 * @param {string|null} queryString Query string to parse for pid param. If not given, get from the current URL.
 *
 * @return {number|null} Prompt ID, or null.
 */
export const getPreviewedPromptId = ( queryString: string | null = null ): number | null => {
	if ( ! queryString ) {
		queryString = window.location.search;
	}
	const params = new URLSearchParams( queryString );
	if ( params.get( 'pid' ) ) {
		return parseInt( params.get( 'pid' )! );
	}
	return null;
};

/**
 * Whether the reader matches the segment criteria.
 *
 * @param {Object} segmentCriteria Segment criteria.
 *
 * @return {boolean} True if the reader matches all of the segment's criteria, false if not.
 */
const match = ( segmentCriteria: PopupsSegmentCriteriaItem[] ): boolean => {
	for ( const item of segmentCriteria ) {
		const criteria = getCriteria( item.criteria_id );
		if ( ! criteria ) {
			continue;
		}
		if ( ! criteria.matches( item ) ) {
			return false;
		}
	}
	return true;
};

/**
 * Get the reader's highest-priority segment match, or the segment to preview.
 *
 * Carried segment IDs (see carried-segments.js) count as matched in addition
 * to local criteria matches. They join this comparison because prompt
 * targeting is decided against the single winner, not the matched set.
 *
 * @param {Object}      segments     Segments.
 * @param {string|null} viewAsString Optional, for testing. A query string with viewAs params for previewing a segment.
 * @param {string[]}    carriedIds   Segment IDs carried in from a newsletter click.
 *
 * @return {string|null} Segment ID, or null.
 */
export const getBestPrioritySegment = (
	segments: Record< string, PopupsSegment >,
	viewAsString: string | null = null,
	carriedIds: string[] = []
): string | null => {
	// If previewing as a specific segment.
	const viewAs = parseViewAs( viewAsString );
	if ( viewAs?.segment ) {
		return viewAs.segment as string;
	}

	const matchingSegments: { id: string; priority: number }[] = [];
	for ( const segmentId in segments ) {
		if ( carriedIds.includes( segmentId ) || match( segments[ segmentId ].criteria ) ) {
			matchingSegments.push( {
				id: segmentId,
				priority: segments[ segmentId ].priority,
			} );
		}
	}

	if ( ! matchingSegments.length ) {
		return null;
	}

	matchingSegments.sort( ( a, b ) => a.priority - b.priority );

	return matchingSegments[ 0 ].id;
};

/**
 * Get the IDs of every segment the reader currently matches, sorted for stable
 * serialization (so equal sets compare equal). Unlike getBestPrioritySegment,
 * this returns the full set, not just the highest-priority winner.
 *
 * Criteria matches only: carried segment IDs are excluded, because this set is
 * what syncMatchedSegments() persists to reader data and a carried ID is
 * forgeable, link-supplied input.
 *
 * @param {Object} segments Segments keyed by ID with { criteria, priority } values.
 *
 * @return {string[]} Sorted array of matching segment IDs.
 */
export const getMatchingSegmentIds = ( segments: Record< string, PopupsSegment > ): string[] => {
	const ids: string[] = [];
	for ( const segmentId in segments ) {
		if ( match( segments[ segmentId ].criteria ) ) {
			ids.push( segmentId );
		}
	}
	return ids.sort();
};

/**
 * Whether an admin is browsing as this reader through the User Switching
 * plugin. The reader-activation store hydrates the reader's stored data into a
 * browser that carries the admin's own history and device, so a live match
 * here describes the admin; the reader's stored snapshot is the truth.
 *
 * @return {boolean} True while switched.
 */
export const isSwitchedSession = (): boolean => !! window.newspack_reader_data?.is_switched_session;

/**
 * The reader's highest-priority segment according to their stored snapshot,
 * for a session that must not recompute one (see isSwitchedSession).
 *
 * @param {Object} ras      Reader Activation library object.
 * @param {Object} segments Segments keyed by ID with { criteria, priority } values.
 *
 * @return {string|null} Segment ID, or null when the snapshot names none the page knows.
 */
export const getBestPrioritySegmentFromSnapshot = (
	ras: NewspackReaderActivation | null,
	segments: Record< string, PopupsSegment >
): string | null => {
	// The snapshot is client-asserted JSON: a non-list reads as no snapshot, and
	// ids are compared as strings downstream, so numbers are normalized here.
	const stored = ras?.store?.get( 'matched_segments' );
	const ids = ( Array.isArray( stored ) ? stored : [] ).filter( ( id: unknown ) => [ 'string', 'number' ].includes( typeof id ) ).map( String );
	const known = ids.filter( id => segments[ id ] );
	if ( ! known.length ) {
		return null;
	}
	known.sort( ( a, b ) => segments[ a ].priority - segments[ b ].priority );
	return known[ 0 ];
};

/**
 * Persist the reader's matching segment set to the reader-data store so
 * server-side consumers can read it. Writes only for authenticated readers
 * (anonymous readers have no server-side snapshot) and only when the set
 * changed (the store syncs the write to user meta; avoid redundant churn).
 *
 * @param {Object} ras      Reader Activation library object (window.newspackReaderActivation).
 * @param {Object} segments Segments keyed by ID.
 */
export const syncMatchedSegments = ( ras: NewspackReaderActivation | null, segments: Record< string, PopupsSegment > ): void => {
	// `ras.store.get()` returns `unknown` by design; narrow at this boundary.
	if ( isSwitchedSession() || ! ras?.store || ! ( ras.store.get( 'reader' ) as NewspackReader | null )?.authenticated ) {
		return;
	}
	const ids = getMatchingSegmentIds( segments );
	const current = ( ( ras.store.get( 'matched_segments' ) as string[] ) || [] ).slice().sort();
	if ( JSON.stringify( ids ) === JSON.stringify( current ) ) {
		return;
	}
	ras.store.set( 'matched_segments', ids );
};

/**
 * Check the reader's activity against a given prompt's assigned segments.
 *
 * @param {HTMLElement}  prompt          HTML element of the prompt being checked.
 * @param {string}       matchingSegment ID of the reader's highest-priority matching segment.
 * @param {Object}       ras             Reader Data Library object.
 * @param {null|boolean} override        If true or false, force the value.
 * @return {boolean} True if the prompt should be displayed, false if not.
 */
export const shouldPromptBeDisplayed = (
	prompt: PromptElement,
	matchingSegment: string | null,
	ras: NewspackReaderActivation | null,
	override: boolean | null = null
): boolean => {
	const id = prompt.getAttribute( 'id' );
	const suppression: string[] = [];
	const debugInfo: Record< string, unknown > = {
		element: prompt,
	};

	const shouldDisplay = (): boolean => {
		// By override.
		if ( true === override || false === override ) {
			debugInfo.override = true;
			if ( ! override ) {
				suppression.push( 'Prompt suppressed by override.' );
			}
			return override;
		}

		// If RAS is not available, the prompt should not be displayed.
		if ( ! ras ) {
			suppression.push( 'Prompt not displayed because RAS is not available.' );
			return false;
		}

		// eslint-disable-next-line @wordpress/no-unused-vars-before-return
		const [ start, between, max, reset ] = prompt.getAttribute( 'data-frequency' )!.split( ',' );
		// `ras.store.get()` returns `unknown` by design (values are JSON round-tripped); narrow at this boundary.
		const pageviews = ras.store.get( 'pageviews' ) as Pageviews;
		if ( pageviews[ reset ] ) {
			const views = pageviews[ reset ].count || 0;

			// If reader hasn't amassed enough pageviews yet.
			if ( views <= parseInt( start ) ) {
				suppression.push( `Prompt displayed starting at pageview ${ parseInt( start ) + 1 }. Reader has only ${ views } pageviews.` );
				return false;
			}

			// If not displaying every pageview.
			if ( 0 < Number( between ) ) {
				const viewsAfterStart = Math.max( 0, views - ( parseInt( start ) + 1 ) );
				if ( 0 < viewsAfterStart % ( parseInt( between ) + 1 ) ) {
					suppression.push( `Prompt displayed once every ${ parseInt( between ) + 1 } pageviews.` );
					return false;
				}
			}

			// If there's a max frequency.
			const promptId = getRawId( id! );
			const seenEvents = ( ras.getActivities( 'prompt_seen' ) || [] ).filter( activity => {
				return activity.data?.prompt_id === promptId && periods[ reset ] > Date.now() - activity.timestamp;
			} );
			if ( 0 < parseInt( max ) && seenEvents.length >= parseInt( max ) ) {
				suppression.push( `Prompt already displayed the max of ${ max } times.` );
				return false;
			}
		}

		// Handle UTM suppression.
		const suppressByUTM = prompt.getAttribute( 'data-suppression' );
		if ( suppressByUTM ) {
			// `ras.store.get()` returns `unknown` by design; narrow at this boundary.
			const suppressionValues = ( ras.store.get( 'utm_source' ) as string[] ) || [];
			const params = new URLSearchParams( window.location.search );
			const currentUTM = params.get( 'utm_source' );
			let suppressedByUTM = false;
			if ( -1 < suppressionValues.indexOf( suppressByUTM ) ) {
				suppressedByUTM = true;
			}
			if ( ! suppressedByUTM && suppressByUTM === currentUTM ) {
				suppressedByUTM = true;
				ras.store.set( 'utm_source', [ ...suppressionValues, currentUTM ] );
			}
			if ( suppressedByUTM ) {
				suppression.push( `Prompt suppressed by utm_source=${ suppressByUTM }.` );
				return false;
			}
		}

		// By assigned segments.
		const assignedSegments = prompt.getAttribute( 'data-segments' ) ? prompt.getAttribute( 'data-segments' )!.split( ',' ) : null;
		// A `null` matchingSegment is never in `assignedSegments`, so the explicit
		// null branch preserves the original `indexOf( null ) === -1` outcome while
		// narrowing `matchingSegment` to `string` for the lookup.
		if ( assignedSegments && ( null === matchingSegment || 0 > assignedSegments.indexOf( matchingSegment ) ) ) {
			suppression.push( 'Reader does not match prompt’s assigned segments.' );
			return false;
		}

		return true;
	};

	const display = shouldDisplay();
	debugInfo.displayed = display;
	if ( 0 < suppression.length ) {
		debugInfo.suppression = suppression;
	}
	debug( id, debugInfo );

	return display;
};

/**
 * Get an override value to supersede segmentation and frequency controls. Possible values:
 * - true - The prompt will always be displayed.
 * - false - The prompt will never be displaeyd.
 * - null (default) - Let segmentation and frequency controls determine if the prompt should be displayed.
 *
 * @param {number}      promptId         ID of the prompt to check.
 * @param {boolean}     isOverlay        Whether the prompt is an overlay prompt.
 * @param {boolean}     overlayDisplayed Whether another overlay prompt has already been displayed.
 * @param {string|null} pidString        Optional, for testing. A query string containing a PID param.
 *
 * @return {boolean|null} The override value to pass to the shouldPromptBeDisplayed function.
 */
export const getOverride = ( promptId: number, isOverlay = false, overlayDisplayed = false, pidString: string | null = null ): boolean | null => {
	// If previewing a single prompt, it should always be displayed.
	if ( promptId === getPreviewedPromptId( pidString ) ) {
		return true;
	}

	// If an overlay and another overlay has already been displayed, it should not be displaeyd.
	if ( isOverlay && overlayDisplayed ) {
		return false;
	}

	// Default behavior lets frequency/segmentation determine whether it should be dipslayed.
	return null;
};
