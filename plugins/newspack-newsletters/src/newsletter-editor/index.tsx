/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { useSelect, useDispatch } from '@wordpress/data';
import { Fragment, useEffect, useState } from '@wordpress/element';
import { PluginDocumentSettingPanel, PluginSidebar, PluginSidebarMoreMenuItem, PluginPostStatusInfo } from '@wordpress/editor';
import { registerPlugin } from '@wordpress/plugins';
import { styles } from '@wordpress/icons';
// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
import { __experimentalVStack as VStack } from '@wordpress/components';

/**
 * Internal dependencies
 */
import InitModal from '../components/init-modal';
import { getServiceProvider } from '../service-providers';
import Layout from './layout/';
import Sidebar from './sidebar/';
import ApplyCampaignDefaults from './campaign-defaults';
import Testing from './testing/';
import { Styling, ApplyStyling } from './styling/';
import { PublicSettings } from './public';
import registerEditorPlugin from './editor/';
import withApiHandler from '../components/with-api-handler';
import { registerStore, fetchNewsletterData, useNewsletterDataError } from './store';
import { isLayoutEditor, isSupportedESP } from './utils';
import { isManualProvider } from '../utils/service-provider';
import CampaignLink from './campaign-link';
import './debug-send';
import type { NewsletterMeta } from '../service-providers/types';

/** Shape of a store fetch/sync error, as recorded via `updateNewsletterDataError()`. */
interface NewsletterDataError {
	message?: string;
}

registerStore();
// Skip the editor subplugin (which mounts the send button) for layouts.
if ( ! isLayoutEditor() ) {
	registerEditorPlugin();
}

interface NewsletterEditProps {
	apiFetchWithErrorHandling: ( params: { path: string; method?: string } ) => Promise< { valid: boolean; auth_url: string } >;
	setInFlightForAsync: ( value?: boolean ) => void;
	inFlight?: boolean;
}

