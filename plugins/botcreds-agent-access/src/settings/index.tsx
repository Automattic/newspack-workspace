/**
 * WordPress dependencies
 */
import { Snackbar } from '@wordpress/components';
import { createPortal, createRoot, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * External dependencies
 */
import { Router, TabbedNavigation } from 'newspack-components';

/**
 * Internal dependencies
 */
import Connections from './connections';
import { SETTINGS } from './data';
import YourApps from './your-apps';

const { HashRouter, Redirect, Route, Switch } = Router;

const TABS = [
	{ label: __( 'Your Apps', 'botcreds-agent-access' ), path: '/', exact: true },
	{ label: __( 'Connections', 'botcreds-agent-access' ), path: '/connections' },
];

const App = () => {
	const [ toast, setToast ] = useState< { id: number; message: string } | null >( null );
	// A new id each time, so the same message shows and is read out again.
	const onNotice = ( message: string ) => setToast( { id: Date.now(), message } );
	const tabs = <TabbedNavigation items={ TABS } />;
	const takesFocus = useRef( false );
	// What Your Apps last knew, so its tabs don't come and go while it loads again.
	const hadAny = useRef( SETTINGS.hasAny );
	// With nothing to list, the welcome says more. Replaced, so Back doesn't return to an empty list.
	const leaveList = ( wasRemoved: boolean ) => {
		takesFocus.current = wasRemoved;
		hadAny.current = false;
		window.location.replace( '#/' );
	};

	return (
		<div className="newspack-wizard">
			<HashRouter hashType="slash">
				<Switch>
					{ /* People who aren't administrators see only their own apps. The full list is for administrators. */ }
					{ SETTINGS.isAdmin && (
						<Route path="/connections" render={ () => <Connections tabs={ tabs } onNotice={ onNotice } onEmpty={ leaveList } /> } />
					) }
					<Route
						path="/"
						exact
						render={ () => (
							<YourApps
								tabs={ SETTINGS.isAdmin ? tabs : undefined }
								hadAny={ hadAny }
								takesFocus={ takesFocus }
								onNotice={ onNotice }
							/>
						) }
					/>
					<Redirect to="/" />
				</Switch>
			</HashRouter>
			{ toast &&
				createPortal(
					// Above an open modal, whose overlay sits at 100000.
					<div className="newspack-wizard__snackbar-list" style={ { zIndex: 100001 } }>
						<Snackbar key={ toast.id } onRemove={ () => setToast( null ) }>
							{ toast.message }
						</Snackbar>
					</div>,
					document.body
				) }
		</div>
	);
};

const root = document.getElementById( 'newspack-ai-settings' );
if ( root ) {
	createRoot( root ).render( <App /> );
}
