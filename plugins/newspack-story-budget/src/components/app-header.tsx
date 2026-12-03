/**
 * WordPress dependencies.
 */
import { createSlotFill } from '@wordpress/components';

/**
 * External dependencies.
 */
import type { ReactNode } from 'react';

/**
 * Internal dependencies.
 */
import { Page } from 'newspack-components';

const { Slot, Fill } = createSlotFill( 'NewspackAppHeaderActions' );

export const AppHeaderActions = ( { children }: { children: ReactNode } ) => {
	return <Fill>{ children }</Fill>;
};

export interface AppHeaderProps {
	breadcrumbItems?: unknown[];
	subHeaderText?: ReactNode;
	tabbedNavigation?: ReactNode;
	children?: ReactNode;
}

export default ( { breadcrumbItems, subHeaderText, tabbedNavigation, children }: AppHeaderProps ) => {
	return (
		<Page breadcrumbItems={ breadcrumbItems } subTitle={ subHeaderText } actions={ <Slot /> } tabbedNavigation={ tabbedNavigation }>
			{ children }
		</Page>
	);
};
