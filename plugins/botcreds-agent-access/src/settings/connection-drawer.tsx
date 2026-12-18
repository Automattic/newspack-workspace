/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { Notice, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * External dependencies
 */
import { Drawer } from 'newspack-components';

/**
 * Internal dependencies
 */
import { choiceOf, type Choice, type Connection, type Details, type Options } from './data';
import JobPicker from './job-picker';

const NAMESPACE = '/agent-access/v1/settings/connections';

type Loaded = { connection: Details; options: Options };

const key = ( choice: Choice ) => JSON.stringify( { ...choice, types: [ ...choice.types ].sort() } );
const same = ( a: Choice, b: Choice ) => key( a ) === key( b );

/**
 * Change what one connection can do, and approve it, without leaving Newspack AI.
 *
 * @param props           Component props.
 * @param props.item      The connection, as the list showed it; null when closed.
 * @param props.onClose   Close the drawer.
 * @param props.onChanged The connection changed, so the list reloads.
 * @param props.onNotice  Shows a snackbar.
 */
const ConnectionDrawer = ( {
	item,
	onClose,
	onChanged,
	onNotice,
}: {
	item: Connection | null;
	onClose: () => void;
	onChanged: () => void;
	onNotice: ( message: string ) => void;
} ) => {
	const [ loaded, setLoaded ] = useState< Loaded | null >( null );
	const [ choice, setChoice ] = useState< Choice | null >( null );
	const [ error, setError ] = useState( '' );
	const [ failed, setFailed ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ showErrors, setShowErrors ] = useState( false );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ reloads, setReloads ] = useState( 0 );

	useEffect( () => {
		setFailed( '' );
		setShowErrors( false );
	}, [ item ] );

	useEffect( () => {
		setLoaded( null );
		setChoice( null );
		setError( '' );
		if ( ! item ) {
			return;
		}
		// Drop a response that lands after the drawer moved on to another connection or closed.
		let current = true;
		apiFetch< Loaded >( { path: `${ NAMESPACE }/${ item.id }/details` } ).then(
			next => {
				if ( current ) {
					setLoaded( next );
					setChoice( choiceOf( next.connection ) );
				}
			},
			( err: { message?: string } ) => current && setError( err.message || __( 'This connection couldn’t load.', 'botcreds-agent-access' ) )
		);
		return () => {
			current = false;
		};
	}, [ item, reloads ] );

	const connection = loaded?.connection;
	const isDirty = !! connection && !! choice && ! same( choiceOf( connection ), choice );
	const invalid = !! choice && 'custom' === choice.job && ! choice.everything && ! choice.types.length;
	// The warning is standing state while the picked job is the saved one, and news whenever the person picks another
	// job that drops access. Two notices that speak together cut each other off, so on a pending connection the save
	// hint carries the warning's words too.
	const WARNING = __(
		'It also has access that an administrator gave it on its person’s profile. Saving it with this job removes some of that access.',
		'botcreds-agent-access'
	);
	const SAVE_FIRST = __( 'Save your changes, then approve it.', 'botcreds-agent-access' );
	const warningIsNews = !! connection?.extra && !! choice && connection.dropsExtra[ choice.job ] && choice.job !== connection.job;
	const hintShown = 'pending' === connection?.status && isDirty;
	const warningSpoken = warningIsNews && ! hintShown ? undefined : '';
	const hintSpoken = warningIsNews ? `${ WARNING } ${ SAVE_FIRST }` : undefined;

	const run = ( request: () => Promise< unknown >, message: string, close: boolean ) => {
		setBusy( true );
		setFailed( '' );
		request()
			.then( () => {
				onNotice( message );
				onChanged();
				if ( close ) {
					onClose();
				}
			} )
			.catch( ( err: { code?: string; message?: string } ) => {
				setFailed( err.message || __( 'That didn’t work. Try again.', 'botcreds-agent-access' ) );
				// The connection was replaced or removed: show what it is now, so the next try acts on that.
				if ( 'agent_access_changed' === err.code || 'agent_access_not_found' === err.code ) {
					setReloads( count => count + 1 );
					onChanged();
				}
			} )
			.finally( () => setBusy( false ) );
	};

	const save = () => {
		if ( invalid ) {
			setShowErrors( true );
			setAttempt( n => n + 1 );
			return;
		}
		return (
			connection &&
			choice &&
			run(
				() =>
					apiFetch< Loaded >( {
						path: `${ NAMESPACE }/${ connection.id }/details`,
						method: 'POST',
						data: { ...choice, uuid: connection.uuid },
					} ).then( next => {
						setLoaded( next );
						setChoice( choiceOf( next.connection ) );
					} ),
				__( 'Settings saved.', 'botcreds-agent-access' ),
				false
			)
		);
	};

	const approve = () =>
		connection &&
		run(
			() => apiFetch( { path: `${ NAMESPACE }/${ connection.id }/approve`, method: 'POST', data: { uuid: connection.uuid } } ),
			__( 'Connection approved.', 'botcreds-agent-access' ),
			true
		);

	return (
		<Drawer.Root isOpen={ !! item } size="large" onRequestClose={ onClose } isDirty={ isDirty }>
			<Drawer.Header>
				<Drawer.Title>
					{ item &&
						/* translators: %s: a person's name. */
						sprintf( __( '%s’s connection', 'botcreds-agent-access' ), item.person ) }
				</Drawer.Title>
				<Drawer.CloseIcon />
			</Drawer.Header>
			<Drawer.Content gap="xl">
				{ failed && (
					<Notice status="error" isDismissible={ false }>
						{ failed }
					</Notice>
				) }
				{ error && (
					<Notice status="error" isDismissible={ false } politeness="polite">
						{ error }
					</Notice>
				) }
				{ ! loaded && ! error && <Spinner /> }
				{ loaded && choice && (
					<JobPicker
						value={ choice }
						options={ loaded.options }
						onChange={ setChoice }
						disabled={ busy }
						showErrors={ showErrors }
						attempt={ attempt }
					/>
				) }
				{ connection?.extra &&
					choice &&
					( connection.dropsExtra[ choice.job ] ? (
						<Notice status="warning" isDismissible={ false } spokenMessage={ warningSpoken }>
							{ WARNING }
						</Notice>
					) : (
						<Notice status="info" isDismissible={ false } spokenMessage="">
							{ __(
								'It also has access that an administrator gave it on its person’s profile. Saving here keeps that access.',
								'botcreds-agent-access'
							) }
						</Notice>
					) ) }
				{ 'pending' === connection?.status &&
					( isDirty ? (
						<Notice status="info" isDismissible={ false } spokenMessage={ hintSpoken }>
							{ SAVE_FIRST }
						</Notice>
					) : (
						<Notice status="info" isDismissible={ false } spokenMessage="">
							{ __(
								'This connection is waiting for you. Until you approve it, it can read but can’t change anything.',
								'botcreds-agent-access'
							) }
						</Notice>
					) ) }
			</Drawer.Content>
			<Drawer.Footer>
				<Drawer.Action variant="tertiary" closes>
					{ __( 'Cancel', 'botcreds-agent-access' ) }
				</Drawer.Action>
				{ 'pending' === connection?.status && (
					<Drawer.Action variant="secondary" disabled={ busy || isDirty } accessibleWhenDisabled onClick={ approve }>
						{ __( 'Approve', 'botcreds-agent-access' ) }
					</Drawer.Action>
				) }
				<Drawer.Action variant="primary" disabled={ busy || ! isDirty } accessibleWhenDisabled isBusy={ busy } onClick={ save }>
					{ __( 'Save', 'botcreds-agent-access' ) }
				</Drawer.Action>
			</Drawer.Footer>
		</Drawer.Root>
	);
};

export default ConnectionDrawer;
