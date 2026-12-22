/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { ExternalLink, Notice, Spinner } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Stack, Text } from '@wordpress/ui';

/**
 * External dependencies
 */
import { Button, CardFeature, Grid, Modal, Page, statusBadgeIntent, useConfirmDialog } from 'newspack-components';

/**
 * Internal dependencies
 */
import AppLogo from './app-logo';
import ConnectModal from './connect-modal';
import {
	APP_IDS,
	APP_URLS,
	EDITABLE_JOBS,
	JOBS,
	SETTINGS,
	appName,
	openLabel,
	pendingHint,
	reachOf,
	type AppId,
	type Details,
	type JobId,
	type Options,
} from './data';
import Examples from './examples';
import Welcome from './welcome';

const PATH = '/agent-access/v1/settings/me';

// `others`: for an administrator, whether anyone else on the site has a connection.
type Mine = { connections: Details[]; options: Options; others: boolean };

const badgeOf = ( { status }: Details ) =>
	'pending' === status
		? { label: __( 'Needs approval', 'botcreds-agent-access' ), intent: statusBadgeIntent( 'attention' ) }
		: { label: __( 'Active', 'botcreds-agent-access' ), intent: statusBadgeIntent( 'active' ) };

const changeHint = ( job: JobId ) =>
	SETTINGS.isAdmin && EDITABLE_JOBS.includes( job )
		? __( 'You can change its settings under Connections. To give it another job, remove it and connect again.', 'botcreds-agent-access' )
		: __( 'To give it another job, remove it and connect again.', 'botcreds-agent-access' );

/**
 * The person's own AI apps: connect each one, see what it can do and remove it, with examples of what to ask.
 *
 * @param props            Component props.
 * @param props.tabs       The tab bar, for administrators. Left out until there is a connection to manage.
 * @param props.hadAny     Whether there was a connection when last checked, for while this loads.
 * @param props.takesFocus Whether to move focus here once, after the last connection in the list was removed.
 * @param props.onNotice   Shows a snackbar.
 */
