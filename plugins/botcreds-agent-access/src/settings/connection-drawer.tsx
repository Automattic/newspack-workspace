/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { Notice, Spinner } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Icon } from '@wordpress/icons';

/**
 * External dependencies
 */
import { Drawer } from 'newspack-components';

/**
 * Internal dependencies
 */
import { ConnectionApp, ConnectionPerson, ConnectionStatus } from './connection-fields';
import { JOBS, choiceOf, type Choice, type Connection, type Details, type Options } from './data';
import { JOB_ICONS } from './job-icon';
import JobSettings from './job-settings';
import './connection-drawer.scss';

const NAMESPACE = '/agent-access/v1/settings/connections';
const DETAILS_ID = 'newspack-ai-connection-details';

type Loaded = { connection: Details; options: Options };

const key = ( choice: Choice ) => JSON.stringify( { ...choice, types: [ ...choice.types ].sort() } );
const same = ( a: Choice, b: Choice ) => key( a ) === key( b );

/**
 * Change the settings of one connection's job, and approve it, without leaving Newspack AI. The job itself is fixed:
 * another one means a new connection.
 *
 * @param props           Component props.
 * @param props.item      The connection, as the list showed it; null when closed.
 * @param props.onClose   Close the drawer.
 * @param props.onChanged The connection changed, so the list reloads.
 * @param props.onNotice  Shows a snackbar.
 * @param props.onFailed  Shows an error on the list, for a change that failed after the drawer moved on.
 */
