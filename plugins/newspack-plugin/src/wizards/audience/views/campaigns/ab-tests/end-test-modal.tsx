/**
 * WordPress dependencies
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Notice, RadioControl } from '@wordpress/components';
import { Stack } from '@wordpress/ui';
import { useEffect, useRef, useState } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import Modal from '../../../../../../packages/components/src/modal';
import { REST_BASE, canEndTest, formatRate, getEarlySignalText, getLeadingPair, getRecommendation } from './utils';

/**
 * What an option says about its version: the prompt's title, then its rate,
 * once. The recommended option also says why it is recommended.
 *
 * @param {Object}  props
 * @param {string}  props.letter         Version letter.
 * @param {Object}  props.test           The test.
 * @param {?Object} props.stats          Its stats, or null.
 * @param {Object}  props.recommendation From getRecommendation().
 * @param {?string} props.earlySignal    The Early signal sentence, on the leading version only.
 * @return {string} Description.
 */
const describeOption = ( {
	letter,
	test,
	stats,
	recommendation,
	earlySignal,
}: {
	letter: string;
	test: ABTest;
	stats: ABTestStats | null | undefined;
	recommendation: ABTestRecommendation;
	earlySignal: string | null;
} ): string => {
	const title = decodeEntities( test.variants[ letter ]?.title ) || __( '(no title)', 'newspack-plugin' );
	const row = stats?.source?.state !== 'unavailable' ? stats?.variants?.[ letter ] : null;
	const rate = row && row.rate !== null && row.rate !== undefined ? formatRate( row.rate ) : null;
	const parts = [];
	if ( recommendation.letter === letter && recommendation.winner && letter === 'a' ) {
		// A reliable result for A is the challengers falling short, so A is
		// the original kept, not a winner.
		const others = Object.keys( test.variants ).filter( other => other !== 'a' && stats?.variants?.[ other ] );
		const other = others.reduce(
			// `as number`: keep JS's coercion of a missing rate, so the pick is unchanged.
			( top, l ) => ( ( stats?.variants?.[ l ]?.rate as number ) > ( stats?.variants?.[ top ]?.rate as number ) ? l : top ),
			others[ 0 ]
		);
		parts.push(
			others.length === 1
				? sprintf(
						// Translators: %1$s is the challenger's letter, %2$s A's conversion rate, %3$s the challenger's rate.
						__(
							"%1$s didn't beat A: %2$s converted, against %3$s for %1$s. Keeping the original is the safer choice.",
							'newspack-plugin'
						),
						other.toUpperCase(),
						rate ?? '',
						formatRate( stats?.variants?.[ other ]?.rate )
				  )
				: sprintf(
						// Translators: %1$s is A's conversion rate, %2$s the closest version's rate, %3$s its letter.
						__(
							'No version beat A: %1$s converted, against %2$s for %3$s, the closest. Keeping the original is the safer choice.',
							'newspack-plugin'
						),
						rate ?? '',
						formatRate( stats?.variants?.[ other ]?.rate ),
						other.toUpperCase()
				  )
		);
	} else if ( recommendation.letter === letter && recommendation.winner ) {
		// A winning challenger is set against A.
		const other = 'a';
		parts.push(
			sprintf(
				// Translators: %1$s is a conversion rate such as "2.69%", %2$s another, %3$s a version letter such as "A".
				__( 'The reliable winner: %1$s converted, against %2$s for %3$s.', 'newspack-plugin' ),
				rate ?? '',
				formatRate( stats?.variants?.[ other ]?.rate ),
				other.toUpperCase()
			)
		);
	} else {
		if ( rate ) {
			parts.push(
				sprintf(
					// Translators: %s is a conversion rate such as "1.90%".
					__( '%s converted.', 'newspack-plugin' ),
					rate
				)
			);
		}
		// Only over results: with none, there's no winner to say is missing.
		if ( recommendation.letter === letter && rate ) {
			parts.push( __( "There's no reliable winner yet, so keeping the original is the safer choice.", 'newspack-plugin' ) );
		}
		if ( earlySignal ) {
			parts.push( earlySignal );
		}
	}
	if ( parts.length === 0 ) {
		return title;
	}
	// A title is a name, not a sentence; end it so the sentences after it read on.
	return `${ /[.!?…]$/.test( title ) ? title : `${ title }.` } ${ parts.join( ' ' ) }`;
};

/**
 * End a test: keep one version published and move the others to draft.
 *
 * @param {Object}   props
 * @param {Object}   props.test    The test.
 * @param {?Object}  props.stats   Its stats, or null while they are loading or missing.
 * @param {Function} props.onEnded Called with the ended test the route returns.
 * @param {Function} props.onClose Called on Cancel or close.
 * @param {Object}   props.copy    The list route's `labels` and `thresholds`.
 */