const YourApps = ( {
	tabs,
	hadAny,
	takesFocus,
	onNotice,
}: {
	tabs?: React.ReactNode;
	hadAny: React.MutableRefObject< boolean >;
	takesFocus: React.MutableRefObject< boolean >;
	onNotice: ( message: string ) => void;
} ) => {
	const [ mine, setMine ] = useState< Mine | null >( null );
	const [ error, setError ] = useState( '' );
	const [ removeFailed, setRemoveFailed ] = useState( '' );
	const [ connecting, setConnecting ] = useState< AppId | '' >( '' );
	const [ managing, setManaging ] = useState< Details | null >( null );
	const [ target, setTarget ] = useState< Details | null >( null );
	const { confirmDialog, requestConfirm } = useConfirmDialog( {
		title: __( 'Remove your connection', 'botcreds-agent-access' ),
		message: target?.app
			? sprintf(
					/* translators: %s: an AI app, such as Claude. */
					__( '%s won’t be able to use the site unless you connect it again.', 'botcreds-agent-access' ),
					appName( target.app )
			  )
			: __( 'The app won’t be able to use the site unless you connect it again.', 'botcreds-agent-access' ),
		confirmButtonText: __( 'Remove', 'botcreds-agent-access' ),
		isDestructive: true,
	} );

	const cards = useRef< HTMLDivElement >( null );
	// The welcome stays behind the modal until it closes, so the page doesn't change while its message is being copied.
	const [ isWelcome, setIsWelcome ] = useState( false );
	const isEmpty = !! mine && ! mine.connections.length;
	if ( isWelcome !== isEmpty && mine && ! connecting ) {
		setIsWelcome( isEmpty );
	}
	const hasAny = mine ? mine.others || ! isWelcome : hadAny.current;
	useEffect( () => {
		hadAny.current = hasAny;
	}, [ hadAny, hasAny ] );
	// Swapping the welcome for the cards, or back, takes the button that had focus with it.
	const wasWelcome = useRef< boolean | null >( null );
	useEffect( () => {
		if ( ! mine ) {
			return;
		}
		// eslint-disable-next-line @wordpress/no-global-active-element
		const isLost = ! document.activeElement || document.activeElement === document.body;
		const isSwapped = null === wasWelcome.current ? takesFocus.current : wasWelcome.current !== isWelcome;
		takesFocus.current = false;
		if ( isSwapped && isLost ) {
			cards.current?.querySelector< HTMLElement >( 'button' )?.focus();
		}
		wasWelcome.current = isWelcome;
	}, [ isWelcome, mine, takesFocus ] );

	const load = () => {
		setError( '' );
		return apiFetch< Mine >( { path: PATH } ).then( setMine, ( err: { message?: string } ) =>
			setError( err.message || __( 'Your apps couldn’t load. Try again.', 'botcreds-agent-access' ) )
		);
	};
	useEffect( () => {
		load();
	}, [] );

	const setConnections = ( change: ( connections: Details[] ) => Details[] ) =>
		setMine( current => current && { ...current, connections: change( current.connections ) } );

	const remove = ( connection: Details ) => {
		setManaging( null );
		setTarget( connection );
		requestConfirm( () => {
			setRemoveFailed( '' );
			return apiFetch( { path: `${ PATH }?uuid=${ connection.id }`, method: 'DELETE' } )
				.then( () => {
					setConnections( connections => connections.filter( ( { id } ) => id !== connection.id ) );
					// Claude's and ChatGPT's cards stay, and so does focus. A card with no app goes, button and all.
					if ( ! connection.app ) {
						cards.current?.querySelector< HTMLElement >( 'button' )?.focus();
					}
					onNotice( __( 'Connection removed.', 'botcreds-agent-access' ) );
				} )
				.catch( ( err: { message?: string } ) => {
					setRemoveFailed( err.message || __( 'Your connection wasn’t removed. Try again.', 'botcreds-agent-access' ) );
					load();
				} );
		} );
	};

	const card = ( app: AppId | '', connection?: Details ) => (
		<CardFeature
			key={ app || connection?.id }
			headingLevel={ 2 }
			title={ appName( app ) }
			description={
				connection
					? sprintf(
							/* translators: 1: a job, such as Look things up, 2: what it can do, as one or more sentences. */
							__( '%1$s. %2$s', 'botcreds-agent-access' ),
							JOBS[ connection.job ].title,
							reachOf( connection )
					  )
					: /* translators: %s: an AI app, such as Claude. */
					  sprintf( __( 'Work on your site from a %s chat.', 'botcreds-agent-access' ), appName( app ) )
			}
			icon={ app ? { node: <AppLogo app={ app } /> } : undefined }
			enabled={ !! connection }
			badge={ connection && badgeOf( connection ) }
			enableLabel={ __( 'Connect', 'botcreds-agent-access' ) }
			onEnable={ () => setConnecting( app ) }
			configureLabel={ __( 'Manage', 'botcreds-agent-access' ) }
			onConfigure={ () => connection && setManaging( connection ) }
		/>
	);

	return (
		<Page
			breadcrumbItems={ [
				{ label: __( 'AI', 'botcreds-agent-access' ) },
				...( hasAny ? [ { label: __( 'Your Apps', 'botcreds-agent-access' ) } ] : [] ),
			] }
			subTitle={
				isWelcome
					? __( 'Use Newspack from Claude or ChatGPT.', 'botcreds-agent-access' )
					: __( 'Connect Claude, ChatGPT or both. Each one gets its own job.', 'botcreds-agent-access' )
			}
			tabbedNavigation={ hasAny ? tabs : undefined }
		>
			<Stack direction="column" gap="3xl" className="newspack-wizard__sections">
				{ error && (
					<Notice
						status="error"
						isDismissible={ false }
						politeness="polite"
						actions={ [ { label: __( 'Try Again', 'botcreds-agent-access' ), onClick: load } ] }
					>
						{ error }
					</Notice>
				) }
				{ removeFailed && (
					<Notice status="error" onRemove={ () => setRemoveFailed( '' ) }>
						{ removeFailed }
					</Notice>
				) }
				{ ! mine && ! error && <Spinner /> }
				{ mine && (
					<div ref={ cards }>
						{ isWelcome ? (
							<Welcome onConnect={ setConnecting } />
						) : (
							<Grid columns={ 2 } gutter={ 16 } noMargin>
								{ APP_IDS.map( app =>
									card(
										app,
										mine.connections.find( connection => app === connection.app )
									)
								) }
								{ mine.connections.filter( connection => ! connection.app ).map( connection => card( '', connection ) ) }
							</Grid>
						) }
					</div>
				) }
				{ mine && <Examples key={ String( isWelcome ) } isIntro={ isWelcome } reviewed={ mine.options.reviewed } /> }
			</Stack>
			{ connecting && mine && (
				<ConnectModal
					app={ connecting }
					options={ mine.options }
					onConnected={ connection => {
						setRemoveFailed( '' );
						setConnections( connections => [ ...connections, connection ] );
					} }
					onNotice={ onNotice }
					onTaken={ load }
					onClose={ () => setConnecting( '' ) }
				/>
			) }
			{ managing && (
				<Modal
					title={
						managing.app
							? sprintf(
									/* translators: %s: an AI app, such as Claude. */
									__( 'Your %s connection', 'botcreds-agent-access' ),
									appName( managing.app )
							  )
							: __( 'Your connection', 'botcreds-agent-access' )
					}
					onRequestClose={ () => setManaging( null ) }
				>
					<Stack direction="column" gap="lg">
						<Stack direction="column" gap="xs">
							{ /* eslint-disable-next-line jsx-a11y/heading-has-content -- content is supplied via the Text children through @wordpress/ui's render prop. */ }
							<Text variant="heading-md" render={ <h2 /> }>
								{ JOBS[ managing.job ].title }
							</Text>
							<Text variant="body-md" render={ <p /> }>
								{ reachOf( managing ) }
							</Text>
						</Stack>
						{ 'pending' === managing.status && (
							<Notice status="warning" isDismissible={ false } spokenMessage="">
								{ pendingHint( managing.job ) }
							</Notice>
						) }
						<Text variant="body-md" render={ <p /> }>
							{ changeHint( managing.job ) }
						</Text>
						<Stack gap="md" align="center" justify="space-between" wrap="wrap">
							{ managing.app ? <ExternalLink href={ APP_URLS[ managing.app ] }>{ openLabel( managing.app ) }</ExternalLink> : <span /> }
							<Button __next40pxDefaultSize variant="secondary" isDestructive onClick={ () => remove( managing ) }>
								{ __( 'Remove Connection', 'botcreds-agent-access' ) }
							</Button>
						</Stack>
					</Stack>
				</Modal>
			) }
			{ confirmDialog }
		</Page>
	);
};

export default YourApps;
