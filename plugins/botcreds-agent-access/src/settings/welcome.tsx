/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { Stack, Text } from '@wordpress/ui';

/**
 * External dependencies
 */
import { Button } from 'newspack-components';

/**
 * Internal dependencies
 */
import AppLogo from './app-logo';
import { APP_IDS, APPS, SETTINGS, type AppId } from './data';

/**
 * What someone with nothing connected sees first.
 *
 * @param props           Component props.
 * @param props.onConnect Start connecting an app.
 */
const Welcome = ( { onConnect }: { onConnect: ( app: AppId ) => void } ) => (
	<Stack direction="column" gap="xl" align="center">
		<img src={ `${ SETTINGS.imagesUrl }welcome.svg` } width={ 160 } height={ 120 } alt="" />
		<Stack direction="column" gap="md" align="center" style={ { textAlign: 'center' } }>
			{ /* eslint-disable-next-line jsx-a11y/heading-has-content -- content is supplied via the Text children through @wordpress/ui's render prop. */ }
			<Text variant="heading-2xl" render={ <h2 /> }>
				{ __( 'Ask for it. See it on your site.', 'botcreds-agent-access' ) }
			</Text>
			<Text variant="body-lg" render={ <p /> }>
				{ __(
					'Connect the AI app you already use, pick a job for it and start asking. You decide what it can do.',
					'botcreds-agent-access'
				) }
			</Text>
		</Stack>
		<Stack gap="md" justify="center" wrap="wrap">
			{ APP_IDS.map( app => (
				<Button
					key={ app }
					__next40pxDefaultSize
					variant="secondary"
					icon={ <AppLogo app={ app } size={ 20 } /> }
					onClick={ () => onConnect( app ) }
				>
					{ /* translators: %s: an AI app, such as Claude. */ sprintf( __( 'Connect %s', 'botcreds-agent-access' ), APPS[ app ] ) }
				</Button>
			) ) }
		</Stack>
	</Stack>
);

export default Welcome;