function NewsletterEdit( { apiFetchWithErrorHandling, setInFlightForAsync, inFlight }: NewsletterEditProps ) {
	const { layoutId, postId } = useSelect( select => {
		const { getCurrentPostId, getEditedPostAttribute } = select( 'core/editor' ) as {
			getCurrentPostId: () => number;
			getEditedPostAttribute: ( attribute: string ) => NewsletterMeta;
		};
		const meta = getEditedPostAttribute( 'meta' );
		return {
			layoutId: meta.template_id,
			postId: getCurrentPostId(),
		};
	} );
	// `is_service_provider_configured` is typed `boolean` in the shared window-global
	// declaration (src/newspack-newsletters-globals.d.ts), but is compared against the
	// string '1' here (and typed as `string` locally in sidebar/send-to.tsx) — the
	// runtime value appears to actually be a string; widened here to match.
	const isServiceProviderConfigured = window?.newspack_newsletters_data?.is_service_provider_configured as string | boolean | undefined;
	// InitModal is non-dismissible; skip the auto-show for layouts since
	// they don't need an ESP (preview-to-email goes through `wp_mail`).
	const [ shouldDisplaySettings, setShouldDisplaySettings ] = useState( ! isLayoutEditor() && isServiceProviderConfigured !== '1' );
	const [ testEmail, setTestEmail ] = useState( window?.newspack_newsletters_data?.user_test_emails?.join( ',' ) || '' );
	const [ isConnected, setIsConnected ] = useState< boolean | null >( null );
	const [ oauthUrl, setOauthUrl ] = useState< string | null >( null );
	const newsletterDataError = useNewsletterDataError();
	const savePost = useDispatch( 'core/editor' ).savePost;
	const { createNotice, removeNotice } = useDispatch( 'core/notices' );
	const { name: serviceProviderName, hasOauth } = getServiceProvider();

	const verifyToken = () => {
		if ( isSupportedESP() && hasOauth ) {
			const params = {
				path: `/newspack-newsletters/v1/${ serviceProviderName }/verify_token`,
				method: 'GET',
			};
			setInFlightForAsync();
			apiFetchWithErrorHandling( params ).then( async response => {
				if ( false === isConnected && true === response.valid ) {
					savePost();
				}
				setOauthUrl( response.auth_url );
				setIsConnected( response.valid );
			} );
		}
	};

	useEffect( () => {
		// Layouts have no ESP campaign — skip to avoid noisy 404s.
		if ( isSupportedESP() && ! isLayoutEditor() ) {
			fetchNewsletterData( postId );
		}
	}, [] );

	useEffect( () => {
		if ( ! isConnected && hasOauth ) {
			verifyToken();
		} else {
			setIsConnected( true );
		}
	}, [ serviceProviderName ] );

	// Handle error messages from retrieve/sync requests with connected ESP.
	useEffect( () => {
		if ( newsletterDataError ) {
			const dataError = newsletterDataError as NewsletterDataError;
			createNotice( 'error', dataError?.message || __( 'Error communicating with service provider.', 'newspack-newsletters' ), {
				id: 'newspack-newsletters-newsletter-data-error',
				isDismissible: true,
			} );
		} else {
			removeNotice( 'newspack-newsletters-newsletter-data-error' );
		}
	}, [ newsletterDataError ] );

	const isLayout = isLayoutEditor();
	// Layouts work without an ESP (wp_mail preview, provider-agnostic styling).
	if ( ! isLayout && ! isSupportedESP() ) {
		return null;
	}
	// Layouts ARE templates, so skip the layout-picker branch.
	const isDisplayingInitModal = shouldDisplaySettings || ( ! isLayout && -1 === layoutId );
	const stylingId = 'newspack-newsletters-styling';
	const stylingTitle = isLayout ? __( 'Layout Global Styles', 'newspack-newsletters' ) : __( 'Newsletter Global Styles', 'newspack-newsletters' );

	return isDisplayingInitModal ? (
		<InitModal shouldDisplaySettings={ shouldDisplaySettings } onSetupStatus={ setShouldDisplaySettings } />
	) : (
		<Fragment>
			<PluginSidebar name={ stylingId } icon={ styles } title={ stylingTitle }>
				<Styling />
			</PluginSidebar>
			<PluginSidebarMoreMenuItem target={ stylingId } icon={ styles }>
				{ stylingTitle }
			</PluginSidebarMoreMenuItem>

			{ /* On WP 7.2+ Visibility is a core Summary panel field instead, see Newspack_Newsletters_Editor::register_entity_fields(). */ }
			{ ! isLayout && ! window.newspack_newsletters_data?.uses_entity_fields && (
				<PluginPostStatusInfo>{ isConnected && <PublicSettings /> }</PluginPostStatusInfo>
			) }

			{ ! isLayout && isSupportedESP() && ! isManualProvider() && <ApplyCampaignDefaults /> }

			{ ! isLayout && isSupportedESP() && ! isManualProvider() && (
				<PluginDocumentSettingPanel name="newsletters-settings-panel" title={ __( 'Newsletter Campaign', 'newspack-newsletters' ) }>
					<VStack spacing={ 4 }>
						<Sidebar inFlight={ inFlight } isConnected={ isConnected } oauthUrl={ oauthUrl } onAuthorize={ verifyToken } />
						<CampaignLink />
					</VStack>
				</PluginDocumentSettingPanel>
			) }

			{ /* Newsletters need ESP for the per-provider /test route.
			   Layouts hit a wp_mail-based endpoint, no ESP gate needed. */ }
			{ ( isLayout || ( isSupportedESP() && ! isManualProvider() ) ) && (
				<PluginDocumentSettingPanel name="newsletters-testing-panel" title={ __( 'Testing', 'newspack-newsletters' ) }>
					<Testing testEmail={ testEmail } onChangeEmail={ setTestEmail } disabled={ ! isLayout && ! isConnected } />
				</PluginDocumentSettingPanel>
			) }

			{ ! isLayout && (
				<PluginDocumentSettingPanel name="newsletters-layout-panel" title={ __( 'Layout', 'newspack-newsletters' ) }>
					<Layout />
				</PluginDocumentSettingPanel>
			) }

			{ /* Renders nothing; pushes styling meta into the canvas via DOM
			   side effects. Kept for layouts so the canvas reflects edits. */ }
			<ApplyStyling />
		</Fragment>
	);
}

registerPlugin( 'newspack-newsletters-sidebar', {
	render: withApiHandler()( NewsletterEdit ),
	icon: undefined,
} );
