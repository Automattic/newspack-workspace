<?php
/**
 * Who or what is calling a reader ability.
 *
 * @package Newspack
 */

namespace Newspack\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the actor an audit row and an approval record name.
 *
 * Permission checks always use the current WordPress user. The actor adds
 * what a user ID cannot say: that an agent made the call, and for whom.
 */
final class Actor {
	const PERSON      = 'person';
	const AGENT       = 'agent';
	const APPLICATION = 'application';
	const SYSTEM      = 'system';

	/**
	 * Agent contexts, innermost last.
	 *
	 * @var array[]
	 */
	private static $agents = [];

	/**
	 * Run a callback as an agent, so every ability it calls is recorded as the
	 * agent's call rather than the current user's own.
	 *
	 * @param string   $agent        Agent identifier, e.g. `newspack-inbox/analyzer`.
	 * @param int      $on_behalf_of The person the agent acts for, or 0 for none.
	 * @param callable $callback     The work.
	 * @return mixed What the callback returns.
	 */
	public static function as_agent( string $agent, int $on_behalf_of, callable $callback ) {
		self::$agents[] = [
			'agent'        => $agent,
			'on_behalf_of' => $on_behalf_of > 0 ? $on_behalf_of : null,
		];
		try {
			return $callback();
		} finally {
			array_pop( self::$agents );
		}
	}

	/**
	 * The current actor.
	 *
	 * @return array{type:string,user_id:int,agent:?string,on_behalf_of:?int}
	 */
	public static function current(): array {
		$user_id = get_current_user_id();
		$actor   = [
			'type'         => self::PERSON,
			'user_id'      => $user_id,
			'agent'        => null,
			'on_behalf_of' => null,
		];

		if ( self::$agents ) {
			$context = end( self::$agents );
			return array_merge( $actor, $context, [ 'type' => self::AGENT ] );
		}

		$application = self::application_name( $user_id );
		if ( null !== $application ) {
			return array_merge(
				$actor,
				[
					'type'  => self::APPLICATION,
					'agent' => $application,
				]
			);
		}

		// A command run with --user is that person at the terminal; any other
		// CLI run, cron or anonymous call is the system.
		if ( ! $user_id || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI && ! self::cli_user_given() ) ) {
			$actor['type'] = self::SYSTEM;
		}
		return $actor;
	}

	/**
	 * Whether this WP-CLI command was run with --user.
	 */
	private static function cli_user_given(): bool {
		if ( ! class_exists( '\\WP_CLI' ) || ! method_exists( '\\WP_CLI', 'get_runner' ) ) {
			return false;
		}
		$config = \WP_CLI::get_runner()->config ?? [];
		return ! empty( $config['user'] );
	}

	/**
	 * A short description of the current actor for notes a person reads, such
	 * as an order note: a name, and the agent when one acted.
	 */
	public static function label(): string {
		$actor = self::current();
		$user  = $actor['user_id'] ? get_userdata( $actor['user_id'] ) : false;
		$name  = $user ? $user->display_name : __( 'the system', 'newspack-plugin' );
		if ( self::AGENT === $actor['type'] || self::APPLICATION === $actor['type'] ) {
			/* translators: 1: agent identifier, 2: user name. */
			return sprintf( __( '%1$s, signed in as %2$s', 'newspack-plugin' ), $actor['agent'], $name );
		}
		return $name;
	}

	/**
	 * Whether the current actor is a person acting directly.
	 */
	public static function is_person(): bool {
		return self::PERSON === self::current()['type'];
	}

	/**
	 * The name of the application password authenticating this request, if any.
	 *
	 * An outside client signs in with one; its name is the closest thing the
	 * site has to the client's identity.
	 *
	 * @param int $user_id The current user.
	 */
	private static function application_name( int $user_id ): ?string {
		if ( ! $user_id || ! function_exists( 'rest_get_authenticated_app_password' ) ) {
			return null;
		}
		$uuid = rest_get_authenticated_app_password();
		if ( ! $uuid ) {
			return null;
		}
		$password = \WP_Application_Passwords::get_user_application_password( $user_id, $uuid );
		return mb_substr( 'application:' . ( $password['name'] ?? $uuid ), 0, 100 );
	}
}
