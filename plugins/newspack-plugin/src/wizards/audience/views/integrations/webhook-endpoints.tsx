/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { useState, useEffect, useRef } from '@wordpress/element';
import { useCopyToClipboard } from '@wordpress/compose';
import { speak } from '@wordpress/a11y';
import { Button, TextControl } from '@wordpress/components';
import { Badge, Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import type { IntegrationWebhook } from './constants';

// How long the button says "Copied" before it offers to copy again.
const COPIED_FOR_MS = 2000;

/**
 * One endpoint: what it is for, the URL to give the platform, and what a
 * request to it looks like, as far as the integration documented it.
 *
 * @param props          Props.
 * @param props.endpoint The endpoint.
 */
const Endpoint = ( { endpoint }: { endpoint: IntegrationWebhook } ) => {
	const [ hasCopied, setHasCopied ] = useState( false );
	const resetTimer = useRef< ReturnType< typeof setTimeout > >();

	useEffect( () => () => clearTimeout( resetTimer.current ), [] );

	const copyRef = useCopyToClipboard< HTMLButtonElement >( endpoint.url, () => {
		setHasCopied( true );
		// The button's new text is not announced on its own.
		speak( __( 'Copied the URL to the clipboard.', 'newspack-plugin' ) );
		clearTimeout( resetTimer.current );
		resetTimer.current = setTimeout( () => setHasCopied( false ), COPIED_FOR_MS );
	} );

	const methods = ( endpoint.methods || [] ).join( ', ' );

	return (
		<Stack direction="column" gap="sm" className="newspack-integration-webhook-endpoint">
			<Stack direction="row" align="center" gap="sm">
				<h3 className="newspack-integration-webhook-endpoint__name">{ endpoint.endpoint }</h3>
				{ methods && <Badge intent="none">{ methods }</Badge> }
			</Stack>
			{ endpoint.description && <p className="newspack-integration-webhook-endpoint__description">{ endpoint.description }</p> }
			<Stack direction="row" align="flex-end" gap="sm">
				<TextControl
					className="newspack-integration-webhook-endpoint__url"
					label={ sprintf(
						/* translators: %s: the endpoint the URL belongs to, e.g. "contact-updated". */
						__( 'URL of %s', 'newspack-plugin' ),
						endpoint.endpoint
					) }
					hideLabelFromVision
					value={ endpoint.url }
					onChange={ () => {} }
					readOnly
					onFocus={ ( event: React.FocusEvent< HTMLInputElement > ) => event.target.select() }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				<Button
					ref={ copyRef }
					variant="secondary"
					// Several endpoints mean several buttons; each is named for its own URL.
					aria-label={ sprintf(
						/* translators: %s: the endpoint whose URL the button copies, e.g. "contact-updated". */
						__( 'Copy the URL of %s', 'newspack-plugin' ),
						endpoint.endpoint
					) }
					__next40pxDefaultSize
				>
					{ hasCopied ? __( 'Copied', 'newspack-plugin' ) : __( 'Copy', 'newspack-plugin' ) }
				</Button>
			</Stack>
			{ endpoint.example && (
				<details className="newspack-integration-webhook-endpoint__example">
					<summary>{ __( 'Example payload', 'newspack-plugin' ) }</summary>
					<pre>{ endpoint.example }</pre>
				</details>
			) }
		</Stack>
	);
};

/**
 * The webhook endpoints an integration declared, for its settings page: the
 * URLs a publisher adds to the platform, with what the integration says about
 * each. The requests they receive are on the Logs page.
 *
 * @param props               Props.
 * @param props.integrationId The integration.
 * @param props.endpoints     The endpoints it declared.
 */
export const WebhookEndpoints = ( { integrationId, endpoints }: { integrationId: string; endpoints: IntegrationWebhook[] } ) => {
	if ( ! endpoints.length ) {
		return null;
	}

	return (
		<Stack direction="column" gap="xl" className="newspack-integration-webhook-endpoints">
			{ endpoints.map( endpoint => (
				<Endpoint key={ endpoint.endpoint } endpoint={ endpoint } />
			) ) }
			<div>
				<Button variant="link" href={ `#/settings/${ integrationId }/logs/webhooks` }>
					{ __( 'View received requests', 'newspack-plugin' ) }
				</Button>
			</div>
		</Stack>
	);
};
