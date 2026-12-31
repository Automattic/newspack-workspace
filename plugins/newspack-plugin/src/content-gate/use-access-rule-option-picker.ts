/**
 * Hooks over `access-rule-option-sources`, shared by the Audience wizard's gate editor and
 * the block editor's visibility panel: one names the values rules already store, the other
 * drives a picker that searches as the publisher types.
 */

/**
 * WordPress dependencies.
 */
import { __ } from '@wordpress/i18n';
import { useDebounce } from '@wordpress/compose';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';

/**
 * Internal dependencies.
 */
import {
	type AccessRuleOption,
	type TokenItem,
	MAX_OPTION_SUGGESTIONS,
	getAccessRuleOptionSuggestions,
	getAccessRuleOptionTokens,
	getAccessRuleTokenFieldMessages,
	getAccessRuleOptionsStillSearchingMessage,
	getMissingOptionLabel,
	hasSelectableAccessRuleOptions,
	isAccessRuleOptionInput,
	resolveAccessRuleOptionTokens,
} from './access-rule-options';
import {
	type AccessRuleOptionSearch,
	OPTIONS_PER_PAGE,
	getNamedAccessRuleOption,
	nameAccessRuleValues,
	onAccessRuleOptionsInvalidated,
	searchAccessRuleOptions,
} from './access-rule-option-sources';

type OptionValue = string | number;

const NO_OPTIONS: AccessRuleOption[] = [];

/**
 * How long the picker waits after a keystroke before asking the server, in milliseconds.
 */
const SEARCH_DELAY = 250;

/**
 * Names the values that rules with fetched options store.
 *
 * `options` holds, per rule, an option for every stored value that has a name. A value
 * still being asked about gets a stand-in, so it never reads as "not listed" before the
 * server has said so: that wording invites a publisher to remove a value that may still
 * be granting access. A value the server could not name gets no
 * option, and that absence is what reads as "not listed".
 *
 * `named` holds only the rules whose every value has an answer. A verdict drawn from a
 * value's absence — an institution that no longer exists grants nobody — needs those.
 *
 * `failed` lists the rules a request failed for. Their unanswered values keep a stand-in.
 *
 * @param valuesBySlug The stored values of each rule to name, keyed by rule slug.
 */
