import { SnackbarList } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

import { Page, formatCount } from 'newspack-components';
import { isBundledMode } from './admin-globals';
import { HeaderCountContext } from './components/header-count';
import { HeaderActionsProvider, useHeaderActionsValue } from './header-actions-context';
import PageHeader, { ActionButtons } from './page-header';

import type { ComponentType, ReactElement, ReactNode } from 'react';

interface AppProps {
	label: string;
	Screen: ComponentType< { label?: string } >;
}

function ShellNotices(): ReactElement | null {
	const notices = useSelect( select => select( noticesStore ).getNotices(), [] );
	const { removeNotice } = useDispatch( noticesStore );
	const snackbarNotices = notices.filter( notice => notice.type === 'snackbar' );

	if ( ! snackbarNotices.length ) {
		return null;
	}

	return <SnackbarList className="newspack-newsletters-admin__notices" notices={ snackbarNotices } onRemove={ removeNotice } />;
}

function StandalonePage( { label, children }: { label: string; children: ReactNode } ): ReactElement {
	const actions = useHeaderActionsValue();
	const [ count, setCount ] = useState< number | null >( null );

	return (
		<HeaderCountContext.Provider value={ setCount }>
			<Page
				className="newspack-newsletters-admin__page"
				showIcon={ false }
				breadcrumbItems={ [
					{ label: __( 'Newsletters', 'newspack-newsletters' ) },
					{
						label,
						count: count || undefined,
						countLabel: count
							? sprintf(
									/* translators: %s: number of items in the list. */
									_n( '%s item', '%s items', count, 'newspack-newsletters' ),
									formatCount( count )
							  )
							: undefined,
					},
				] }
				actions={ actions.length > 0 && <ActionButtons actions={ actions } /> }
			>
				{ children }
			</Page>
		</HeaderCountContext.Provider>
	);
}

export default function App( { label, Screen }: AppProps ): ReactElement {
	const main = (
		<main className="newspack-newsletters-admin__main">
			<Screen label={ label } />
		</main>
	);

	return (
		<HeaderActionsProvider>
			<div className="newspack-newsletters-admin">
				{ isBundledMode() ? (
					// Bundled: newspack-plugin's admin-header <Page> renders the canonical <h1>.
					<>
						<PageHeader />
						{ main }
					</>
				) : (
					<StandalonePage label={ label }>{ main }</StandalonePage>
				) }
				<ShellNotices />
			</div>
		</HeaderActionsProvider>
	);
}