const ConnectionDrawer = ( {
	item,
	onClose,
	onChanged,
	onNotice,
	onFailed,
}: {
	item: Connection | null;
	onClose: () => void;
	onChanged: () => void;
	onNotice: ( message: string ) => void;
	onFailed: ( message: string ) => void;
} ) => {
	const [ loaded, setLoaded ] = useState< Loaded | null >( null );
	const [ choice, setChoice ] = useState< Choice | null >( null );
	const [ error, setError ] = useState( '' );
	const [ failed, setFailed ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ showErrors, setShowErrors ] = useState( false );
	const [ attempt, setAttempt ] = useState( 0 );

	const open = useRef( item );
	open.current = item;

	// Reset on opening rather than closing, so the drawer slides out with its last connection still in it. During
	// render, so the last connection's notices don't mount again and get read out.
	const [ lastItem, setLastItem ] = useState( item );
	const [ shown, setShown ] = useState( item );
	if ( item !== lastItem ) {
		setLastItem( item );
		if ( item ) {
			setShown( item );
			setLoaded( null );
			setChoice( null );
			setError( '' );
			setFailed( '' );
			setShowErrors( false );
		}
	}

	useEffect( () => {
		if ( ! item ) {
			return;
		}
		// Drop a response that lands after the drawer moved on to another connection or closed.
		let current = true;
		apiFetch< Loaded >( { path: `${ NAMESPACE }/${ item.user }/details?uuid=${ item.id }` } ).then(
			next => {
				if ( current ) {
					setLoaded( next );
					setChoice( choiceOf( next.connection ) );
				}
			},
			( err: { message?: string } ) =>
				current && setError( err.message || __( 'This connection couldn’t load. Close this panel and try again.', 'botcreds-agent-access' ) )
		);
		return () => {
			current = false;
		};
	}, [ item ] );

	const connection = loaded?.connection;
	// The list may be out of date, so prefer what was loaded.
	const job = ( connection ?? shown )?.job;
	const isDirty = !! connection && !! choice && ! same( choiceOf( connection ), choice );
	const invalid = !! choice && 'custom' === choice.job && ! choice.everything && ! choice.types.length;
	const run = ( request: () => Promise< unknown >, message: string ) => {
		const acted = item;
		setBusy( true );
		setFailed( '' );
		request()
			.then( () => {
				onNotice( message );
				onChanged();
				if ( open.current === acted ) {
					onClose();
				}
			} )
			.catch( ( err: { code?: string; message?: string } ) => {
				const reason = err.message || __( 'The connection wasn’t changed. Try again.', 'botcreds-agent-access' );
				// Someone else removed or approved it first, so what's here is out of date.
				const isStale = [ 'agent_access_not_found', 'agent_access_not_pending' ].includes( err.code || '' );
				if ( isStale ) {
					onChanged();
				}
				if ( isStale || open.current !== acted ) {
					onFailed( reason );
				} else {
					setFailed( reason );
				}
				if ( isStale && open.current === acted ) {
					onClose();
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
					apiFetch( {
						path: `${ NAMESPACE }/${ connection.user }/details`,
						method: 'POST',
						data: { types: choice.types, everything: choice.everything, publishing: choice.publishing, uuid: connection.id },
					} ),
				__( 'Settings saved.', 'botcreds-agent-access' )
			)
		);
	};

	const approve = () =>
		connection &&
		! busy &&
		run(
			() => apiFetch( { path: `${ NAMESPACE }/${ connection.user }/approve`, method: 'POST', data: { uuid: connection.id } } ),
			__( 'Connection approved.', 'botcreds-agent-access' )
		);

	return (
		<Drawer.Root isOpen={ !! item } size="large" onRequestClose={ onClose } isDirty={ isDirty } describedBy={ DETAILS_ID }>
			<Drawer.Header>
				{ job && <Icon className="newspack-drawer__icon" icon={ JOB_ICONS[ job ] } size={ 24 } /> }
				<Drawer.Title>{ job && JOBS[ job ].title }</Drawer.Title>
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
				{ shown && (
					<dl id={ DETAILS_ID } className="newspack-ai-connection-details">
						<dt>{ __( 'Status', 'botcreds-agent-access' ) }</dt>
						<dd>
							<ConnectionStatus status={ connection?.status ?? shown.status } />
						</dd>
						<dt>{ __( 'Connected by', 'botcreds-agent-access' ) }</dt>
						<dd>
							<ConnectionPerson person={ shown.person } avatar={ shown.avatar } />
						</dd>
						<dt>{ __( 'App', 'botcreds-agent-access' ) }</dt>
						<dd>
							<ConnectionApp app={ shown.app } />
						</dd>
					</dl>
				) }
				{ ! loaded && ! error && <Spinner /> }
				{ 'pending' === connection?.status && (
					<Notice
						status="warning"
						isDismissible={ false }
						spokenMessage=""
						// Notice buttons can't be disabled, and approving would drop unsaved changes.
						actions={ isDirty ? [] : [ { label: __( 'Approve', 'botcreds-agent-access' ), onClick: approve } ] }
					>
						{ __(
							'This connection is waiting for your approval. Until then, it can read your site but can’t change it.',
							'botcreds-agent-access'
						) }
					</Notice>
				) }
				{ loaded && choice && (
					<JobSettings
						value={ choice }
						options={ loaded.options }
						onChange={ setChoice }
						disabled={ busy }
						showErrors={ showErrors }
						attempt={ attempt }
					/>
				) }
				{ connection?.extra && (
					<Notice status="info" isDismissible={ false } spokenMessage="">
						{ __(
							'An administrator gave this connection extra access on the person’s profile. Saving here keeps it.',
							'botcreds-agent-access'
						) }
					</Notice>
				) }
				{ 'pending' === connection?.status && isDirty && (
					<Notice status="info" isDismissible={ false }>
						{ __( 'Save your changes, then approve it.', 'botcreds-agent-access' ) }
					</Notice>
				) }
			</Drawer.Content>
			<Drawer.Footer>
				<Drawer.Action variant="tertiary" closes>
					{ __( 'Cancel', 'botcreds-agent-access' ) }
				</Drawer.Action>
				<Drawer.Action variant="primary" disabled={ busy || ! isDirty } accessibleWhenDisabled isBusy={ busy } onClick={ save }>
					{ __( 'Save', 'botcreds-agent-access' ) }
				</Drawer.Action>
			</Drawer.Footer>
		</Drawer.Root>
	);
};

export default ConnectionDrawer;