export function useNamedAccessRuleValues( valuesBySlug: Record< string, readonly OptionValue[] > ): {
	options: Record< string, AccessRuleOption[] >;
	named: Record< string, AccessRuleOption[] >;
	failed: string[];
} {
	// Serialised so the effect's dependency is a value, not a fresh object each render.
	const request = JSON.stringify(
		Object.entries( valuesBySlug )
			.map( ( [ slug, values ] ) => [ slug, [ ...new Set( values.map( String ) ) ].sort() ] as const )
			.sort( ( [ a ], [ b ] ) => a.localeCompare( b ) )
	);
	// Bumped when an answer arrives, since the answers live outside React.
	const [ answers, setAnswers ] = useState( 0 );
	const [ invalidations, setInvalidations ] = useState( 0 );
	const [ failed, setFailed ] = useState< string[] >( [] );

	useEffect( () => onAccessRuleOptionsInvalidated( () => setInvalidations( count => count + 1 ) ), [] );

	useEffect( () => {
		let cancelled = false;
		setFailed( current => ( current.length ? [] : current ) );
		( JSON.parse( request ) as [ string, string[] ][] ).forEach( ( [ slug, values ] ) => {
			if ( ! values.length ) {
				return;
			}
			nameAccessRuleValues( slug, values ).then(
				() => ! cancelled && setAnswers( count => count + 1 ),
				() => ! cancelled && setFailed( current => ( current.includes( slug ) ? current : [ ...current, slug ] ) )
			);
		} );
		return () => {
			cancelled = true;
		};
	}, [ request, invalidations ] );

	return useMemo( () => {
		// A stand-in carries the value as the rule stores it, so an edit made while names
		// load writes back the same IDs, of the same type.
		const stored = new Map(
			Object.entries( valuesBySlug ).flatMap( ( [ slug, values ] ) => values.map( value => [ `${ slug }:${ value }`, value ] as const ) )
		);
		const options: Record< string, AccessRuleOption[] > = {};
		const named: Record< string, AccessRuleOption[] > = {};
		( JSON.parse( request ) as [ string, string[] ][] ).forEach( ( [ slug, values ] ) => {
			let isAnswered = true;
			options[ slug ] = values.flatMap( value => {
				const option = getNamedAccessRuleOption( slug, value );
				if ( undefined === option ) {
					isAnswered = false;
					return [
						{
							value: stored.get( `${ slug }:${ value }` ) ?? value,
							label: failed.includes( slug ) ? __( '(name not loaded)', 'newspack-plugin' ) : __( 'Loading…', 'newspack-plugin' ),
						},
					];
				}
				return option ? [ option ] : [];
			} );
			if ( isAnswered ) {
				named[ slug ] = options[ slug ];
			}
		} );
		return { options, named, failed };
		// `answers` and `invalidations` stand for the fetched answers, which React cannot see,
		// and `request` for the values.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ request, answers, invalidations, failed ] );
}

/**
 * Drives one rule's option picker.
 *
 * For a rule with fetched options the picker holds only what it needs: the names of the
 * values already stored, and one page of suggestions for each thing the publisher has
 * typed. A rule whose options were localised with the page is filtered in the browser.
 *
 * The suggestions are matched on the server against names, and `FormTokenField` then
 * filters what it is given by the text typed, against labels. So the field is offered
 * every answer received so far, the current search's first: an option keeps showing while
 * the publisher types on through the part of its label the server does not match, and
 * while the next answer is on its way.
 *
 * @param config              The picker.
 * @param config.slug         The rule slug.
 * @param config.value        The stored values.
 * @param config.onChange     Receives the new values.
 * @param config.isRemote     Whether the rule's options are fetched (`has_remote_options`).
 * @param config.localOptions The options localised with the page, for a rule that is not.
 *
 * @return `options` to name the stored values and judge them with; `fieldProps` to spread
 *         onto the token field; `hasOptions`, whether the picker has anything to offer;
 *         `hasMore`, whether there are more options than the ones shown, and `isSearch`,
 *         whether those are the answer to something typed; `isSearching`, whether what was
 *         typed has no answer yet; `didFail`, whether a request failed and none has
 *         answered since, and `didAnswer`, whether the current search has an answer.
 */
export function useAccessRuleOptionPicker( {
	slug,
	value,
	onChange,
	isRemote,
	localOptions,
}: {
	slug: string;
	value: readonly OptionValue[];
	onChange: ( value: OptionValue[] ) => void;
	isRemote: boolean;
	localOptions?: AccessRuleOption[];
} ) {
	const { options: namedOptions, failed } = useNamedAccessRuleValues( isRemote ? { [ slug ]: value } : {} );
	// What the field holds, and what has been asked of the server: the second trails the first.
	const [ input, setInput ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ results, setResults ] = useState< Record< string, AccessRuleOptionSearch > >( {} );
	// The search whose request failed, until a search next answers.
	const [ failedSearch, setFailedSearch ] = useState< string | null >( null );
	const [ invalidations, setInvalidations ] = useState( 0 );
	const debouncedSetSearch = useDebounce( setSearch, SEARCH_DELAY );
	// The field empties its input when a token is added and when it loses focus, without
	// reporting it, so the search is emptied with it.
	const resetSearch = useCallback( () => {
		debouncedSetSearch.cancel();
		setInput( '' );
		setSearch( '' );
	}, [ debouncedSetSearch ] );

	useEffect(
		() =>
			onAccessRuleOptionsInvalidated( () => {
				setResults( {} );
				setInvalidations( count => count + 1 );
			} ),
		[]
	);

	useEffect( () => {
		if ( ! isRemote ) {
			return;
		}
		let cancelled = false;
		searchAccessRuleOptions( slug, search ).then(
			result => {
				if ( ! cancelled ) {
					setFailedSearch( null );
					setResults( current => ( { ...current, [ search ]: result } ) );
				}
			},
			() => ! cancelled && setFailedSearch( search )
		);
		return () => {
			cancelled = true;
		};
	}, [ isRemote, slug, search, invalidations ] );

	const current = results[ search ];
	const local = localOptions ?? NO_OPTIONS;
	const options = isRemote ? namedOptions[ slug ] ?? NO_OPTIONS : local;
	const offered = useMemo( () => {
		if ( ! isRemote ) {
			return local;
		}
		const seen = new Set< string >();
		return [ ...( current?.options ?? [] ), ...Object.values( results ).flatMap( result => result.options ) ].filter( option => {
			const key = String( option.value );
			return ! seen.has( key ) && Boolean( seen.add( key ) );
		} );
	}, [ isRemote, local, current, results ] );
	// Every option a token may stand for: the stored values' and the ones on offer.
	const candidates = isRemote
		? [ ...options, ...offered.filter( option => ! options.some( named => String( named.value ) === String( option.value ) ) ) ]
		: local;
	// A rule with fetched options has nothing to offer only once the server has said so.
	const everything = results[ '' ];
	const hasOptions = isRemote ? ! everything || everything.options.length > 0 : hasSelectableAccessRuleOptions( local );
	const isSearching = isRemote && '' !== input && ( input !== search || ( ! current && failedSearch !== search ) );
	const messages = getAccessRuleTokenFieldMessages( slug );

	return {
		options,
		hasOptions,
		hasMore: isRemote && Boolean( current?.hasMore ),
		isSearch: '' !== search,
		isSearching,
		didFail: isRemote && ( null !== failedSearch || failed.includes( slug ) ),
		didAnswer: Boolean( current ),
		fieldProps: {
			value: getAccessRuleOptionTokens( options, value, getMissingOptionLabel( slug ) ),
			suggestions: getAccessRuleOptionSuggestions( offered ),
			maxSuggestions: isRemote ? OPTIONS_PER_PAGE : MAX_OPTION_SUGGESTIONS,
			onChange: ( tokens: ( string | TokenItem )[] ) => {
				onChange( resolveAccessRuleOptionTokens( tokens, candidates, { slug, stored: value } ) );
				// A removal leaves the text typed in the field, and its search with it.
				if ( isRemote && tokens.length > value.length ) {
					resetSearch();
				}
			},
			onInputChange: isRemote
				? ( typed: string ) => {
						setInput( typed.trim() );
						debouncedSetSearch( typed.trim() );
				  }
				: undefined,
			onFocus: isRemote ? resetSearch : undefined,
			// A name typed and committed before its search has answered is refused like any
			// unknown input, so the refusal says the search is still running.
			messages: isSearching ? { ...messages, __experimentalInvalid: getAccessRuleOptionsStillSearchingMessage() } : messages,
			// FormTokenField accepts free-typed tokens by default, and one that names no
			// option would map to nothing and silently vanish on the next render. Reject
			// it at entry instead.
			__experimentalValidateInput: ( typed: string ) => isAccessRuleOptionInput( typed, candidates, slug ),
			__experimentalAutoSelectFirstMatch: true,
			__experimentalExpandOnFocus: true,
		},
	};
}
