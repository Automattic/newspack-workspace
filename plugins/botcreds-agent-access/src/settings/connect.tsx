/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import { Notice, RadioControl, Spinner, TextareaControl } from '@wordpress/components';
import { useCopyToClipboard } from '@wordpress/compose';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Card, Stack, Text } from '@wordpress/ui';

/**
 * External dependencies
 */
import { Button, Page, StatusBadge, useConfirmDialog } from 'newspack-components';

/**
 * Internal dependencies
 */
import { APPS, JOBS, SETTINGS, reachOf, type AppId, type Choice, type Details, type JobId, type Options } from './data';
import JobImage from './job-image';
import JobPicker from './job-picker';

const PATH = '/agent-access/v1/settings/me';

type Mine = { connection: Details | null; options: Options };

/**
 * The copy-this step: the one message that sets up the AI app. It holds a password, so it's shown once.
 *
 * @param props         Component props.
 * @param props.app     The AI app it goes to.
 * @param props.message The message.
 * @param props.pending Whether an administrator still has to approve the connection.
 * @param props.onDone  Leaves the message, once it's pasted.
 */
const Handoff = ( { app, message, pending, onDone }: { app: AppId; message: string; pending: boolean; onDone: () => void } ) => {
	const [ copied, setCopied ] = useState( false );
	const ref = useCopyToClipboard( message, () => {
		setCopied( true );
		speak( __( 'Message copied.', 'botcreds-agent-access' ) );
	} );
	// The Connect button that had focus is gone, so bring focus to the step that replaced it.
	const heading = useRef< HTMLHeadingElement >( null );
	useEffect( () => heading.current?.focus(), [] );
	return (
		<Stack direction="column" gap="lg">
			{ /* eslint-disable-next-line jsx-a11y/heading-has-content -- content is supplied via the Text children through @wordpress/ui's render prop. */ }
			<Text variant="heading-lg" render={ <h2 ref={ heading } tabIndex={ -1 } /> }>
				{ sprintf(
					/* translators: %s: an AI app, such as Claude. */
					__( 'Now tell %s about your site', 'botcreds-agent-access' ),
					APPS[ app ]
				) }
			</Text>
			<Text variant="body-lg" render={ <p /> }>
				{ sprintf(
					/* translators: %s: an AI app, such as Claude. */
					__(
						'Copy this message, start a new chat in %s and paste it in. It will tell you what it can do on your site.',
						'botcreds-agent-access'
					),
					APPS[ app ]
				) }
			</Text>
			<Notice status="warning" isDismissible={ false }>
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
				hideLabelFromVision
				value={ message }
				rows={ 8 }
				readOnly
				onChange={ () => undefined }
			/>
			<Stack gap="md" align="center">
				<Button __next40pxDefaultSize variant="primary" ref={ ref }>
					{ copied ? __( 'Copied', 'botcreds-agent-access' ) : __( 'Copy Message', 'botcreds-agent-access' ) }
				</Button>
				<Button __next40pxDefaultSize variant="secondary" onClick={ onDone }>
					{ __( 'Done', 'botcreds-agent-access' ) }
				</Button>
			</Stack>
			{ pending && (
				<Text variant="body-md" render={ <p /> } className="newspack-ai__muted">
					{ __( 'An administrator approves it before it can change anything. Until then it can read.', 'botcreds-agent-access' ) }
				</Text>
			) }
			<Text variant="body-md" render={ <p /> } className="newspack-ai__muted">
				{ __( 'If you lose the message, remove this connection and connect again.', 'botcreds-agent-access' ) }
			</Text>
		</Stack>
	);
};

/**
 * Connect your own AI app, or see and remove the connection you have.
 *
 * @param props          Component props.
 * @param props.app      The AI app picked on the start screen.
 * @param props.job      The job picked on the start screen, if any.
 * @param props.onNotice Shows a snackbar.
 */
