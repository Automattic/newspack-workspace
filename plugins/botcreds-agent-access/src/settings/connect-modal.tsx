/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { ExternalLink, Notice, TextareaControl } from '@wordpress/components';
import { useCopyToClipboard } from '@wordpress/compose';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Stack, Text } from '@wordpress/ui';

/**
 * External dependencies
 */
import { Button, Modal, useConfirmDialog } from 'newspack-components';

/**
 * Internal dependencies
 */
import { APPS, APP_URLS, openLabel, pendingHint, type AppId, type Choice, type Details, type Options } from './data';
import JobPicker from './job-picker';

/**
 * Connect one AI app: pick its job, then copy the one message that sets it up. The message holds a password, so it's
 * shown once.
 *
 * @param props             Component props.
 * @param props.app         The app.
 * @param props.options     What the person may give it.
 * @param props.onConnected Called with the new connection, while its message is still showing.
 * @param props.onNotice    Shows a snackbar.
 * @param props.onTaken     The app turned out to be connected already, so the page is out of date.
 * @param props.onClose     Close the modal.
 */
const ConnectModal = ( {
	app,
	options,
	onConnected,
	onNotice,
	onTaken,
	onClose,
}: {
	app: AppId;
	options: Options;
	onConnected: ( connection: Details ) => void;
	onNotice: ( message: string ) => void;
	onTaken: () => void;
	onClose: () => void;
} ) => {
	const [ choice, setChoice ] = useState< Choice >( { job: 'look', types: [ 'post' ], everything: false, publishing: 'draft' } );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ failed, setFailed ] = useState( '' );
	const [ showErrors, setShowErrors ] = useState( false );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ made, setMade ] = useState< { connection: Details; message: string } | null >( null );
	const [ copied, setCopied ] = useState( false );
	const [ isCopying, setIsCopying ] = useState( false );
	const mustCopy = !! made && ! copied;
	const { confirmDialog, requestConfirm } = useConfirmDialog( {
		when: mustCopy,
		title: __( 'Message not copied', 'botcreds-agent-access' ),
		message: __( 'It won’t be shown again. To get a new one, you’ll have to remove this connection and connect again.', 'botcreds-agent-access' ),
		confirmButtonText: __( 'Leave Without Copying', 'botcreds-agent-access' ),
	} );
	const copyTimer = useRef< number >();
	const copyRef = useCopyToClipboard( made?.message ?? '', () => {
		setCopied( true );
		// Copying is instant, so hold the busy state long enough to see. Not cleared on closing, so the snackbar still shows.
		setIsCopying( true );
		window.clearTimeout( copyTimer.current );
		copyTimer.current = window.setTimeout( () => {
			setIsCopying( false );
			onNotice( __( 'Message copied.', 'botcreds-agent-access' ) );
		}, 1000 );
	} );

	// The Connect button that had focus is gone, so bring focus to the step that replaced it.
	const intro = useRef< HTMLParagraphElement >( null );
	useEffect( () => {
		if ( made ) {
			intro.current?.focus();
		}
	}, [ made ] );
	// The dialog covers closing the modal. Leaving the page itself gets the browser's prompt, from the moment the
	// connection is being made, since its message may already be on the way.
	const mustStay = isSaving || mustCopy;
	useEffect( () => {
		if ( ! mustStay ) {
			return;
		}
		const warn = ( event: BeforeUnloadEvent ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ mustStay ] );

	const connect = () => {
		if ( 'custom' === choice.job && ! choice.everything && ! choice.types.length ) {
			setShowErrors( true );
			setAttempt( n => n + 1 );
			return;
		}
		setIsSaving( true );
		setFailed( '' );
		apiFetch< { connection: Details; message: string } >( {
			path: '/agent-access/v1/settings/me',
			method: 'POST',
			data: { ...choice, app },
		} )
			.then( result => {
				setMade( result );
				onConnected( result.connection );
			} )
			.catch( ( err: { code?: string; message?: string } ) => {
				setFailed( err.message || __( 'Your AI app wasn’t connected. Try again.', 'botcreds-agent-access' ) );
				if ( 'agent_access_exists' === err.code ) {
					onTaken();
				}
			} )
			.finally( () => setIsSaving( false ) );
	};

	/* translators: %s: an AI app, such as Claude. */
	const connectLabel = sprintf( __( 'Connect %s', 'botcreds-agent-access' ), APPS[ app ] );

	return (
		<Modal
			title={ connectLabel }
			// A connection being made can't be called back, and closing would lose its message.
			isDismissible={ ! isSaving }
			shouldCloseOnEsc={ ! isSaving }
			shouldCloseOnClickOutside={ ! isSaving }
			onRequestClose={ () => requestConfirm( onClose ) }
		>
			{ made ? (
				<Stack direction="column" gap="lg">
					<Text variant="body-md" render={ <p ref={ intro } tabIndex={ -1 } /> }>
						{ sprintf(
							/* translators: %s: an AI app, such as Claude. */
							__(
								'Copy this message, start a new chat in %s and paste it in. It will tell you what it can do on your site.',
								'botcreds-agent-access'
							),
							APPS[ app ]
						) }
					</Text>
					<Notice status="warning" isDismissible={ false } spokenMessage="">
						{ sprintf(
							/* translators: %s: an AI app, such as Claude. */
							__(
								'The message holds a password for your connection, and this is the only time it’s shown. Paste it only into %s.',
								'botcreds-agent-access'
							),
							APPS[ app ]
						) }
					</Notice>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ __( 'Message', 'botcreds-agent-access' ) }
						value={ made.message }
						rows={ 6 }
						readOnly
						onChange={ () => undefined }
						onCopy={ ( { currentTarget }: React.ClipboardEvent< HTMLTextAreaElement > ) => {
							if ( 0 === currentTarget.selectionStart && currentTarget.value.length === currentTarget.selectionEnd ) {
								setCopied( true );
							}
						} }
					/>
					{ 'pending' === made.connection.status && (
						<Text variant="body-md" render={ <p /> }>
							{ pendingHint( made.connection.job ) }
						</Text>
					) }
					<Stack gap="md" align="center" justify="space-between" wrap="wrap">
						<ExternalLink href={ APP_URLS[ app ] }>{ openLabel( app ) }</ExternalLink>
						<Stack gap="md">
							<Button __next40pxDefaultSize variant="tertiary" onClick={ () => requestConfirm( onClose ) }>
								{ __( 'Done', 'botcreds-agent-access' ) }
							</Button>
							<Button __next40pxDefaultSize variant="primary" ref={ copyRef } isBusy={ isCopying }>
								{ __( 'Copy Message', 'botcreds-agent-access' ) }
							</Button>
						</Stack>
					</Stack>
				</Stack>
			) : (
				<Stack direction="column" gap="xl">
					{ failed && (
						<Notice status="error" isDismissible={ false }>
							{ failed }
						</Notice>
					) }
					<JobPicker
						value={ choice }
						options={ options }
						onChange={ next => {
							if ( next.job !== choice.job ) {
								setShowErrors( false );
							}
							setChoice( next );
						} }
						disabled={ isSaving }
						showErrors={ showErrors }
						attempt={ attempt }
					/>
					<Stack gap="md" justify="end">
						<Button __next40pxDefaultSize variant="tertiary" onClick={ onClose } disabled={ isSaving } accessibleWhenDisabled>
							{ __( 'Cancel', 'botcreds-agent-access' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="primary"
							isBusy={ isSaving }
							disabled={ isSaving }
							accessibleWhenDisabled
							onClick={ connect }
						>
							{ connectLabel }
						</Button>
					</Stack>
				</Stack>
			) }
			{ /* Inside the modal: a dialog opened beside it would close it. */ }
			{ confirmDialog }
		</Modal>
	);
};

export default ConnectModal;
