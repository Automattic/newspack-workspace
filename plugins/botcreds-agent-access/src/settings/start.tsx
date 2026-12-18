/**
 * WordPress dependencies
 */
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Card, Stack, Text } from '@wordpress/ui';

/**
 * External dependencies
 */
import { Button, Drawer, Grid, Page, StatCard } from 'newspack-components';

/**
 * Internal dependencies
 */
import AppLogo from './app-logo';
import { APPS, AREAS, JOBS, SETTINGS, type AppId, type JobId } from './data';
import JobImage from './job-image';

const CREW: JobId[] = [ 'look', 'revenue', 'build', 'titles' ];
const APP_ORDER: AppId[] = [ 'claude', 'chatgpt' ];
/* translators: %s: an AI app, such as Claude. */
const connectLabel = ( app: AppId ) => sprintf( __( 'Connect %s', 'botcreds-agent-access' ), APPS[ app ] );

const connectUrl = ( app: AppId, job?: JobId ) => `#/connect/${ app }${ job ? `/${ job }` : '' }`;

const ConnectButtons = () => (
	<>
		{ APP_ORDER.map( app => (
			<Button key={ app } __next40pxDefaultSize variant="secondary" icon={ <AppLogo app={ app } size={ 20 } /> } href={ connectUrl( app ) }>
				{ connectLabel( app ) }
			</Button>
		) ) }
	</>
);

// Jobs only an administrator can give, to someone else's connection.
const ADMIN_JOBS: JobId[] = [ 'revenue', 'titles' ];

const Example = ( { job }: { job: JobId } ) => {
	const { ask, say, result, note } = JOBS[ job ];
	return (
		<>
			<Stack direction="column" gap="xs">
				{ /* eslint-disable-next-line jsx-a11y/heading-has-content -- content is supplied via the Text children through @wordpress/ui's render prop. */ }
				<Text variant="heading-sm" render={ <h3 /> } className="newspack-ai__muted">
					{ __( 'You ask', 'botcreds-agent-access' ) }
				</Text>
				<Text variant="heading-lg" render={ <p /> }>
					{ ask }
				</Text>
			</Stack>
			<Stack direction="column" gap="lg">
				<JobImage job={ job } />
				<Text variant="body-lg" render={ <p /> }>
					{ say }
				</Text>
				{ 'stats' in result ? (
					<Grid columns={ 2 } gutter={ 16 } noMargin>
						{ result.stats.map( ( [ label, value ] ) => (
							<StatCard.Root key={ label }>
								<StatCard.Label>{ label }</StatCard.Label>
								<StatCard.Body>
									<StatCard.Value value={ value } />
								</StatCard.Body>
							</StatCard.Root>
						) ) }
					</Grid>
				) : (
					<Card.Root>
						<Card.Content>
							<Stack direction="column" gap="md">
								{ result.heading && (
									// eslint-disable-next-line jsx-a11y/heading-has-content -- content is supplied via the Text children through @wordpress/ui's render prop.
									<Text variant="heading-lg" render={ <h4 /> }>
										{ result.heading }
									</Text>
								) }
								<Stack direction="column" gap="sm" render={ <ul className="newspack-ai__list" /> }>
									{ result.items.map( item => (
										<Text key={ item } variant="body-md" render={ <li /> }>
											{ item }
										</Text>
									) ) }
								</Stack>
							</Stack>
						</Card.Content>
					</Card.Root>
				) }
				<Text variant="body-md" render={ <p /> } className="newspack-ai__muted">
					{ note }
				</Text>
			</Stack>
			{ 'custom' === job && (
				<Stack direction="column" gap="md">
					{ /* eslint-disable-next-line jsx-a11y/heading-has-content -- content is supplied via the Text children through @wordpress/ui's render prop. */ }
					<Text variant="heading-md" render={ <h3 /> }>
						{ __( 'You can give a connection any of these', 'botcreds-agent-access' ) }
					</Text>
					<Stack direction="column" gap="sm" render={ <ul className="newspack-ai__list" /> }>
						{ AREAS.map( ( [ label, help ] ) => (
							<Text key={ label } variant="body-md" render={ <li /> }>
								<strong>{ label }.</strong> { help }
							</Text>
						) ) }
					</Stack>
				</Stack>
			) }
		</>
	);
};

/**
 * The start screen: what a connection is for, with an example of each job.
 */
