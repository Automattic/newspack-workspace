/**
 * Flow — move one individual subscription to another reader.
 *
 * For the rare case where the subscription is on the wrong account and both
 * accounts have history, so neither can be deleted to free an email. The admin
 * picks the reader (or arrives with one picked, from the change-email flow) and
 * confirms. The confirmation says what does not move: past orders and the saved
 * card stay on the previous account. When the picked account turns out to be
 * empty, the flow points to Change email instead, which keeps the reader's
 * orders and cards together.
 *
 * The screen offers this only on an active or on-hold individual subscription
 * that is not a gift. The server enforces the same rules.
 */

/**
 * WordPress dependencies.
 */
import { createInterpolateElement, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { useDebounce } from '@wordpress/compose';
import { ComboboxControl, Notice } from '@wordpress/components';
import { Stack } from '@wordpress/ui';

/**
 * Internal dependencies.
 */
import { Button, Modal } from '../../../../packages/components/src';
import { StepButtons } from './steps';
import type { ReaderRef } from './ChangeEmailFlow';
import type { AccountActions, ApiError, ReaderOption } from '../types';

// The shortest search the picker sends.
const MIN_SEARCH_LENGTH = 2;

/** A picker option that remembers the reader's email. */
type TargetOption = ReaderOption & { email: string };

export default function MoveSubscriptionFlow( {
	subscription,
	from,
	target: presetTarget,
	cardLabel,
	actions,
	onChangeEmailInstead,
	onClose,
	onDone,
}: {
	subscription: { id: number; plan: string };
	from: ReaderRef;
	// A reader already picked; the flow opens on the confirmation.
	target?: ReaderRef;
	// The saved card the subscription charges, e.g. "Visa ending in 4242".
	cardLabel?: string;
	actions: AccountActions;
	// Opens Change email for `from`, pre-filled with the picked reader's email.
	onChangeEmailInstead: ( email: string ) => void;
	onClose: () => void;
	onDone: ( message: string ) => void;
} ) {
	const toOption = ( reader: ReaderRef ): TargetOption => ( {
		value: String( reader.id ),
		label: reader.name && reader.name !== reader.email ? `${ reader.name } (${ reader.email })` : reader.email,
		name: reader.name || reader.email,
		email: reader.email,
	} );
	const [ chosen, setChosen ] = useState< TargetOption | null >( presetTarget ? toOption( presetTarget ) : null );
	const [ confirming, setConfirming ] = useState( !! presetTarget );
	const [ search, setSearch ] = useState( '' );
	const [ readers, setReaders ] = useState< TargetOption[] >( [] );
	const [ searching, setSearching ] = useState( false );
	const [ chosenIsEmpty, setChosenIsEmpty ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const setSearchDebounced = useDebounce( setSearch, 300 );

	useEffect( () => {
		if ( search.trim().length < MIN_SEARCH_LENGTH ) {
			setReaders( [] );
			setSearching( false );
			return;
		}
		let cancelled = false;
		setSearching( true );
		actions
			.searchReaders( search.trim() )
			.then( matches => {
				if ( ! cancelled ) {
					setReaders(
						matches
							.filter( match => match.id !== from.id && match.email )
							.map( match => toOption( { id: match.id, name: match.name || '', email: match.email as string } ) )
					);
				}
			} )
			.catch( e => ! cancelled && setError( ( e as ApiError )?.message || __( 'Something went wrong.', 'newspack-plugin' ) ) )
			.finally( () => ! cancelled && setSearching( false ) );
		return () => {
			cancelled = true;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ search, actions, from.id ] );

	// An empty picked account means Change email is the better fix. The email
	// check from the current reader's side answers exactly that.
	useEffect( () => {
		setChosenIsEmpty( false );
		if ( ! chosen ) {
			return;
		}
		let cancelled = false;
		actions
			.checkEmail( from.id, chosen.email )
			.then( check => ! cancelled && setChosenIsEmpty( 'empty' === check.state ) )
			.catch( () => {} );
		return () => {
			cancelled = true;
		};
	}, [ chosen, actions, from.id ] );

	const options = useMemo(
		() => ( chosen && ! readers.some( option => option.value === chosen.value ) ? [ ...readers, chosen ] : readers ),
		[ readers, chosen ]
	);

	const title = __( 'Move subscription', 'newspack-plugin' );
	const errorNotice = error && (
		<Notice status="error" isDismissible={ false }>
			{ error }
		</Notice>
	);
	// Names are tokens, never part of a format string: a "<" in a name would otherwise be parsed as markup.
	const tokens = {
		plan: <strong>{ subscription.plan }</strong>,
		from: <>{ from.name }</>,
		to: <strong>{ chosen?.name }</strong>,
		fromEmail: <>{ from.email }</>,
		toEmail: <>{ chosen?.email }</>,
	};

	if ( confirming && chosen ) {
		const move = () => {
			setBusy( true );
			setError( '' );
			actions
				.moveSubscription( subscription.id, from.id, Number( chosen.value ) )
				.then( () =>
					// translators: 1: plan name, 2: the reader it moved to.
					onDone( sprintf( __( '%1$s now belongs to %2$s.', 'newspack-plugin' ), subscription.plan, chosen.name ) )
				)
				.catch( e => {
					setError( ( e as ApiError )?.message || __( 'Something went wrong.', 'newspack-plugin' ) );
					setBusy( false );
				} );
		};
		return (
			<Modal title={ title } onRequestClose={ busy ? () => {} : onClose } size="small">
				<Stack direction="column" gap="lg">
					{ errorNotice }
					<p className="newspack-subscribers__modal-text">
						{ createInterpolateElement( __( '<plan/> moves from <from/> to <to/>.', 'newspack-plugin' ), tokens ) }
					</p>
					<ul className="newspack-subscribers__modal-text newspack-subscribers__modal-list">
						<li>
							{ createInterpolateElement(
								__( '<to/> gets access straight away. <from/> loses the access this subscription gave them.', 'newspack-plugin' ),
								tokens
							) }
						</li>
						<li>
							{ createInterpolateElement(
								__(
									'Past orders stay on the account of <from/>. Future renewal orders, and a renewal still waiting for payment, are on the account of <to/>.',
									'newspack-plugin'
								),
								tokens
							) }
						</li>
						{ cardLabel && (
							<li>
								{ createInterpolateElement(
									__(
										'Renewals keep charging the saved <card/>, which stays on the account of <from/>. If it is removed there, renewals stop. <to/> can add their own card in My Account.',
										'newspack-plugin'
									),
									{ ...tokens, card: <>{ cardLabel }</> }
								) }
							</li>
						) }
						<li>
							{ createInterpolateElement(
								__(
									'Receipts and renewal emails go to <toEmail/>. The billing name and address stay as they are.',
									'newspack-plugin'
								),
								tokens
							) }
						</li>
						<li>
							{ createInterpolateElement(
								__( '<from/> can still sign in with <fromEmail/>, without this subscription.', 'newspack-plugin' ),
								tokens
							) }
						</li>
					</ul>
					<StepButtons
						leftLabel={ __( 'Back', 'newspack-plugin' ) }
						onLeft={ () => setConfirming( false ) }
						rightLabel={ title }
						onRight={ move }
						busy={ busy }
						disabled={ busy }
					/>
				</Stack>
			</Modal>
		);
	}

	return (
		<Modal title={ title } onRequestClose={ onClose } size="small">
			<Stack direction="column" gap="lg">
				{ errorNotice }
				<p className="newspack-subscribers__modal-text">
					{ createInterpolateElement(
						__( 'Move <plan/> from <from/> to another reader. Search by name or email.', 'newspack-plugin' ),
						tokens
					) }
				</p>
				<ComboboxControl
					label={ __( 'Move to', 'newspack-plugin' ) }
					value={ chosen?.value ?? null }
					options={ options }
					onChange={ value => setChosen( options.find( option => option.value === value ) || null ) }
					onFilterValueChange={ setSearchDebounced }
					isLoading={ searching }
					__next40pxDefaultSize
					__nextHasNoMarginBottom
				/>
				{ chosen && chosenIsEmpty && (
					<Notice
						status="warning"
						isDismissible={ false }
						spokenMessage={ __( 'This account has no orders or subscriptions. Change the email instead.', 'newspack-plugin' ) }
					>
						{ createInterpolateElement(
							__(
								'This account has no orders or subscriptions. <link>Change the email of <from/></link> instead: it keeps their orders and saved cards together.',
								'newspack-plugin'
							),
							{ ...tokens, link: <Button variant="link" onClick={ () => onChangeEmailInstead( chosen.email ) } /> }
						) }
					</Notice>
				) }
				<StepButtons
					leftLabel={ __( 'Cancel', 'newspack-plugin' ) }
					onLeft={ onClose }
					rightLabel={ __( 'Continue', 'newspack-plugin' ) }
					onRight={ () => setConfirming( true ) }
					primaryDisabled={ ! chosen }
				/>
			</Stack>
		</Modal>
	);
}
