/**
 * WordPress dependencies
 */
import { __, _n, _x, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';
import { dateI18n, getSettings } from '@wordpress/date';

/**
 * Internal dependencies
 */
import { formatCount } from '../../../../../../packages/components/src/breadcrumbs/format-count';
import { formatList } from '../../../../utils';

/** A badge's semantic intent, as the Badge component accepts it. */
type BadgeIntent = 'high' | 'medium' | 'low' | 'stable' | 'informational' | 'draft' | 'none';

export const DASH = '—';

/**
 * Where the tab's requests go: newspack-popups owns the tests and their routes.
 */
export const REST_BASE = '/newspack-popups/v1/ab-tests';

/**
 * A queue that runs one request at a time, in the order they were added.
 *
 * The tab loads every card's results when it opens, and a results request that
 * misses the server's hourly cache asks the stats source for several reports,
 * so a page of cards all at once can exhaust the source's quota. A task that
 * fails doesn't stop the ones after it.
 *
 * @return {Function} Takes a function that returns a promise, and returns a
 *                    promise for its result once it has run.
 */
export const createRequestQueue = () => {
	let tail: Promise< unknown > = Promise.resolve();
	return < T >( task: () => Promise< T > ): Promise< T > => {
		const run = tail.then( task );
		tail = run.catch( () => {} );
		return run;
	};
};

/**
 * Card order, and the Status filter's: what needs the publisher first, ended
 * tests last.
 */
export const STATUS_ORDER = [ 'needs-attention', 'incomplete', 'draft', 'running', 'ended' ];

/**
 * A test's state from its variants' post statuses.
 *
 * @param {Object} test A test from the list route.
 * @return {string} 'running', 'needs-attention', 'draft', 'incomplete' or 'ended'.
 */
export const getTestStatus = ( test: ABTest ): string => {
	if ( test?.status === 'ended' ) {
		return 'ended';
	}
	const variants = ( test && test.variants ) || {};
	const letters = Object.keys( variants );
	const challengers = letters.filter( letter => letter !== 'a' );
	if ( ! variants.a || challengers.length === 0 ) {
		return 'incomplete';
	}
	if ( letters.some( letter => false === variants[ letter ].eligible ) ) {
		return 'needs-attention';
	}
	return letters.every( letter => variants[ letter ].status === 'publish' ) ? 'running' : 'draft';
};

/**
 * A test's place in the card order. A running test with a winner the card
 * would name goes ahead of the other running tests: it is ready to end.
 *
 * @param {Object} test A test from the list route.
 * @return {number} Rank, lowest first.
 */
const getSortRank = ( test: ABTest ): number => {
	const status = getTestStatus( test );
	const rank = STATUS_ORDER.indexOf( status ) * 2;
	// The list's cached results rather than the card's own, so cards never
	// move once their results load. A cache miss ranks a test as plain
	// running until a later load.
	return 'running' === status && getRecommendation( test, test.cached_stats ).winner ? rank - 1 : rank;
};

/**
 * @param {Object[]} tests Tests from the list route.
 * @return {Object[]} The tests in card order.
 */
export const sortTests = ( tests: ABTest[] ): ABTest[] => [ ...tests ].sort( ( a, b ) => getSortRank( a ) - getSortRank( b ) );

/**
 * @param {string} status From getTestStatus().
 * @return {string} Label.
 */
export const getStatusLabel = ( status: string ): string => {
	switch ( status ) {
		case 'running':
			return __( 'Running', 'newspack-plugin' );
		case 'needs-attention':
			return __( 'Needs attention', 'newspack-plugin' );
		case 'draft':
			return __( 'Draft', 'newspack-plugin' );
		case 'ended':
			return __( 'Ended', 'newspack-plugin' );
		default:
			return __( 'Incomplete', 'newspack-plugin' );
	}
};

/**
 * @param {string} status From getTestStatus().
 * @return {string} A `Badge` intent.
 */
export const getStatusIntent = ( status: string ): BadgeIntent => {
	switch ( status ) {
		case 'running':
			return 'stable';
		case 'needs-attention':
			return 'high';
		case 'draft':
			return 'draft';
		case 'ended':
			return 'informational';
		default:
			return 'low';
	}
};

/**
 * A percentage in the page's language, which in wp-admin is the admin's own,
 * so the decimal mark and the percent sign's place match the translated
 * sentence around it: "2,69 %" in French, "%2,69" in Turkish. The language
 * comes from the page, as formatCount() reads it, and the same fallback
 * applies to locale tags Intl rejects.
 *
 * @param {number} percent  Value out of 100.
 * @param {number} decimals Digits after the decimal mark, always shown.
 * @param {Object} options  More Intl.NumberFormat options.
 * @return {string} Formatted.
 */
const formatPercent = ( percent: number, decimals: number, options: Intl.NumberFormatOptions = {} ): string => {
	const formatOptions: Intl.NumberFormatOptions = {
		style: 'percent',
		minimumFractionDigits: decimals,
		maximumFractionDigits: decimals,
		...options,
	};
	const value = Number( percent ) / 100;
	const lang = ( typeof document !== 'undefined' && document.documentElement.lang ) || '';
	const subtags = lang.replace( /_/g, '-' ).split( '-' ).filter( Boolean );
	while ( subtags.length ) {
		try {
			return new Intl.NumberFormat( subtags.join( '-' ), formatOptions ).format( value );
		} catch {
			subtags.pop();
		}
	}
	return new Intl.NumberFormat( undefined, formatOptions ).format( value );
};

/**
 * @param {?number} rate Conversions per hundred readers.
 * @return {string} Formatted.
 */
export const formatRate = ( rate: number | null | undefined ): string => ( rate === null || rate === undefined ? DASH : formatPercent( rate, 2 ) );

/**
 * @param {?number} lift Percent change against A.
 * @return {string} Formatted, signed unless it rounds to zero.
 */
export const formatLift = ( lift: number | null | undefined ): string =>
	lift === null || lift === undefined ? DASH : formatPercent( lift, 1, { signDisplay: 'exceptZero' } );

/**
 * Confidence split into the percentage and its label.
 *
 * @param {?Object} comparison A comparison from the stats route.
 * @param {Object}  labels     Label key => text.
 * @return {{percent: ?string, label: string}} The percentage, or null without a confidence, and the label.
 */
export const confidenceParts = (
	comparison: ABTestComparison | null | undefined,
	labels: Record< string, string > = {}
): { percent: string | null; label: string } => {
	const confidence = comparison?.confidence;
	return {
		percent: confidence === null || confidence === undefined ? null : formatPercent( confidence, 1 ),
		label: ( comparison && labels?.[ comparison.label as string ] ) || '',
	};
};

/**
 * Confidence as text: the percentage then the label, or the label alone.
 *
 * @param {?Object} comparison A comparison from the stats route.
 * @param {Object}  labels     Label key => text.
 * @return {string} Formatted.
 */
export const formatConfidence = ( comparison: ABTestComparison | null | undefined, labels: Record< string, string > = {} ): string => {
	if ( ! comparison ) {
		return DASH;
	}
	const { percent, label } = confidenceParts( comparison, labels );
	if ( ! percent ) {
		return label || DASH;
	}
	return `${ percent } ${ label }`.trim();
};

/**
 * @param {string} unit 'readers' or 'events'.
 * @return {string} The count column's heading.
 */
export const getCountLabel = ( unit?: string ): string =>
	unit === 'events' ? __( 'Views', 'newspack-plugin' ) : __( 'Readers', 'newspack-plugin' );

/**
 * A keeps its share and the other versions divide the rest evenly, which is
 * how readers are assigned.
 *
 * @param {number}   controlShare Percent of readers who see A.
 * @param {string[]} letters      The test's version letters.
 * @return {string} The split, such as "50% see A, 50% see B."
 */
export const splitSummary = ( controlShare: number, letters: string[] = [ 'a', 'b' ] ): string => {
	const challengers = letters.filter( letter => letter !== 'a' ).sort();
	if ( challengers.length === 0 ) {
		challengers.push( 'b' );
	}
	if ( challengers.length === 1 ) {
		return sprintf(
			// Translators: %1$d is the share of readers who see version A, %2$d the share who see the other version, %3$s that version's letter such as "B".
			__( '%1$d%% see A, %2$d%% see %3$s.', 'newspack-plugin' ),
			controlShare,
			100 - controlShare,
			challengers[ 0 ].toUpperCase()
		);
	}
	// Rounding each share on its own can total 101; the last version takes the
	// remainder so the line always adds up to 100.
	const rest = 100 - controlShare;
	const challengerShare = Math.round( rest / challengers.length );
	const lastShare = rest - challengerShare * ( challengers.length - 1 );
	const parts = [ 'a', ...challengers ].map( ( letter, index ) => {
		let share = challengerShare;
		if ( letter === 'a' ) {
			share = controlShare;
		} else if ( index === challengers.length ) {
			share = lastShare;
		}
		return sprintf(
			// Translators: %1$d is a share of readers, %2$s a version letter such as "C".
			__( '%1$d%% see %2$s', 'newspack-plugin' ),
			share,
			letter.toUpperCase()
		);
	} );
	return sprintf(
		// Translators: %s is a list such as "60% see A, 20% see B and 20% see C".
		_x( '%s.', 'list of version shares', 'newspack-plugin' ),
		formatList( parts )
	);
};

/**
 * What the Start A/B Test modal says about a suggested goal, by goal. The
 * suggestion itself comes from the server, which reads the prompt's blocks the
 * way the editor's suggestGoal() does; these lines follow its wording.
 */
export const GOAL_SUGGESTION_HELP: Record< string, string > = {
	subscription: __( 'What a reader does that counts as a success. Suggested from the Checkout Button in this prompt.', 'newspack-plugin' ),
	donation: __( 'What a reader does that counts as a success. Suggested from the Donate block in this prompt.', 'newspack-plugin' ),
	form_submission: __( 'What a reader does that counts as a success. Suggested from the sign-up form in this prompt.', 'newspack-plugin' ),
	link_click: __( 'What a reader does that counts as a success. Suggested from the link in this prompt.', 'newspack-plugin' ),
};

/**
 * Whether a prompt can start a test from the tab's picker: published, in no
 * test, and on a placement a test can use. A prompt's own menu also offers
 * drafts, as the editor's panel does; the picker lists only what is live.
 *
 * @param {Object} prompt A prompt from the list route's `prompts`.
 * @return {boolean} Startable.
 */
export const canStartFromPicker = ( prompt: ABTestPromptState ): boolean =>
	'publish' === prompt.status && ! prompt.test_id && ! prompt.ineligible_reason;

/**
 * The prompts the tab's picker offers, and whether any published prompt was
 * left out for its placement alone, so the picker can say why.
 *
 * @param {Object[]} prompts The list route's `prompts`.
 * @return {{ startable: Object[], hasIneligible: boolean }} Picker contents.
 */
export const getPickerPrompts = ( prompts: ABTestPromptState[] = [] ): { startable: ABTestPromptState[]; hasIneligible: boolean } => ( {
	startable: prompts.filter( canStartFromPicker ),
	hasIneligible: prompts.some( prompt => 'publish' === prompt.status && ! prompt.test_id && !! prompt.ineligible_reason ),
} );

/**
 * Wraps a fetcher so that only the latest call's result reaches `onSettle`.
 * Two calls close together can resolve out of order; without this, the earlier
 * response could land last and overwrite the newer one. A failure settles with
 * null, under the same rule.
 *
 * @param {Function} fetcher  Returns a promise.
 * @param {Function} onSettle Called with the latest call's result, or null.
 * @return {Function} Starts a fetch; returns its promise.
 */
export const latestOnly = < T >( fetcher: () => Promise< T >, onSettle: ( value: T | null ) => void ) => {
	let latest = 0;
	return () => {
		const request = ++latest;
		const settle = ( value: T | null ) => request === latest && onSettle( value );
		return fetcher().then( settle, () => settle( null ) );
	};
};

/**
 * The link that opens one test's card on the A/B Tests tab.
 *
 * @param {string} testId Test ID.
 * @return {string} Hash route.
 */
export const testCardHash = ( testId: string ): string => `#/ab-tests?test=${ encodeURIComponent( testId ) }`;

/**
 * Where to go once version B exists: its editor, which says the test was created.
 *
 * @param {Object} result The start route's result.
 */
export const openVersionB = ( result: ABTestStartResult | null | undefined ): void => {
	if ( result?.version_b?.edit_link ) {
		window.location.assign( addQueryArgs( result.version_b.edit_link, { 'newspack-ab-test': 'created' } ) );
	} else {
		window.location.reload();
	}
};

/**
 * Whether a test is splitting readers now, so its card leads with End Test.
 * A Needs Attention test qualifies only while every version is still
 * published.
 *
 * @param {Object} test The test.
 * @return {boolean} Splitting readers.
 */
export const canEndTest = ( test: ABTest ): boolean => {
	const status = getTestStatus( test );
	if ( status !== 'running' && status !== 'needs-attention' ) {
		return false;
	}
	return Object.values( test.variants ).every( variant => variant.status === 'publish' );
};

/**
 * Whether a test that isn't splitting readers can still be ended, from its
 * card's menu. The server ends any test that hasn't ended, and since an editor
 * save can't clear a prompt's Test ID, ending is how a prompt leaves a test
 * that never ran.
 *
 * @param {Object} test The test.
 * @return {boolean} Endable from the menu.
 */
export const canEndTestFromMenu = ( test: ABTest ): boolean =>
	getTestStatus( test ) !== 'ended' && Object.keys( test?.variants || {} ).length > 0 && ! canEndTest( test );

/**
 * The version a Reliable result names as the winner, however young the test.
 *
 * A Reliable result for a challenger that converts worse than A is A winning,
 * but only once every challenger is Reliable: until then a weaker one could
 * still be the best.
 *
 * @param {Object}  test  The test.
 * @param {?Object} stats Its stats, or null.
 * @return {?string} The winning letter, or null.
 */
const getReliableWinner = ( test: ABTest, stats: ABTestStats | null | undefined ): string | null => {
	if ( ! stats || stats.source?.state === 'unavailable' ) {
		return null;
	}
	const statVariants = stats.variants || {};
	const reliable = Object.keys( stats.comparisons || {} ).filter(
		letter => test.variants?.[ letter ] && stats.comparisons?.[ letter ]?.label === 'reliable' && statVariants[ letter ]
	);
	const better = reliable.filter( letter => ( statVariants[ letter ]?.lift ?? 0 ) > 0 );
	if ( better.length > 0 ) {
		// `as number`: the comparison keeps JS's own coercion of a missing rate, so
		// the ranking is unchanged from the untyped version.
		return better.reduce( ( top, letter ) =>
			( statVariants[ letter ]?.rate as number ) > ( statVariants[ top ]?.rate as number ) ? letter : top
		);
	}
	if ( reliable.length > 0 && reliable.length === Object.keys( test.variants ).length - 1 ) {
		return 'a';
	}
	return null;
};

/**
 * Which version the End Test modal recommends keeping, and why.
 *
 * Only a Reliable result names a winner, and only once the test is past the
 * server's young-test age: early results swing. Anything else recommends A,
 * the version readers saw before the test.
 *
 * @param {Object}  test  The test.
 * @param {?Object} stats Its stats, or null.
 * @return {{ letter: string, winner: boolean }} The letter to recommend, and
 *                                               whether a reliable winner backs it.
 */
export const getRecommendation = ( test: ABTest, stats: ABTestStats | null | undefined ): ABTestRecommendation => {
	// The server's young-test flag, so the two never disagree about the age.
	const winner = stats?.flags?.young_test === false ? getReliableWinner( test, stats ) : null;
	return winner ? { letter: winner, winner: true } : { letter: 'a', winner: false };
};

/**
 * The version a verdict sets against another: A, or when it is A, the best of
 * the rest.
 *
 * @param {string}   letter  The version named.
 * @param {string[]} letters The versions with a rate.
 * @param {Object}   rates   Letter => rate.
 * @return {?string} The other letter, or null.
 */
const getCounterpart = ( letter: string, letters: string[], rates: Record< string, number > ): string | null => {
	if ( letter !== 'a' && letters.includes( 'a' ) ) {
		return 'a';
	}
	const rest = letters.filter( other => other !== letter );
	return rest.length ? rest.reduce( ( top, other ) => ( rates[ other ] > rates[ top ] ? other : top ) ) : null;
};

/**
 * One bar per version, as a share of the leader's rate.
 *
 * @param {string[]} letters The test's versions.
 * @param {Object}   rates   Letter => rate, for the versions with one.
 * @return {{ placeholder: boolean, rows: Object[] }} Each row's `letter` and `width` in percent.
 */
const getBars = ( letters: string[], rates: Record< string, number > ): ABTestBars => {
	const top = Math.max( 0, ...Object.values( rates ) );
	if ( top <= 0 ) {
		return { placeholder: true, rows: letters.map( letter => ( { letter, width: 100 } ) ) };
	}
	return {
		placeholder: false,
		rows: letters.map( letter => ( { letter, width: Math.round( ( ( rates[ letter ] ?? 0 ) / top ) * 1000 ) / 10 } ) ),
	};
};

/**
 * Beyond this many days, an estimate says the test may never get there
 * rather than giving a figure nobody should plan around.
 */
const MAX_ESTIMATE_DAYS = 30;

/**
 * The comparison behind a pair of versions: the challenger's against A.
 *
 * @param {string}  leader      The version ahead.
 * @param {string}  other       The version it is set against.
 * @param {?Object} comparisons Letter => comparison, from the stats route.
 * @return {?Object} The comparison, or null when the pair doesn't include A.
 */
const getPairComparison = ( leader: string, other: string, comparisons: Record< string, ABTestComparison > | undefined ): ABTestComparison | null => {
	if ( leader !== 'a' && other !== 'a' ) {
		return null;
	}
	return comparisons?.[ leader === 'a' ? other : leader ] || null;
};

/**
 * The version ahead of a running test with no reliable winner, the version a
 * card sets against it, and their comparison. Null when there is no leader to
 * name: no results, a single counted version, or a tie.
 *
 * @param {Object}  test  The test.
 * @param {?Object} stats Its stats, or null.
 * @return {?{ leader: string, other: string, comparison: ?Object }} The pair.
 */
export const getLeadingPair = ( test: ABTest, stats: ABTestStats | null | undefined ): ABTestLeadingPair | null => {
	if ( ! stats || stats.source?.state === 'unavailable' ) {
		return null;
	}
	const counted = Object.keys( test.variants || {} )
		.sort()
		.filter( letter => ( stats.variants?.[ letter ]?.readers ?? 0 ) > 0 && null !== ( stats.variants?.[ letter ]?.rate ?? null ) );
	if ( counted.length < 2 ) {
		return null;
	}
	const rates: Record< string, number > = Object.fromEntries(
		counted.map( letter => [ letter, Number( stats.variants?.[ letter ]?.rate ) ] as [ string, number ] )
	);
	const leader = counted.reduce( ( top, letter ) => ( rates[ letter ] > rates[ top ] ? letter : top ) );
	const other = getCounterpart( leader, counted, rates );
	if ( ! other || rates[ leader ] === rates[ other ] ) {
		return null;
	}
	return { leader, other, comparison: getPairComparison( leader, other, stats.comparisons ) };
};

/**
 * The sentence naming an Early signal, such as "Early signal: 88.2% confident
 * B is better than A. A reliable result needs 95% confidence."
 *
 * @param {Object}  pair   From getLeadingPair().
 * @param {Object}  copy   The list route's `labels` and `thresholds`.
 * @param {boolean} winner Say "a reliable winner" rather than "a reliable result".
 * @return {?string} The sentence, or null below an Early signal.
 */
export const getEarlySignalText = ( pair: ABTestLeadingPair | null, copy: ABTestCopy = {}, winner = false ): string | null => {
	if ( ! pair || pair.comparison?.label !== 'directional' || null === ( pair.comparison.confidence ?? null ) ) {
		return null;
	}
	const label = copy.labels?.directional || __( 'Early signal', 'newspack-plugin' );
	const needed = formatPercent( copy.thresholds?.reliable ?? 95, 0 );
	const args: [ string, string, string, string, string ] = [
		label,
		formatPercent( pair.comparison.confidence as number, 1 ),
		pair.leader.toUpperCase(),
		pair.other.toUpperCase(),
		needed,
	];
	return winner
		? sprintf(
				// Translators: %1$s is a confidence label such as "Early signal", %2$s a percentage such as "88.2%", %3$s and %4$s version letters, %5$s the percentage a reliable result needs.
				__( '%1$s: %2$s confident %3$s is better than %4$s. A reliable winner needs %5$s confidence.', 'newspack-plugin' ),
				...args
		  )
		: sprintf(
				// Translators: %1$s is a confidence label such as "Early signal", %2$s a percentage such as "88.2%", %3$s and %4$s version letters, %5$s the percentage a reliable result needs.
				__( '%1$s: %2$s confident %3$s is better than %4$s. A reliable result needs %5$s confidence.', 'newspack-plugin' ),
				...args
		  );
};

/**
 * A reader count rounded to two significant figures, since an estimate's
 * precision is no finer than that.
 *
 * @param {number} readers Readers.
 * @return {number} Rounded.
 */
const roundReaders = ( readers: number ): number => {
	if ( readers < 100 ) {
		return readers;
	}
	const step = 10 ** ( Math.floor( Math.log10( readers ) ) - 1 );
	return Math.round( readers / step ) * step;
};

/**
 * @param {number} count Readers, or views when the source counts events.
 * @param {string} unit  'readers' or 'events'.
 * @return {string} Such as "2,900 more readers".
 */
const moreCount = ( count: number, unit: string ): string => {
	const rounded = roundReaders( count );
	if ( unit === 'events' ) {
		return sprintf(
			// Translators: %s is a number of views.
			_n( '%s more view', '%s more views', rounded, 'newspack-plugin' ),
			formatCount( rounded )
		);
	}
	return sprintf(
		// Translators: %s is a number of readers.
		_n( '%s more reader', '%s more readers', rounded, 'newspack-plugin' ),
		formatCount( rounded )
	);
};

/**
 * @param {number} days Days.
 * @return {string} Such as "9 days".
 */
const dayCount = ( days: number ): string =>
	sprintf(
		// Translators: %d is a number of days.
		_n( '%d day', '%d days', days, 'newspack-plugin' ),
		days
	);

/**
 * How much longer a test needs, from a comparison's server estimate: readers
 * and days to a reliable result, and to an Early signal while it has none.
 *
 * @param {?Object} estimate A comparison's `estimate`.
 * @param {string}  unit     What the source counted: 'readers' or 'events'.
 * @return {?string} The sentence, or null without an estimate to give.
 */
export const getEstimateText = ( estimate: ABTestEstimate | null | undefined, unit = 'readers' ): string | null => {
	const { directional, reliable } = estimate || {};
	const reliableDays = reliable?.days;
	if ( ! reliable || ! reliableDays || ( directional && ! directional.days ) ) {
		return null;
	}
	const earlyDays = directional?.days;
	const early = directional && earlyDays && earlyDays <= MAX_ESTIMATE_DAYS ? { readers: directional.readers, days: earlyDays } : null;
	if ( reliableDays > MAX_ESTIMATE_DAYS ) {
		const lowTraffic = __( 'This test may not reach a reliable result at its current traffic.', 'newspack-plugin' );
		if ( ! early ) {
			return lowTraffic;
		}
		return `${ sprintf(
			// Translators: %1$s is a number of readers or views such as "1,000 more readers", %2$s a number of days such as "3 days". "Early signal" is the name of a confidence label; translate it as that label is translated.
			__( 'About %1$s, or about %2$s at the current pace, to reach an Early signal.', 'newspack-plugin' ),
			moreCount( early.readers, unit ),
			dayCount( early.days )
		) } ${ lowTraffic }`;
	}
	if ( early ) {
		return sprintf(
			// Translators: %1$s and %3$s are numbers of readers or views such as "1,000 more readers", %2$s and %4$s numbers of days such as "3 days". "Early signal" is the name of a confidence label; translate it as that label is translated.
			__(
				'About %1$s, or about %2$s at the current pace, to reach an Early signal, and about %3$s, or about %4$s, to reach a reliable result.',
				'newspack-plugin'
			),
			moreCount( early.readers, unit ),
			dayCount( early.days ),
			moreCount( reliable.readers, unit ),
			dayCount( reliableDays )
		);
	}
	return sprintf(
		// Translators: %1$s is a number of readers or views such as "2,900 more readers", %2$s a number of days such as "9 days".
		__( 'About %1$s, or about %2$s at the current pace, to reach a reliable result.', 'newspack-plugin' ),
		moreCount( reliable.readers, unit ),
		dayCount( reliableDays )
	);
};

/**
 * What a card's Result section says: a one-line verdict, an optional detail
 * and the bars. Only a Reliable result past the young-test age names a winner,
 * so a publisher is never nudged to end a test early.
 *
 * @param {Object}  test   The test.
 * @param {string}  status From getTestStatus().
 * @param {?Object} stats  Its stats, or null when they are not loaded or not available.
 * @param {Object}  copy   The list route's `labels` and `thresholds`.
 * @return {?{ answer: string, detail: ?string, bars: ?Object }} Null when the card shows a notice or nothing yet.
 */
export const getVerdict = ( test: ABTest, status: string, stats: ABTestStats | null | undefined, copy: ABTestCopy = {} ): ABTestVerdict | null => {
	const letters = Object.keys( test.variants || {} ).sort();
	if ( status === 'draft' ) {
		const unpublished = letters.filter( letter => test.variants[ letter ]?.status !== 'publish' ).map( letter => letter.toUpperCase() );
		return {
			answer: __( 'Not started.', 'newspack-plugin' ),
			detail: sprintf(
				// Translators: %s is a version letter or a list of them, such as "B" or "B and C".
				_n( 'Publish version %s to start the test.', 'Publish versions %s to start the test.', unpublished.length, 'newspack-plugin' ),
				formatList( unpublished )
			),
			bars: null,
		};
	}
	if ( status !== 'running' && status !== 'ended' ) {
		return null;
	}

	const usable = stats && stats.source?.state !== 'unavailable' ? stats : null;
	const counted = letters.filter(
		letter => ( usable?.variants?.[ letter ]?.readers ?? 0 ) > 0 && null !== ( usable?.variants?.[ letter ]?.rate ?? null )
	);
	const rates: Record< string, number > = Object.fromEntries(
		counted.map( letter => [ letter, Number( usable?.variants?.[ letter ]?.rate ) ] as [ string, number ] )
	);

	if ( status === 'ended' ) {
		const kept = String( test.kept || '' ).toLowerCase();
		const answer = sprintf(
			// Translators: %1$s is the date the test ended, %2$s the letter of the version kept, such as "B".
			__( 'Ended %1$s. Kept %2$s.', 'newspack-plugin' ),
			formatDay( test.ended_at ),
			kept.toUpperCase()
		);
		const other = counted.includes( kept ) ? getCounterpart( kept, counted, rates ) : null;
		if ( ! other ) {
			return { answer, detail: null, bars: null };
		}
		const endedBars = getBars( letters, rates );
		return {
			answer,
			detail: sprintf(
				// Translators: %1$s is the kept version's letter, %2$s its conversion rate, %3$s the other rate, %4$s the other version's letter.
				__( '%1$s converted %2$s of readers, against %3$s for %4$s.', 'newspack-plugin' ),
				kept.toUpperCase(),
				formatRate( rates[ kept ] ),
				formatRate( rates[ other ] ),
				other.toUpperCase()
			),
			// Faint bars mean "no data yet", which an ended test never is.
			bars: endedBars.placeholder ? null : endedBars,
		};
	}

	if ( ! usable ) {
		return null;
	}
	if ( counted.length < 2 ) {
		return {
			answer: __( 'Too early to tell.', 'newspack-plugin' ),
			detail: __( 'The test started today, so there are no results yet.', 'newspack-plugin' ),
			bars: { placeholder: true, rows: letters.map( letter => ( { letter, width: 100 } ) ) },
		};
	}

	const bars = getBars( letters, rates );
	const winner = getReliableWinner( test, usable );
	if ( winner && counted.includes( winner ) ) {
		// Two or more counted versions guarantee a counterpart here.
		const other = getCounterpart( winner, counted, rates )!;
		if ( usable.flags?.young_test === false && winner === 'a' ) {
			// A reliable result for A is the challengers falling short, not a
			// new version to switch to, so it isn't called a win.
			const challengers = counted.filter( letter => letter !== 'a' );
			return {
				answer:
					challengers.length === 1
						? sprintf(
								// Translators: %1$s is the challenger's letter, %2$s its conversion rate, %3$s A's rate.
								__( "%1$s didn't beat A. %1$s converted %2$s of readers, against %3$s for A.", 'newspack-plugin' ),
								other.toUpperCase(),
								formatRate( rates[ other ] ),
								formatRate( rates.a )
						  )
						: sprintf(
								// Translators: %1$s is the best challenger's letter, %2$s its conversion rate, %3$s A's rate.
								__( 'No version beat A. The closest, %1$s, converted %2$s of readers, against %3$s for A.', 'newspack-plugin' ),
								other.toUpperCase(),
								formatRate( rates[ other ] ),
								formatRate( rates.a )
						  ),
				detail: null,
				bars,
			};
		}
		if ( usable.flags?.young_test === false ) {
			return {
				answer: sprintf(
					// Translators: %1$s is the winning version's letter, %2$s its conversion rate, %3$s the other rate, %4$s the other version's letter.
					__( '%1$s wins. %2$s of readers who saw %1$s converted, against %3$s for %4$s.', 'newspack-plugin' ),
					winner.toUpperCase(),
					formatRate( rates[ winner ] ),
					formatRate( rates[ other ] ),
					other.toUpperCase()
				),
				detail: null,
				bars,
			};
		}
		const days = Math.max( 0, Number( usable.flags?.days_running ) || 0 );
		return {
			answer: sprintf(
				// Translators: %1$s is the leading version's letter, %2$s its conversion rate, %3$s the other version's rate.
				__( '%1$s is ahead, %2$s against %3$s.', 'newspack-plugin' ),
				winner.toUpperCase(),
				formatRate( rates[ winner ] ),
				formatRate( rates[ other ] )
			),
			detail: sprintf(
				// Translators: %d is the number of days the test has run.
				_n(
					'The result looks reliable, but the test is %d day old. Let it run a full two weeks before ending it.',
					'The result looks reliable, but the test is %d days old. Let it run a full two weeks before ending it.',
					days,
					'newspack-plugin'
				),
				days
			),
			bars,
		};
	}

	const leader = counted.reduce( ( top, letter ) => ( rates[ letter ] > rates[ top ] ? letter : top ) );
	// Two or more counted versions guarantee a counterpart here.
	const other = getCounterpart( leader, counted, rates )!;
	const comparison = getPairComparison( leader, other, usable.comparisons );
	// Rates that read as even name no leader, so nothing is said to be ahead.
	const even = rates[ leader ] === rates[ other ];
	const detail = [
		! even && getEarlySignalText( { leader, other, comparison }, copy ),
		( ! even && getEstimateText( comparison?.estimate, usable.source?.unit ) ) ||
			( usable.source?.unit === 'events'
				? __( 'More views are needed.', 'newspack-plugin' )
				: __( 'More readers are needed.', 'newspack-plugin' ) ),
		usable.flags?.high_anonymous ? __( 'Some readers may have seen both versions on different devices.', 'newspack-plugin' ) : null,
	]
		.filter( Boolean )
		.join( ' ' );
	if ( even ) {
		const [ first, second ] = [ leader, other ].sort();
		return {
			answer: sprintf(
				// Translators: %1$s and %2$s are version letters, %3$s their shared conversion rate.
				__( 'No winner yet. %1$s and %2$s are even, at %3$s.', 'newspack-plugin' ),
				first.toUpperCase(),
				second.toUpperCase(),
				formatRate( rates[ leader ] )
			),
			detail,
			bars,
		};
	}
	return {
		answer: sprintf(
			// Translators: %1$s is the leading version's letter, %2$s its conversion rate, %3$s the other version's rate.
			__( 'No winner yet. %1$s is ahead, %2$s against %3$s.', 'newspack-plugin' ),
			leader.toUpperCase(),
			formatRate( rates[ leader ] ),
			formatRate( rates[ other ] )
		),
		detail,
		bars,
	};
};

/**
 * @param {string} iso An ISO 8601 date.
 * @return {string} The date in the site's format, without a time.
 */
export const formatDay = ( iso?: string ): string => dateI18n( getSettings().formats.date, iso );
