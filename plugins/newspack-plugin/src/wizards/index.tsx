/**
 * Newspack - Dashboard
 *
 * WP Admin Newspack Dashboard page.
 */

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { createRoot, lazy, Suspense } from '@wordpress/element';
import type { ElementType } from 'react';
// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
import { __experimentalVStack as VStack } from '@wordpress/components';

/**
 * Internal dependencies
 */
import * as Components from '../../packages/components/src';
import '../shared/js/public-path';

const pageParam = new URLSearchParams( window.location.search ).get( 'page' ) ?? '';
const rootElement = document.getElementById( pageParam );

// `ElementType` defaults its props to `any`. A no-props `ComponentType` would be exact, but the
// `withWizard` wrappers below are typed as requiring the props the HOC injects, though they
// render without any. Typing `withWizard`'s wrapper as omitting those props removes the need.
const components: Record< string, { label: string; component: ElementType } > = {
	/**
	 * `page` param with `newspack-*`.
	 */
	'newspack-dashboard': {
		label: __( 'Dashboard', 'newspack-plugin' ),
		component: lazy( () => import( /* webpackChunkName: "newspack-wizards" */ './newspack/views/dashboard' ) ),
	},
	'newspack-settings': {
		label: __( 'Settings', 'newspack-plugin' ),
		component: lazy( () => import( /* webpackChunkName: "newspack-wizards" */ './newspack/views/settings' ) ),
	},
	'newspack-audience': {
		label: __( 'Audience', 'newspack-plugin' ),
		component: lazy( () => import( /* webpackChunkName: "audience-wizards" */ './audience/views/setup' ) ),
	},
	'newspack-audience-campaigns': {
		label: __( 'Audience Campaigns', 'newspack-plugin' ),
		component: lazy( () => import( /* webpackChunkName: "audience-wizards" */ './audience/views/campaigns' ) ),
	},
	'newspack-audience-access-control': {
		label: __( 'Access Control', 'newspack-plugin' ),
		component: lazy( () => import( /* webpackChunkName: "audience-wizards" */ './audience/views/content-gates' ) ),
	},
	'newspack-audience-donations': {
		label: __( 'Audience Donations', 'newspack-plugin' ),
		component: lazy( () => import( /* webpackChunkName: "audience-wizards" */ './audience/views/donations' ) ),
	},
	'newspack-audience-subscriptions': {
		label: __( 'Audience Subscriptions', 'newspack-plugin' ),
		component: lazy( () => import( /* webpackChunkName: "audience-wizards" */ './audience/views/subscriptions' ) ),
	},
	'newspack-audience-subscription-products': {
		label: __( 'Plans', 'newspack-plugin' ),
		component: lazy( () => import( /* webpackChunkName: "audience-wizards" */ './audience/views/subscription-products' ) ),
	},
	'newspack-audience-pricing-rules': {
		label: __( 'Pricing Rules', 'newspack-plugin' ),
		component: lazy( () => import( /* webpackChunkName: "audience-wizards" */ './audience/views/pricing-rules' ) ),
	},
	'newspack-audience-integrations': {
		label: __( 'Audience Integrations', 'newspack-plugin' ),
		component: lazy( () => import( /* webpackChunkName: "audience-wizards" */ './audience/views/integrations' ) ),
	},
	'newspack-premium-newsletters': {
		label: __( 'Premium newsletters', 'newspack-plugin' ),
		component: lazy( () => import( /* webpackChunkName: "newsletters-wizards" */ './newsletters/views/premium-newsletters' ) ),
	},
} as const;

const AdminPageLoader = () => {
	return (
		<div className="newspack-wizard__loader">
			<VStack alignment="center" spacing={ 2 }>
				<Components.Waiting noMargin />
				<strong>{ __( 'Fetching…', 'newspack-plugin' ) }</strong>
			</VStack>
		</div>
	);
};

const AdminPages = () => {
	const PageComponent = components[ pageParam ].component;
	return (
		<Suspense fallback={ <AdminPageLoader /> }>
			<PageComponent />
		</Suspense>
	);
};

if ( rootElement && pageParam in components ) {
	createRoot( rootElement ).render( <AdminPages /> );
} else {
	// eslint-disable-next-line no-console
	console.error( `${ pageParam } not found!` );
}
