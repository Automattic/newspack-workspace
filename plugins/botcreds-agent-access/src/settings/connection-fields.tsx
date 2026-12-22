/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
import { commentAuthorAvatar } from '@wordpress/icons';
import { Avatar, Stack } from '@wordpress/ui';

/**
 * External dependencies
 */
import { StatusBadge, StatusIndicator } from 'newspack-components';

/**
 * Internal dependencies
 */
import AppLogo from './app-logo';
import { APPS, type Connection } from './data';

export const ConnectionStatus = ( { status }: Pick< Connection, 'status' > ) =>
	'pending' === status ? (
		<StatusBadge status="attention">{ __( 'Needs approval', 'botcreds-agent-access' ) }</StatusBadge>
	) : (
		<StatusBadge status="active">{ __( 'Active', 'botcreds-agent-access' ) }</StatusBadge>
	);

export const ConnectionPerson = ( { person, avatar }: Pick< Connection, 'person' | 'avatar' > ) =>
	avatar ? (
		<Stack gap="sm" align="center">
			<Avatar.Root size="xs" aria-hidden="true" style={ { border: 'none' } }>
				<Avatar.Fallback delay={ 300 } />
				<Avatar.Image src={ avatar } alt="" />
			</Avatar.Root>
			<span>{ person }</span>
		</Stack>
	) : (
		<StatusIndicator icon={ commentAuthorAvatar }>{ person }</StatusIndicator>
	);

export const ConnectionApp = ( { app }: Pick< Connection, 'app' > ) =>
	app ? (
		<Stack gap="sm" align="center">
			{ /* A logo fills its box, so it's drawn smaller than an avatar to look the same size, in the same space. */ }
			<Stack align="center" justify="center" style={ { width: 16 } }>
				<AppLogo app={ app } size={ 12 } />
			</Stack>
			<span>{ APPS[ app ] }</span>
		</Stack>
	) : (
		<>
			<span className="newspack-text-muted" aria-hidden="true">
				—
			</span>
			<span className="screen-reader-text">{ __( 'App not recorded', 'botcreds-agent-access' ) }</span>
		</>
	);
