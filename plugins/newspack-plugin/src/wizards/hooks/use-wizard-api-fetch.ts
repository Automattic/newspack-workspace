/**
 * Custom hook for making API fetch requests using the wizard API.
 */

/**
 * WordPress dependencies
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { decodeEntities } from '@wordpress/html-entities';
import { useState, useCallback, useEffect, useRef } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { WIZARD_STORE_NAMESPACE } from '../../../packages/components/src/wizard/store';
import { WizardApiError } from '../errors';

/**
 * Remove query arguments from a path. Similar to `removeQueryArgs` in `@wordpress/url`, but this function
 * removes all query arguments from a string and returns it.
 *
 * @param str String to remove query arguments from.
 * @return The string without query arguments.
 */
function removeQueryArgs( str: string ) {
	return str.split( '?' ).at( 0 ) ?? str;
}

/**
 * Holds in-progress promises for each fetch request.
 */
let promiseCache: Record< string, Promise< unknown > > = {};

/**
 * The message a REST endpoint wrote for a rejected parameter.
 *
 * When a `sanitize_callback` or `validate_callback` returns an error, WP keeps only its
 * message, filed under `data.params[ <param name> ]`, and sends the generic
 * `Invalid parameter(s): <param name>` as the top-level message. That generic string is
 * what the wizard would otherwise show, naming neither what was wrong nor how to fix it.
 *
 * Only `rest_invalid_param` fills `data.params` that way. `rest_missing_callback_param`
 * fills it with a numerically-indexed list of parameter *names*, so reading that as
 * messages would turn "Missing parameter(s): gate" into a bare "gate".
 *
 * @param error The error response from the API.
 * @return      The per-parameter messages, or an empty string when there are none.
 */
const getInvalidParamMessage = ( error: WpFetchError ): string => {
	const params = error.data?.params;
	if ( 'rest_invalid_param' !== error.code || ! params || typeof params !== 'object' ) {
		return '';
	}
	return Object.values( params )
		.filter( message => typeof message === 'string' && message )
		.join( ' ' );
};

/**
 * Parses the API error response into a WizardApiError object.
 *
 * @param error The error response from the API.
 * @return      Parsed error object or null if no error.
 */
function parseApiError( error: WpFetchError ): WizardApiError;
function parseApiError( error: WpFetchError | string ): WizardApiError | null;
function parseApiError( error: WpFetchError | string ): WizardApiError | null {
	const newError = {
		message: 'An unknown API error occurred.',
		statusCode: 500,
		errorCode: 'api_unknown_error',
		details: '',
	};

	if ( ! error ) {
		return null;
	} else if ( typeof error === 'string' ) {
		newError.message = error;
	} else if ( error instanceof Error || 'message' in error ) {
		newError.message = getInvalidParamMessage( error ) || error.message || newError.message;
		newError.statusCode = error.data?.status ?? newError.statusCode;
		newError.errorCode = error.code ?? newError.errorCode;
		newError.details = '';
	}

	return new WizardApiError( newError.message, newError.statusCode, newError.errorCode, newError.details );
}

/**
 * Calls an optional fetch callback when the caller supplied one.
 *
 * @param callback The callback, if any.
 * @param args     Arguments for the callback.
 */
function runCallback< A extends unknown[] >( callback: ( ( ...args: A ) => void ) | undefined, ...args: A ) {
	if ( callback && typeof callback === 'function' ) {
		callback( ...args );
	}
}

/**
 * Custom hook to perform API fetch requests using the wizard API.
 *
 * @param slug Unique identifier for the wizard data.
 * @return     Object containing fetch function, error handlers and state.
 */