const Start = () => {
	const [ example, setExample ] = useState< JobId | '' >( '' );
	// The drawer slides out with its last example still in it.
	const [ shown, setShown ] = useState< JobId >( 'look' );
	const open = ( job: JobId ) => {
		setShown( job );
		setExample( job );
	};
	const seeExample = ( job: JobId ) => (
		<Button
			__next40pxDefaultSize
			variant="secondary"
			/* translators: %s: a job, such as Look things up. */
			aria-label={ sprintf( __( 'See an Example: %s', 'botcreds-agent-access' ), JOBS[ job ].title ) }
			onClick={ () => open( job ) }
		>
			{ __( 'See an Example', 'botcreds-agent-access' ) }
		</Button>
	);

	return (
		<Page
			breadcrumbItems={ [
				{ label: __( 'Newspack AI', 'botcreds-agent-access' ), url: SETTINGS.isAdmin ? '#/' : '#/start' },
				{ label: __( 'Add Connection', 'botcreds-agent-access' ) },
			] }
			actions={ [ { type: 'secondary', label: __( 'Your Connection', 'botcreds-agent-access' ), href: '#/connect' } ] }
			subTitle={ __( 'Use Newspack from Claude or ChatGPT.', 'botcreds-agent-access' ) }
		>
			<Stack direction="column" className="newspack-ai__start">
				<Stack direction="column" gap="xl" align="center" className="newspack-ai__intro">
					<h2 className="newspack-ai__title">
						{ __( 'Ask for it.', 'botcreds-agent-access' ) }
						<br />
						{ __( 'See it on your site.', 'botcreds-agent-access' ) }
					</h2>
					<Text variant="body-xl" render={ <p /> } className="newspack-ai__lead">
						{ __(
							'Connect the AI app you already use, pick a job for it, and start asking. You decide what it can do.',
							'botcreds-agent-access'
						) }
					</Text>
					<Stack gap="md" justify="center" wrap="wrap">
						<ConnectButtons />
					</Stack>
				</Stack>
				<Stack direction="column" gap="lg">
					<ul className="newspack-ai__crew">
						{ CREW.map( job => (
							<Card.Root key={ job } render={ <li /> } className="newspack-ai__card">
								<Card.Content
									render={ <Stack direction="column" align="start" justify="space-between" gap="xl" /> }
									className="newspack-ai__card-content"
								>
									<Stack direction="column" gap="lg">
										<JobImage job={ job } />
										<Stack direction="column" gap="xs">
											{ /* eslint-disable-next-line jsx-a11y/heading-has-content -- content is supplied via the Text children through @wordpress/ui's render prop. */ }
											<Text variant="heading-lg" render={ <h3 /> }>
												{ JOBS[ job ].title }
											</Text>
											<Text variant="body-md" render={ <p /> } className="newspack-ai__muted">
												{ JOBS[ job ].description }
											</Text>
											{ ADMIN_JOBS.includes( job ) && (
												<Text variant="body-sm" render={ <p /> } className="newspack-ai__muted">
													{ SETTINGS.isAdmin
														? __( 'You set this one up for someone else’s connection.', 'botcreds-agent-access' )
														: __( 'An administrator sets this one up.', 'botcreds-agent-access' ) }
												</Text>
											) }
										</Stack>
									</Stack>
									{ seeExample( job ) }
								</Card.Content>
							</Card.Root>
						) ) }
					</ul>
					<Card.Root>
						<Card.Content render={ <Stack direction="row" align="center" gap="xl" wrap="wrap" /> }>
							<JobImage job="custom" />
							<Stack direction="column" gap="xs" className="newspack-ai__more-text">
								{ /* eslint-disable-next-line jsx-a11y/heading-has-content -- content is supplied via the Text children through @wordpress/ui's render prop. */ }
								<Text variant="heading-lg" render={ <h3 /> }>
									{ JOBS.custom.title }
								</Text>
								<Text variant="body-md" render={ <p /> } className="newspack-ai__muted">
									{ JOBS.custom.description }
								</Text>
							</Stack>
							{ seeExample( 'custom' ) }
						</Card.Content>
					</Card.Root>
				</Stack>
			</Stack>
			<Drawer.Root isOpen={ !! example } size="large" onRequestClose={ () => setExample( '' ) }>
				<Drawer.Header>
					<Drawer.Title>{ JOBS[ example || shown ].title }</Drawer.Title>
					<Drawer.CloseIcon />
				</Drawer.Header>
				<Drawer.Content gap="xl">
					<Example job={ example || shown } />
				</Drawer.Content>
				<Drawer.Footer>
					<Drawer.Action variant="tertiary" closes>
						{ __( 'Close', 'botcreds-agent-access' ) }
					</Drawer.Action>
					{ APP_ORDER.map( app => (
						<Drawer.Action key={ app } variant="secondary" href={ connectUrl( app, example || shown ) }>
							{ connectLabel( app ) }
						</Drawer.Action>
					) ) }
				</Drawer.Footer>
			</Drawer.Root>
		</Page>
	);
};

export default Start;