const EndTestModal = ( {
	test,
	stats,
	onEnded,
	onClose,
	copy = {},
}: {
	test: ABTest;
	stats: ABTestStats | null;
	onEnded: ( ended: ABTest ) => void;
	onClose: () => void;
	copy?: ABTestCopy;
} ) => {
	const recommendation = getRecommendation( test, stats );
	// Below a reliable winner, the version ahead says how sure the lead is.
	const lead = recommendation.winner ? null : getLeadingPair( test, stats );
	const earlySignal = lead ? getEarlySignalText( lead, copy, true ) : null;
	// The selection follows the recommendation, which can change as the card's
	// results arrive, until the user picks a version.
	const [ picked, setPicked ] = useState< string | null >( null );
	const letters = Object.keys( test.variants ).sort();
	// A test left with one version, such as A after B was deleted, has nothing to choose.
	// Without results the recommendation is A, which a test whose A was deleted lacks.
	const fallback = letters.includes( recommendation.letter ) ? recommendation.letter : letters[ 0 ];
	const keep = 1 === letters.length ? letters[ 0 ] : picked ?? fallback;
	const [ isBusy, setIsBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const formRef = useRef< HTMLFormElement >( null );
	const name = test.name || test.test_id;
	// Ending never publishes anything, so a test that isn't splitting readers
	// can't promise the kept version stays published.
	const isRunning = canEndTest( test );

	let intro;
	if ( isRunning ) {
		intro = sprintf(
			// Translators: %s is the test name.
			_n(
				'Choose which version of “%s” to keep. It stays published for every reader, and the other version moves to draft.',
				'Choose which version of “%s” to keep. It stays published for every reader, and the other versions move to draft.',
				letters.length - 1,
				'newspack-plugin'
			),
			name
		);
	} else if ( 1 === letters.length ) {
		intro = sprintf(
			// Translators: %1$s is a version letter such as "A", %2$s is the test name.
			__( 'Version %1$s stays as it is and leaves “%2$s”. The test moves to Ended.', 'newspack-plugin' ),
			letters[ 0 ].toUpperCase(),
			name
		);
	} else {
		intro = sprintf(
			// Translators: %s is the test name.
			_n(
				'“%s” isn’t running. Choose which version to keep. It stays as it is, and the other version moves to draft.',
				'“%s” isn’t running. Choose which version to keep. It stays as it is, and the other versions move to draft.',
				letters.length - 1,
				'newspack-plugin'
			),
			name
		);
	}

	// Start on the selected option, where the arrow keys move from, rather than
	// on whichever element the modal's own focus-on-mount settles on.
	useEffect( () => {
		formRef.current?.querySelector< HTMLInputElement >( 'input[type="radio"]:checked' )?.focus();
	}, [] );

	const end = async ( event: React.FormEvent ) => {
		event.preventDefault();
		if ( isBusy ) {
			return;
		}
		setIsBusy( true );
		setError( '' );
		try {
			const ended = await apiFetch< ABTest >( {
				path: `${ REST_BASE }/${ encodeURIComponent( test.test_id ) }/end`,
				method: 'POST',
				data: { keep },
			} );
			onEnded( ended );
		} catch ( e ) {
			setError( ( e as { message?: string } )?.message || __( 'Could not end the test. Try again.', 'newspack-plugin' ) );
			setIsBusy( false );
		}
	};

	return (
		<Modal title={ __( 'End Test', 'newspack-plugin' ) } size="medium" focusOnMount="firstContentElement" onRequestClose={ onClose }>
			<form onSubmit={ end } ref={ formRef }>
				<Stack direction="column" gap="xl">
					{ error && (
						<Notice status="error" isDismissible={ false }>
							{ error }
						</Notice>
					) }
					<p className="newspack-ab-tests__intro">{ intro }</p>
					{ letters.length > 1 && (
						<RadioControl
							label={ __( 'Version to keep', 'newspack-plugin' ) }
							selected={ keep }
							onChange={ setPicked }
							disabled={ isBusy }
							options={ letters.map( letter => ( {
								value: letter,
								label:
									recommendation.letter === letter
										? sprintf(
												// Translators: %s is a version letter such as "B".
												__( 'Keep %s (Recommended)', 'newspack-plugin' ),
												letter.toUpperCase()
										  )
										: sprintf(
												// Translators: %s is a version letter such as "A".
												__( 'Keep %s', 'newspack-plugin' ),
												letter.toUpperCase()
										  ),
								description: describeOption( {
									letter,
									test,
									stats,
									recommendation,
									earlySignal: lead?.leader === letter ? earlySignal : null,
								} ),
							} ) ) }
						/>
					) }
					<Stack justify="flex-end" align="center" gap="lg">
						<Button variant="secondary" onClick={ onClose } disabled={ isBusy } __next40pxDefaultSize>
							{ __( 'Cancel', 'newspack-plugin' ) }
						</Button>
						<Button variant="primary" type="submit" isBusy={ isBusy } disabled={ isBusy } accessibleWhenDisabled __next40pxDefaultSize>
							{ __( 'End Test', 'newspack-plugin' ) }
						</Button>
					</Stack>
				</Stack>
			</form>
		</Modal>
	);
};

export default EndTestModal;