const Connect = ( { app: initialApp, job, onNotice }: { app?: string; job?: string; onNotice: ( message: string ) => void } ) => {
	const [ mine, setMine ] = useState< Mine | null >( null );
	const [ error, setError ] = useState( '' );
	const [ app, setApp ] = useState< AppId >( 'chatgpt' === initialApp ? 'chatgpt' : 'claude' );
	const [ choice, setChoice ] = useState< Choice | null >( null );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ failed, setFailed ] = useState( '' );
	const [ removeFailed, setRemoveFailed ] = useState( '' );
	const [ showErrors, setShowErrors ] = useState( false );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ message, setMessage ] = useState( '' );
	const { confirmDialog, requestConfirm } = useConfirmDialog( {
		title: __( 'Remove your connection', 'botcreds-agent-access' ),
		message: __( 'Your AI app won’t be able to use the site unless you connect it again.', 'botcreds-agent-access' ),
		confirmButtonText: __( 'Remove', 'botcreds-agent-access' ),
		isDestructive: true,
	} );

	const load = () =>
		apiFetch< Mine >( { path: PATH } ).then(
			next => {
				setMine( next );
				setError( '' );
				const picked = next.options.jobs.includes( job as JobId ) ? ( job as JobId ) : 'look';
				setChoice( current => current || { job: picked, types: [ 'post' ], everything: false, publishing: 'draft' } );
			},
			( err: { message?: string } ) => setError( err.message || __( 'Your connection couldn’t load.', 'botcreds-agent-access' ) )
		);
	useEffect( () => {
		load();
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const connect = () => {
		if ( ! choice ) {
			return;
		}
		if ( 'custom' === choice.job && ! choice.everything && ! choice.types.length ) {
			setShowErrors( true );
			setAttempt( n => n + 1 );
			return;
		}
		setIsSaving( true );
		setFailed( '' );
		setRemoveFailed( '' );
		apiFetch< { connection: Details; message: string } >( { path: PATH, method: 'POST', data: choice } )
			.then( result => {
				setMine( current => ( current ? { ...current, connection: result.connection } : current ) );
				setMessage( result.message );
			} )
			.catch( ( err: { message?: string } ) => setFailed( err.message || __( 'That didn’t connect. Try again.', 'botcreds-agent-access' ) ) )
			.finally( () => setIsSaving( false ) );
	};

	const remove = ( connection: Details ) =>
		requestConfirm( () => {
			setRemoveFailed( '' );
			return apiFetch( { path: `${ PATH }?uuid=${ encodeURIComponent( connection.uuid ) }`, method: 'DELETE' } )
				.then( () => {
					setMessage( '' );
					setMine( current => ( current ? { ...current, connection: null } : current ) );
					onNotice( __( 'Connection removed.', 'botcreds-agent-access' ) );
				} )
				.catch( ( err: { message?: string } ) => {
					// Shown on the card while it stays. Connecting again clears it, so it doesn't carry over to a connection made here.
					setRemoveFailed( err.message || __( 'That didn’t work. Try again.', 'botcreds-agent-access' ) );
					load();
				} );
		} );

	const connection = mine?.connection;

	return (
		<Page
			breadcrumbItems={ [
				{ label: __( 'Newspack AI', 'botcreds-agent-access' ), url: SETTINGS.isAdmin ? '#/' : '#/start' },
				{ label: __( 'Your Connection', 'botcreds-agent-access' ) },
			] }
			subTitle={ __( 'Connect the AI app you use. You can remove it at any time.', 'botcreds-agent-access' ) }
		>
			<div className="newspack-ai__content newspack-ai__narrow">
				{ error && (
					<Notice status="error" isDismissible={ false } politeness="polite">
						{ error }
					</Notice>
				) }
				{ ! mine && ! error && <Spinner /> }
				{ message && connection && (
					<Handoff app={ app } message={ message } pending={ 'pending' === connection.status } onDone={ () => setMessage( '' ) } />
				) }
				{ ! message && connection && (
					<Stack direction="column" gap="xl">
						{ removeFailed && (
							<Notice status="error" isDismissible={ false }>
								{ removeFailed }
							</Notice>
						) }
						<Card.Root>
							<Card.Content render={ <Stack direction="column" gap="lg" align="start" /> }>
								<Stack gap="md" align="center">
									<JobImage job={ connection.job } size="sm" />
									<Stack direction="column" gap="xs">
										{ /* eslint-disable-next-line jsx-a11y/heading-has-content -- content is supplied via the Text children through @wordpress/ui's render prop. */ }
										<Text variant="heading-md" render={ <h2 /> }>
											{ JOBS[ connection.job ].title }
										</Text>
										<Text variant="body-md" render={ <p /> } className="newspack-ai__muted">
											{ reachOf( connection ) }
										</Text>
									</Stack>
								</Stack>
								{ 'pending' === connection.status ? (
									<StatusBadge status="attention">{ __( 'Needs approval', 'botcreds-agent-access' ) }</StatusBadge>
								) : (
									<StatusBadge status="active">{ __( 'Active', 'botcreds-agent-access' ) }</StatusBadge>
								) }
								<Text variant="body-md" render={ <p /> }>
									{ __( 'To give it a different job, remove it and connect again.', 'botcreds-agent-access' ) }
								</Text>
								<Button __next40pxDefaultSize variant="secondary" isDestructive onClick={ () => remove( connection ) }>
									{ __( 'Remove Connection', 'botcreds-agent-access' ) }
								</Button>
							</Card.Content>
						</Card.Root>
					</Stack>
				) }
				{ mine && ! connection && choice && (
					<Stack direction="column" gap="xl">
						{ failed && (
							<Notice status="error" isDismissible={ false }>
								{ failed }
							</Notice>
						) }
						<RadioControl
							label={ __( 'Your AI app', 'botcreds-agent-access' ) }
							selected={ app }
							disabled={ isSaving }
							options={ ( Object.keys( APPS ) as AppId[] ).map( id => ( { value: id, label: APPS[ id ] } ) ) }
							onChange={ next => setApp( next as AppId ) }
						/>
						<JobPicker
							value={ choice }
							options={ mine.options }
							onChange={ setChoice }
							disabled={ isSaving }
							showErrors={ showErrors }
							attempt={ attempt }
						/>
						<div>
							<Button
								__next40pxDefaultSize
								variant="primary"
								isBusy={ isSaving }
								disabled={ isSaving }
								accessibleWhenDisabled
								onClick={ connect }
							>
								{ sprintf(
									/* translators: %s: an AI app, such as Claude. */
									__( 'Connect %s', 'botcreds-agent-access' ),
									APPS[ app ]
								) }
							</Button>
						</div>
					</Stack>
				) }
			</div>
			{ confirmDialog }
		</Page>
	);
};

export default Connect;
