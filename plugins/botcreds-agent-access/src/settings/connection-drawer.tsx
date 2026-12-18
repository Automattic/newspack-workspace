/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * External dependencies
 */
import { Drawer, Notice } from 'newspack-components';

/**
 * Internal dependencies
 */
import { choiceOf, type Choice, type Connection, type Details, type Options } from './data';
import JobPicker from './job-picker';

const NAMESPACE = '/agent-access/v1/settings/connections';

type Loaded = { connection: Details; options: Options };

const same = ( a: Choice, b: Choice ) => JSON.stringify( a ) === JSON.stringify( { ...b, types: [ ...b.types ] } );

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
	const [ busy, setBusy ] = useState( false );

	useEffect( () => {
		setLoaded( null );
		setChoice( null );
		setError( '' );
		if ( ! item ) {
			return;
		}
		apiFetch< Loaded >( { path: `${ NAMESPACE }/${ item.id }/details` } ).then(
			next => {
				setLoaded( next );
				setChoice( choiceOf( next.connection ) );
			},
			( err: { message?: string } ) => setError( err.message || __( 'This connection couldn’t load.', 'botcreds-agent-access' ) )
		);
	}, [ item ] );

	const connection = loaded?.connection;
	const isDirty = !! connection && !! choice && ! same( choiceOf( connection ), choice );
	const invalid = !! choice && 'custom' === choice.job && ! choice.everything && ! choice.types.length;

	const run = ( request: () => Promise< unknown >, message: string, close: boolean ) => {
		setBusy( true );
		request()
			.then( () => {
				onNotice( message );
				onChanged();
				if ( close ) {
					onClose();
				}
			} )
			.catch( ( err: { message?: string } ) => onNotice( err.message || __( 'That didn’t work. Try again.', 'botcreds-agent-access' ) ) )
			.finally( () => setBusy( false ) );
	};

	const save = () =>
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
		);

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
				{ error && <Notice isError noticeText={ error } /> }
				{ ! loaded && ! error && <Spinner /> }
				{ loaded && choice && <JobPicker value={ choice } options={ loaded.options } onChange={ setChoice } disabled={ busy } /> }
				{ 'pending' === connection?.status && (
					<Notice
						noticeText={
							isDirty
								? __( 'Save your changes, then approve it.', 'botcreds-agent-access' )
								: __(
										'This connection is waiting for you. Until you approve it, it can read but can’t change anything.',
										'botcreds-agent-access'
								  )
						}
					/>
				) }
			</Drawer.Content>
			<Drawer.Footer>
				<Drawer.Action variant="tertiary" closes>
					{ __( 'Close', 'botcreds-agent-access' ) }
				</Drawer.Action>
				{ 'pending' === connection?.status && (
					<Drawer.Action variant="secondary" disabled={ busy || isDirty } accessibleWhenDisabled onClick={ approve }>
						{ __( 'Approve', 'botcreds-agent-access' ) }
					</Drawer.Action>
				) }
				<Drawer.Action variant="primary" disabled={ busy || ! isDirty || invalid } accessibleWhenDisabled isBusy={ busy } onClick={ save }>
					{ __( 'Save', 'botcreds-agent-access' ) }
				</Drawer.Action>
			</Drawer.Footer>
		</Drawer.Root>
	);
};

export default ConnectionDrawer;
