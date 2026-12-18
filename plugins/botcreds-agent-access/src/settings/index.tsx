/**
 * WordPress dependencies
 */
import { Snackbar } from '@wordpress/components';
import { createRoot, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * External dependencies
 */
import { Router, TabbedNavigation } from 'newspack-components';

/**
 * Internal dependencies
 */
import Connect from './connect';
import Connections from './connections';
import { SETTINGS } from './data';
import HouseRules from './house-rules';
import Start from './start';
import './style.scss';

const { HashRouter, Redirect, Route, Switch } = Router;

const TABS = [
	{ label: __( 'Connections', 'botcreds-agent-access' ), path: '/', exact: true },
	{ label: __( 'House Rules', 'botcreds-agent-access' ), path: '/house-rules' },
];

const App = () => {
	const [ toast, setToast ] = useState< { id: number; message: string } | null >( null );
	// A new id each time, so the same message shows and is read out again.
	const onNotice = ( message: string ) => setToast( { id: Date.now(), message } );
	const tabs = <TabbedNavigation items={ TABS } />;

	return (
		<div className="newspack-wizard newspack-ai">
			<HashRouter hashType="slash">
				<Switch>
					<Route path="/start" component={ Start } />
					<Route
						path="/connect/:app?/:job?"
						render={ ( { match }: { match: { params: { app?: string; job?: string } } } ) => (
							<Connect app={ match.params.app } job={ match.params.job } onNotice={ onNotice } />
						) }
					/>
					{ SETTINGS.isAdmin && <Route path="/house-rules" render={ () => <HouseRules tabs={ tabs } onNotice={ onNotice } /> } /> }
					{ SETTINGS.isAdmin && <Route path="/" exact render={ () => <Connections tabs={ tabs } onNotice={ onNotice } /> } /> }
					{ /* People who aren't administrators connect their own app. The list and rules are for administrators. */ }
					<Redirect to={ SETTINGS.isAdmin ? '/' : '/start' } />
				</Switch>
			</HashRouter>
			<div className="newspack-ai__toast">
				{ toast && (
					<Snackbar key={ toast.id } onRemove={ () => setToast( null ) }>
						{ toast.message }
					</Snackbar>
				) }
			</div>
		</div>
	);
};

const root = document.getElementById( 'newspack-ai-settings' );
if ( root ) {
	createRoot( root ).render( <App /> );
}
