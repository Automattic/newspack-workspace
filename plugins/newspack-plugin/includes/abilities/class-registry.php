<?php
/**
 * The shared registry of reader abilities.
 *
 * @package Newspack
 */

namespace Newspack\Abilities;

defined( 'ABSPATH' ) || exit;

/**
 * One place where every action on a reader's account is registered, once, as
 * a WordPress ability. The Subscribers screens, the Newspack Inbox and outside
 * agents call the same abilities, so the staff tiers, the approval contract
 * and the audit record hold for all of them.
 *
 * Callers can key on the `newspack-readers` category: it is stable.
 */
final class Registry {
	const CATEGORY = 'newspack-readers';

	const TIER_READ    = 'read';
	const TIER_ACCOUNT = 'account';
	const TIER_MONEY   = 'money';

	/**
	 * Look up a reader's account, orders, subscriptions and access.
	 */
	const CAP_READ = 'newspack_readers_read';

	/**
	 * Change a reader's account and access, without moving money.
	 */
	const CAP_ACCOUNT = 'newspack_readers_account';

	/**
	 * Refund and cancel. Store staff only: a group manager never holds it.
	 */
	const CAP_MONEY = 'newspack_readers_money';

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_filter( 'user_has_cap', [ __CLASS__, 'grant_tier_caps' ], 10, 2 );
		add_action( 'wp_abilities_api_categories_init', [ __CLASS__, 'register_category' ] );
		add_action( 'wp_abilities_api_init', [ __CLASS__, 'register_abilities' ] );
	}

	/**
	 * The capability a tier requires.
	 *
	 * @param string $tier Tier.
	 */
	public static function tier_cap( string $tier ): string {
		$caps = [
			self::TIER_READ    => self::CAP_READ,
			self::TIER_ACCOUNT => self::CAP_ACCOUNT,
			self::TIER_MONEY   => self::CAP_MONEY,
		];
		return $caps[ $tier ] ?? self::CAP_MONEY;
	}

	/**
	 * Default the tier capabilities from the capabilities staff already hold.
	 *
	 * Reading and account changes follow the Subscribers screens: anyone with
	 * `manage_options` or `manage_woocommerce`. Money needs `manage_woocommerce`.
	 * A value stored on a role or user wins, so a role editor can withhold any
	 * tier, the money tier from a support role for instance.
	 *
	 * @param bool[]   $allcaps All capabilities.
	 * @param string[] $caps    Primitive capabilities being checked.
	 * @return bool[]
	 */
	public static function grant_tier_caps( array $allcaps, array $caps ): array {
		foreach ( [ self::CAP_READ, self::CAP_ACCOUNT, self::CAP_MONEY ] as $cap ) {
			if ( isset( $allcaps[ $cap ] ) || ! in_array( $cap, $caps, true ) ) {
				continue;
			}
			$store_staff = ! empty( $allcaps['manage_woocommerce'] );
			if ( self::CAP_MONEY === $cap ) {
				$allcaps[ $cap ] = $store_staff;
			} else {
				$allcaps[ $cap ] = $store_staff || ! empty( $allcaps['manage_options'] );
			}
		}
		return $allcaps;
	}

	/**
	 * Register the category.
	 */
	public static function register_category() {
		if ( wp_has_ability_category( self::CATEGORY ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			[
				'label'       => __( 'Readers', 'newspack-plugin' ),
				'description' => __( 'Look up and act on a reader\'s account, orders, subscriptions and access.', 'newspack-plugin' ),
			]
		);
	}

	/**
	 * Register Newspack's reader abilities, then let extensions add theirs.
	 */
	public static function register_abilities() {
		Order_Abilities::register();
		Subscription_Abilities::register();
		Reader_Abilities::register();
		Access_Abilities::register();

		/**
		 * Fires when reader abilities register. Register more with
		 * Registry::register() here.
		 */
		do_action( 'newspack_reader_abilities_register' );
	}

	/**
	 * Register a reader ability.
	 *
	 * Takes the arguments of wp_register_ability(), minus `category`, plus:
	 * - `tier`: read, account or money.
	 * - `group_scope`: callable( $input, $user_id ): bool, true when the user
	 *   manages the group the input names. Never on a money ability.
	 * - `reader`: callable( $input ): array{user_id, object_type, object_id}.
	 * - `preflight`: money only, callable( $input ): array|WP_Error, what the
	 *   call expects to do, pinned when a person approves it.
	 * - `changes`: callable( $input, $output ): array, what changed.
	 * - `approval_ttl`: seconds an approval stays valid.
	 *
	 * Registering a name twice returns the existing ability.
	 *
	 * @param string $name Ability name, `newspack/<slug>`.
	 * @param array  $args Arguments.
	 * @return Ability|null
	 */
	public static function register( string $name, array $args ): ?Ability {
		if ( wp_has_ability( $name ) ) {
			$existing = wp_get_ability( $name );
			return $existing instanceof Ability ? $existing : null;
		}

		$tier = $args['tier'] ?? self::TIER_READ;
		if ( ! in_array( $tier, [ self::TIER_READ, self::TIER_ACCOUNT, self::TIER_MONEY ], true ) ) {
			_doing_it_wrong( __METHOD__, esc_html( sprintf( 'Unknown tier "%s" for %s.', $tier, $name ) ), esc_html( NEWSPACK_PLUGIN_VERSION ) );
			return null;
		}
		$args['tier'] = $tier;

		// Internal state of the ability object, never a registration argument.
		unset( $args['calls'] );
		if ( isset( $args['approval_ttl'] ) && ! is_numeric( $args['approval_ttl'] ) ) {
			_doing_it_wrong( __METHOD__, esc_html( sprintf( 'approval_ttl for %s must be a number of seconds; the default applies.', $name ) ), esc_html( NEWSPACK_PLUGIN_VERSION ) );
			unset( $args['approval_ttl'] );
		} elseif ( isset( $args['approval_ttl'] ) ) {
			$args['approval_ttl'] = (int) $args['approval_ttl'];
		}

		if ( ! empty( $args['group_scope'] ) && ( self::TIER_MONEY === $tier || ! is_callable( $args['group_scope'] ) ) ) {
			_doing_it_wrong( __METHOD__, esc_html( sprintf( 'Group scope dropped from %s: it must be a callable, and a money ability never admits a group manager.', $name ) ), esc_html( NEWSPACK_PLUGIN_VERSION ) );
			$args['group_scope'] = false;
		}

		$readonly = self::TIER_READ === $tier;
		$args     = array_merge(
			[ 'permission_callback' => '__return_true' ],
			$args,
			[
				'category'      => self::CATEGORY,
				'ability_class' => Ability::class,
			]
		);

		$args['meta']                = $args['meta'] ?? [];
		$args['meta']['annotations'] = array_merge(
			[
				'readonly'    => $readonly,
				// Account changes are destructive too: a revoke ends access and an
				// email change can lock a reader out. A definition may relax it.
				'destructive' => ! $readonly,
				'idempotent'  => $readonly,
			],
			$args['meta']['annotations'] ?? []
		);
		// Off core's REST endpoints unless a definition opts its ability in,
		// with either of the keys core reads.
		$args['meta']['show_in_rest'] = $args['meta']['show_in_rest'] ?? $args['meta']['public'] ?? false;

		// Callers that only read the registration, such as an outside agent,
		// learn the tier and, for money, how to get the call approved.
		$args['meta']['newspack'] = [ 'tier' => $tier ];
		if ( self::TIER_MONEY === $tier ) {
			$args['input_schema']                       = self::with_control_keys( $args['input_schema'] ?? [ 'type' => 'object' ] );
			$args['meta']['newspack']['needs_approval'] = true;
			$args['description']                        = trim( ( $args['description'] ?? '' ) . ' ' . self::approval_note() );
			if ( ! is_callable( $args['preflight'] ?? null ) ) {
				_doing_it_wrong( __METHOD__, esc_html( sprintf( 'Money ability %s has no preflight, so its approvals pin nothing.', $name ) ), esc_html( NEWSPACK_PLUGIN_VERSION ) );
			}
		}
		// A lookup may read no one in particular; a change always acts on someone.
		if ( ! $readonly && ! is_callable( $args['reader'] ?? null ) ) {
			_doing_it_wrong( __METHOD__, esc_html( sprintf( 'Ability %s has no reader callable, so its audit rows name no reader and privacy requests miss them.', $name ) ), esc_html( NEWSPACK_PLUGIN_VERSION ) );
		}

		$ability = wp_register_ability( $name, $args );
		return $ability instanceof Ability ? $ability : null;
	}

	/**
	 * What a money ability's description tells a caller about approvals.
	 */
	public static function approval_note(): string {
		return __( 'Moves money, so it runs only with an approval a person gave for this exact input (approval_id) and an idempotency key the caller keeps (idempotency_key). A call without them is refused and recorded.', 'newspack-plugin' );
	}

	/**
	 * The input property for why staff ended something, which the ability
	 * writes into the note on the record it changes.
	 */
	public static function reason_schema(): array {
		return [
			'type'        => 'string',
			'maxLength'   => 500,
			'description' => 'Why, in a few words. Written into the note on the subscription or membership.',
		];
	}

	/**
	 * A note with the caller's reason appended, when there is one.
	 *
	 * @param string $note  The note.
	 * @param mixed  $reason The `reason` input.
	 */
	public static function note_with_reason( string $note, $reason ): string {
		return \Newspack\Subscribers_Payments::note_with_reason( $note, $reason );
	}

	/**
	 * Add the approval and idempotency keys to a money ability's input schema.
	 *
	 * They are optional in the schema so an approval request validates the
	 * same input the call will carry; the ability refuses a call without them.
	 * `x-newspack-control` marks them for callers that show a schema to a
	 * model, which must neither see nor fill them.
	 *
	 * @param array $schema Input schema.
	 */
	private static function with_control_keys( array $schema ): array {
		$schema['properties'] = $schema['properties'] ?? [];

		$schema['properties'][ Ability::CONTROL_APPROVAL_ID ]     = [
			'type'               => 'string',
			'description'        => 'The approval a person gave for this exact input.',
			'x-newspack-control' => true,
		];
		$schema['properties'][ Ability::CONTROL_IDEMPOTENCY_KEY ] = [
			'type'               => 'string',
			'maxLength'          => 191,
			'description'        => 'A key the caller keeps; a repeated call with it returns the first result instead of running again.',
			'x-newspack-control' => true,
		];
		return $schema;
	}
}
Registry::init();
