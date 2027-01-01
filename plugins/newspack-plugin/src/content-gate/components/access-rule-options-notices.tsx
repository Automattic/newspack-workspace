/**
 * The lines under an access-rule option picker, shared by the Audience wizard's gate
 * editor and the block editor's visibility panel: that a request failed, that stored
 * values are not listed, what a stored option cautions about, that a search is running,
 * and that there are more options than the ones shown.
 *
 * Core's `FormTokenField` takes no second description, so a line about what the field
 * now holds or was just asked for is spoken: a failed request, a list cut short, an
 * option that carries a caution. The line that says the list on focus is cut short
 * describes the rule and stays silent.
 *
 * The field speaks its own count of suggestions half a second after they change, and
 * `speak()` empties the live regions before each write, so the line about a list cut
 * short waits for that count to be said. The field also says "No results." when nothing
 * already fetched matches, which a slow search can let through before its answer.
 */

/**
 * WordPress dependencies.
 */
import { speak } from '@wordpress/a11y';
import { useEffect } from '@wordpress/element';

/**
 * Internal dependencies.
 */
import {
	getAccessRuleOptionsFetchFailedNotice,
	getAccessRuleOptionsSearchingNotice,
	getMoreAccessRuleOptionsNotice,
	type AccessRuleOption,
} from '../access-rule-options';
import UnlistedValuesNotice from './unlisted-values-notice';

/**
 * Rules whose failure has been spoken and still stands. Module scope, because the block
 * inspector remounts on every block selection and asks again each time, so during an
 * outage it would repeat the line on every selection. A rule leaves the set when one of
 * its searches next answers.
 */
const failuresSpokenFor = new Set< string >();

/**
 * How long a line waits before it is spoken, in milliseconds: past "Item added." and the
 * delay `FormTokenField` announces its suggestion count with.
 */
const SPEAK_DELAY = 1000;

/**
 * Option cautions that have been spoken, in module scope for the same reason as the
 * failures, and those waiting to be. One queue serves every picker, because a second
 * `speak()` at the same moment would erase the first.
 */
const optionNoticesSpoken = new Set< string >();
const optionNoticesQueued = new Set< string >();
let optionNoticesTimeout: ReturnType< typeof setTimeout >;

function queueOptionNotices( notices: string[] ) {
	notices.filter( notice => ! optionNoticesSpoken.has( notice ) ).forEach( notice => optionNoticesQueued.add( notice ) );
	clearTimeout( optionNoticesTimeout );
	optionNoticesTimeout = setTimeout( () => {
		if ( optionNoticesQueued.size ) {
			speak( [ ...optionNoticesQueued ].join( ' ' ), 'polite' );
		}
		optionNoticesQueued.forEach( notice => optionNoticesSpoken.add( notice ) );
		optionNoticesQueued.clear();
	}, SPEAK_DELAY );
	return () => notices.forEach( notice => optionNoticesQueued.delete( notice ) );
}

export default function AccessRuleOptionsNotices( {
	slug,
	picker,
	value,
}: {
	slug: string;
	picker: { options: AccessRuleOption[]; hasMore: boolean; isSearch: boolean; isSearching: boolean; didFail: boolean; didAnswer: boolean };
	value: unknown;
} ) {
	const { didFail, didAnswer, isSearching } = picker;
	const held = new Set( Array.isArray( value ) ? value.map( String ) : [] );
	// Several options can carry the same caution, which is worth saying once.
	const optionNotices = [
		...new Set( picker.options.flatMap( option => ( option.notice && held.has( String( option.value ) ) ? [ option.notice ] : [] ) ) ),
	];
	const hasMoreMatches = picker.hasMore && picker.isSearch && ! isSearching;

	useEffect( () => {
		if ( ! didFail ) {
			if ( didAnswer ) {
				failuresSpokenFor.delete( slug );
			}
		} else if ( ! failuresSpokenFor.has( slug ) ) {
			failuresSpokenFor.add( slug );
			speak( getAccessRuleOptionsFetchFailedNotice(), 'polite' );
		}
	}, [ didFail, didAnswer, slug ] );

	useEffect( () => {
		if ( ! hasMoreMatches ) {
			return;
		}
		const timeout = setTimeout( () => speak( getMoreAccessRuleOptionsNotice( true ), 'polite' ), SPEAK_DELAY );
		return () => clearTimeout( timeout );
	}, [ hasMoreMatches ] );

	const optionNoticesText = optionNotices.join( ' ' );
	useEffect(
		() => ( optionNoticesText ? queueOptionNotices( optionNotices ) : undefined ),
		// eslint-disable-next-line react-hooks/exhaustive-deps -- The array is new on every render; its text is not.
		[ optionNoticesText ]
	);

	return (
		<>
			{ didFail && (
				<p role="note" className="newspack-access-rule-values-notice">
					{ getAccessRuleOptionsFetchFailedNotice() }
				</p>
			) }
			<UnlistedValuesNotice slug={ slug } options={ picker.options } value={ value } />
			{ optionNotices.map( notice => (
				<p key={ notice } role="note" className="newspack-access-rule-values-notice">
					{ notice }
				</p>
			) ) }
			{ isSearching && <p className="newspack-access-rule-values-notice">{ getAccessRuleOptionsSearchingNotice() }</p> }
			{ picker.hasMore && ! isSearching && (
				<p role="note" className="newspack-access-rule-values-notice">
					{ getMoreAccessRuleOptionsNotice( picker.isSearch ) }
				</p>
			) }
		</>
	);
}