export function useWizardApiFetch( slug: string ) {
	const [ isFetching, setIsFetching ] = useState( false );
	const { wizardApiFetch, updateWizardSettings } = useDispatch( WIZARD_STORE_NAMESPACE );
	const wizardData: WizardData = useSelect(
		( select: ( namespace: string ) => WizardSelector ) => select( WIZARD_STORE_NAMESPACE ).getWizardData( slug ),
		[ slug ]
	);
	const [ error, setError ] = useState< WizardApiError | null >( null );

	const requests = useRef< string[] >( [] );

	// Errors live in local component state only, never in the wizard store. Two
	// effects used to sync `error` to and from the store; because the store
	// deep-clones on every write (breaking reference equality), that store->local
	// / local->store pair raced into a flickering render loop on any fetch failure
	// (NPPM-2733). The effect below only clears the local error when the slug
	// changes, so an error from a previous slug can't leak into a new one. It is
	// loop-free: it touches local state, never the store.
	useEffect( () => {
		setError( null );
	}, [ slug ] );

	function resetError() {
		setError( null );
	}

	/**
	 * Updates the wizard data at the specified path.
	 *
	 * @param cacheKeyPath The cacheKeyPath to update in the wizard data.
	 * @return     Function to update the wizard data.
	 */
	function updateWizardData( cacheKeyPath: string | null ) {
		/**
		 * Updates the wizard data prop at the specified path.
		 *
		 * @param prop                 The property to update in the wizard path data. i.e. 'GET'
		 * @param value                The value to set for the property.
		 * @param cacheKeyPathOverride The path to update in the wizard data.
		 */
		return ( prop: string | string[], value: unknown, cacheKeyPathOverride = cacheKeyPath ) => {
			// Remove query parameters from the cacheKeyPath

			const normalizedPath = cacheKeyPathOverride ? removeQueryArgs( cacheKeyPathOverride ) : cacheKeyPathOverride;

			updateWizardSettings( {
				slug,
				path: [ normalizedPath, ...( Array.isArray( prop ) ? prop : [ prop ] ) ].filter( str => typeof str === 'string' ),
				value,
			} );
		};
	}

	/**
	 * Makes an API fetch request using the wizard API.
	 *
	 * @template T
	 * @param    opts             The options for the API fetch request.
	 * @param    [fetchCallbacks] Optional callback functions for different stages of the fetch request.
	 * @return                    The result of the API fetch request.
	 */
	const apiFetch = useCallback(
		async < T = unknown >( opts: ApiFetchOptions, fetchCallbacks?: ApiFetchCallbacks< T > | null ): Promise< T > => {
			const callbacks = fetchCallbacks ?? {};
			const updateSettings = updateWizardData( opts.path );
			const { path, method = 'GET' } = opts;
			const cacheKeyPath = removeQueryArgs( path ?? '' );
			const { isCached = method === 'GET', updateCacheKey = null, updateCacheMethods = [], ...options } = opts;

			const { [ cacheKeyPath ]: { [ method ]: cachedMethod = null } = {} }: WizardData = wizardData;

			function thenCallback( response: T ) {
				if ( isCached ) {
					updateSettings( method, response );
				}

				if ( updateCacheKey && updateCacheKey.constructor === Object ) {
					// Derive the key and method from the updateCacheKey object.
					const [ updateCacheKeyKey, updateCacheKeyMethod ]: [ keyof WizardData, ApiMethods ] = Object.entries( updateCacheKey )[ 0 ];

					const cachedValue = wizardData[ updateCacheKeyKey ][ updateCacheKeyMethod ];

					let newCache;

					if ( cachedValue && cachedValue.constructor === Object ) {
						newCache = {
							...cachedValue,
							...response,
						};
					} else {
						newCache = response;
					}

					updateSettings( Object.entries( updateCacheKey )[ 0 ], newCache, null );
				}

				for ( const replaceMethod of updateCacheMethods ) {
					updateSettings( replaceMethod, response );
				}
				runCallback( callbacks.onSuccess, response );
				return response;
			}

			function catchCallback( err: WpFetchError ): never {
				const newError = parseApiError( err );
				setError( newError );
				runCallback( callbacks.onError, newError );
				throw newError;
			}

			function finallyCallback() {
				// eslint-disable-next-line @typescript-eslint/no-unused-vars
				const { [ cacheKeyPath ]: _removed, ...newData } = promiseCache;
				promiseCache = newData;
				requests.current = requests.current.filter( request => request !== cacheKeyPath );
				setIsFetching( requests.current.length > 0 );
				runCallback( callbacks.onFinally );
			}

			// If the promise is already in progress, return it before making a new request.
			// The wizard store and in-flight requests are untyped: the caller's `T` names the
			// response shape for this path.
			const inProgress = promiseCache[ cacheKeyPath ] as Promise< T > | undefined;
			if ( inProgress ) {
				setIsFetching( true );
				return inProgress.then( thenCallback ).catch( catchCallback ).finally( finallyCallback );
			}

			// Cache exists and is not empty, return it.
			if ( isCached && cachedMethod ) {
				const cachedResponse = cachedMethod as T;
				runCallback( callbacks.onSuccess, cachedResponse );
				return cachedResponse;
			}

			setIsFetching( true );
			runCallback( callbacks.onStart );
			requests.current.push( cacheKeyPath );

			const request: Promise< T > = wizardApiFetch( {
				isQuietFetch: true,
				isLocalError: true,
				...options,
			} )
				.then( thenCallback )
				.catch( catchCallback )
				.finally( finallyCallback );
			promiseCache[ cacheKeyPath ] = request;

			// Return the request itself, so a `.catch()` at the call site sees
			// the rejection `catchCallback` re-throws.
			return request;
		},
		[ wizardApiFetch, wizardData, updateWizardSettings, isFetching, slug ]
	);

	return {
		wizardApiFetch: apiFetch,
		isFetching,
		errorMessage: error ? decodeEntities( error.message ) : null,
		error,
		cache( cacheKey: string ) {
			return {
				get( method: ApiMethods = 'GET' ) {
					return wizardData[ cacheKey ][ method ];
				},
				set( value: unknown, method: ApiMethods = 'GET' ) {
					updateWizardSettings( {
						slug,
						path: [ cacheKey, method ],
						value,
					} );
				},
			};
		},
		setError( value: string | WizardErrorType | null | { message: string } ) {
			if ( value === null ) {
				resetError();
			} else {
				setError( parseApiError( value as WpFetchError ) );
			}
		},
		resetError,
	};
}
