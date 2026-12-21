<?php
/**
 * Newspack site-wide metering allowance.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * One free-view allowance per audience, shared by every content gate.
 *
 * The counts and reset periods live here rather than on each gate, so a reader
 * moving between gated sections draws on one pool and the countdown reports one
 * number. Signed-out and signed-in readers each have their own count and period.
 * Gates keep their own enablement, so a hard wall and a metered gate can coexist
 * against the same pool.
 *
 * A gate can still opt out per audience path by setting its metering `scope` to
 * `gate`, which keys that path's counter by the gate again.
 */
class Site_Meter {
	/**
	 * Option prefix for the site meter settings.
	 */
	const OPTION_PREFIX = 'newspack_site_meter_';

	/**
	 * Option recording that the one-time adoption routine has completed.
	 *
	 * Deliberately outside OPTION_PREFIX. `update_settings()` writes every key of
	 * `get_default_settings()` under that stem, so a setting added later under a
	 * name this flag shared would clear it and re-run adoption over gates that
	 * have already adopted.
	 */
	const ADOPTED_OPTION = 'newspack_content_gate_meter_adopted';

	/**
	 * Scope value: the gate draws on the shared site allowance.
	 */
	const SCOPE_SITE = 'site';

	/**
	 * Scope value: the gate keeps its own allowance and counter.
	 */
	const SCOPE_GATE = 'gate';

	/**
	 * Audience: readers metered by the signed-out allowance.
	 */
	const AUDIENCE_ANONYMOUS = 'anonymous';

	/**
	 * Audience: readers metered by the signed-in allowance.
	 */
	const AUDIENCE_REGISTERED = 'registered';

	/**
	 * The audiences with an allowance and a countdown banner of their own. Each names
	 * its settings here: `<audience>_count` and `<audience>_period`.
	 */
	const AUDIENCES = [ self::AUDIENCE_ANONYMOUS, self::AUDIENCE_REGISTERED ];

	/**
	 * Option holding one reset period for both audiences. Read-only: it stands in for
	 * an audience's period on sites that have not saved one per audience.
	 */
	const SHARED_PERIOD_OPTION = self::OPTION_PREFIX . 'period';

	/**
	 * Counter key for the shared allowance.
	 *
	 * Substituted for the gate ID in `metering-<key>` (localStorage) and
	 * `np_content_metering_<key>` (user meta). It cannot collide with a gate ID
	 * because post IDs are numeric.
	 */
	const METER_KEY = 'site';

	/**
	 * The counter key for this site's shared allowance.
	 *
	 * User meta is network-wide and a path-based network shares one localStorage
	 * origin, so on multisite the bare key would let a reader's views on one site
	 * spend the allowance every other site configured for itself.
	 *
	 * @return string Counter key.
	 */
	public static function get_shared_meter_key(): string {
		return is_multisite() ? self::METER_KEY . '-' . get_current_blog_id() : self::METER_KEY;
	}

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		add_action( 'admin_init', [ __CLASS__, 'maybe_adopt_on_admin_init' ] );
	}

	/**
	 * Run adoption for an admin pageload.
	 *
	 * `admin_init` also fires on admin-ajax.php and admin-post.php, which serve
	 * `nopriv` actions and any reader's session, so without the capability check a
	 * visitor would get to choose when the migration runs — and on the sites this
	 * feature targets, readers self-register as users, which is why a bare login
	 * check is not enough. The wizard's REST callbacks sit behind
	 * `api_permissions_check` and call {@see self::maybe_adopt_gate_settings()}
	 * directly, so they are unaffected by this guard.
	 *
	 * @return void
	 */
	public static function maybe_adopt_on_admin_init(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		self::maybe_adopt_gate_settings();
	}

	/**
	 * Get all settings with their default values.
	 *
	 * @return array{anonymous_count: int, registered_count: int, anonymous_period: string, registered_period: string} Default site meter settings.
	 */
	public static function get_default_settings(): array {
		return [
			'anonymous_count'   => 1,
			'registered_count'  => 1,
			'anonymous_period'  => 'month',
			'registered_period' => 'month',
		];
	}

	/**
	 * Get the site meter settings.
	 *
	 * @return array{anonymous_count: int, registered_count: int, anonymous_period: string, registered_period: string} Site meter settings.
	 */
	public static function get_settings(): array {
		$settings = self::get_default_settings();
		foreach ( $settings as $setting_key => $value ) {
			$settings[ $setting_key ] = self::read_setting( $setting_key, $value );
		}
		return $settings;
	}

	/**
	 * Read one setting from its option.
	 *
	 * @param string     $key           A key of get_default_settings().
	 * @param int|string $default_value The setting's default.
	 *
	 * @return int|string The sanitized setting.
	 */
	private static function read_setting( string $key, int|string $default_value ): int|string {
		if ( self::is_period_key( $key ) ) {
			$default_value = get_option( self::SHARED_PERIOD_OPTION, $default_value );
		}
		return self::sanitize_setting( $key, get_option( self::OPTION_PREFIX . $key, $default_value ) );
	}

	/**
	 * Whether a setting is a reset period rather than a count.
	 *
	 * @param string $key The setting key.
	 *
	 * @return bool
	 */
	private static function is_period_key( string $key ): bool {
		return str_ends_with( $key, '_period' );
	}

	/**
	 * Get one site meter setting.
	 *
	 * Separate from `get_settings()` so that callers wanting the whole set are typed
	 * to receive an array and nothing else; only this per-key entry point can be
	 * asked for a key that does not exist, so only it reports one.
	 *
	 * @param string $key The setting key.
	 *
	 * @return int|string|\WP_Error The setting, or an error for an unknown key.
	 */
	public static function get_setting( string $key ): int|string|\WP_Error {
		$defaults = self::get_default_settings();
		if ( ! isset( $defaults[ $key ] ) ) {
			return self::unknown_setting_error( $key );
		}
		return self::read_setting( $key, $defaults[ $key ] );
	}

	/**
	 * Sanitize a setting.
	 *
	 * @param string $key   The setting key.
	 * @param mixed  $value The setting value.
	 *
	 * @return int|string|\WP_Error The sanitized value, or an error for an unknown key.
	 */
	public static function sanitize_setting( string $key, mixed $value ): int|string|\WP_Error {
		$defaults = self::get_default_settings();
		if ( ! isset( $defaults[ $key ] ) ) {
			return self::unknown_setting_error( $key );
		}
		if ( self::is_period_key( $key ) ) {
			return in_array( $value, [ 'week', 'month' ], true ) ? $value : $defaults[ $key ];
		}
		// Floor at 0: a negative count would read back through absint() as a positive allowance.
		return max( 0, intval( $value ) );
	}

	/**
	 * The error both settings entry points return for a key that does not exist.
	 *
	 * One channel for one condition: a caller that handles the error from either
	 * entry point handles it from both.
	 *
	 * @param string $key The unknown setting key.
	 *
	 * @return \WP_Error
	 */
	private static function unknown_setting_error( string $key ): \WP_Error {
		return new \WP_Error(
			'newspack_site_meter_invalid_setting',
			// translators: %s is the setting key.
			sprintf( __( 'Invalid setting key: %s.', 'newspack-plugin' ), $key )
		);
	}

	/**
	 * Update the site meter settings.
	 *
	 * @param array $settings New settings, keyed as in get_default_settings().
	 *
	 * @return array{anonymous_count: int, registered_count: int, anonymous_period: string, registered_period: string}|\WP_Error Updated settings, or an error if a write fails.
	 */
	public static function update_settings( array $settings ): array|\WP_Error {
		$current = self::get_settings();
		foreach ( $settings as $key => $value ) {
			if ( ! isset( $current[ $key ] ) ) {
				continue;
			}
			$sanitized = self::sanitize_setting( $key, $value );
			// Skip only when the row itself already holds the value. A value that merely
			// equals the default has no row, and a save with no row is not a save:
			// adoption seeds absent options, so it would replace this one later.
			if ( $sanitized === $current[ $key ] && null !== get_option( self::OPTION_PREFIX . $key, null ) ) {
				continue;
			}
			// A value reported but never written shows the publisher a save that did not happen.
			if ( ! update_option( self::OPTION_PREFIX . $key, $sanitized ) ) {
				return new \WP_Error(
					'newspack_site_meter_update_failed',
					__( 'Failed to update the site meter settings.', 'newspack-plugin' ),
					[ 'status' => 500 ]
				);
			}
			$current[ $key ] = $sanitized;
		}
		return $current;
	}

	/**
	 * Sanitize a metering scope value.
	 *
	 * Anything other than an explicit opt-out resolves to the shared allowance, so
	 * gates saved before this setting existed adopt it. The one-time adoption
	 * routine stamps `gate` on the gates that must keep their own counter.
	 *
	 * @param mixed $scope The scope value.
	 *
	 * @return string Either SCOPE_SITE or SCOPE_GATE.
	 */
	public static function sanitize_scope( mixed $scope ): string {
		return self::SCOPE_GATE === $scope ? self::SCOPE_GATE : self::SCOPE_SITE;
	}

	/**
	 * Which audience's allowance governs a reader.
	 *
	 * The shared counters are already split by reader state - signed-out views live
	 * in localStorage, signed-in views in user meta - so the allowance is chosen the
	 * same way. Selecting it by audience path instead would let a signed-out reader
	 * spend the signed-in allowance on one gate and be locked out by the smaller
	 * signed-out allowance on the next.
	 *
	 * @param bool $is_logged_in Whether to evaluate for a logged-in reader.
	 *
	 * @return string One of AUDIENCES.
	 */
	public static function audience_for_reader( bool $is_logged_in ): string {
		return $is_logged_in ? self::AUDIENCE_REGISTERED : self::AUDIENCE_ANONYMOUS;
	}

	/**
	 * Whether the one-time adoption routine has completed.
	 *
	 * Until it has, the shared allowance has never been written and its defaults are
	 * not the publisher's configuration, so gates must keep reading their own.
	 *
	 * @return bool Whether adoption has completed.
	 */
	public static function has_adopted(): bool {
		return (bool) get_option( self::ADOPTED_OPTION );
	}

	/**
	 * Seed the site meter from existing gates, once per site.
	 *
	 * Sites upgrading into a shared meter must not have their allowances change
	 * under them. Two cases:
	 *
	 * - Each audience of readers is served one distinct allowance: adopt it as the
	 *   site meter. Signed-out and signed-in allowances are adopted independently, so
	 *   a site metering 3 free views a week before its registration wall and 5 a month
	 *   before its paywall keeps both.
	 * - Readers of one audience are served allowances that disagree: keep the site
	 *   defaults and stamp the metering paths as `gate`, preserving each one's own
	 *   counter. Publishers reconcile from the UI when they choose to.
	 *
	 * Only published gates get a vote. An unpublished gate enforces nothing, and letting
	 * one pin the whole site would ship the feature inert over a configuration no reader
	 * has ever met.
	 *
	 * @return void
	 */
	public static function maybe_adopt_gate_settings(): void {
		// Runs on every admin request, so a site without gating must not pay for the query below.
		if ( ! Content_Gate::is_newspack_feature_enabled() ) {
			return;
		}

		if ( self::has_adopted() ) {
			return;
		}

		// Access still belongs to Woo Memberships until a site cuts over, and its
		// gates live under another post type, so running now would spend the one
		// adoption run on a site whose gating this vote cannot see. Deferred, it
		// runs on the first admin request after the migration deactivates
		// Memberships, when the Access Control gates are the ones in force.
		if ( Memberships::is_active() ) {
			return;
		}

		// Access Control gates only; legacy Woo Memberships gates keep their per-gate
		// counters regardless. Clause filters stay suppressed, the get_posts() default:
		// this vote sets the site's allowance once and permanently, and a gate hidden
		// from it would serve an allowance it never granted. `pre_get_posts` fires
		// either way, so this narrows the exposure rather than removing it.
		$gates = get_posts(
			[
				'post_type'      => Content_Gate::GATE_CPT,
				'post_status'    => array_keys( get_post_stati() ),
				'posts_per_page' => -1, // phpcs:ignore WordPressVIPMinimum.Performance.NoPaging -- Content-gate CPT; config-scale.
				'fields'         => 'ids',
			]
		);

		// Only a published gate enforces anything, so only a published gate votes; a
		// dormant one is still stamped below if publishing it would change what it grants.
		// Newsletter gates are excluded for a different reason: `Content_Gate::get_gates()`
		// hides them, so no publisher can see or reconcile one, and they keep their own
		// allowance rather than deciding the site's.
		$dormant    = [];
		$enforcing  = [];
		$newsletter = [];
		foreach ( $gates as $gate_id ) {
			if ( (bool) get_post_meta( $gate_id, 'is_newsletter', true ) ) {
				$newsletter[] = $gate_id;
				continue;
			}
			if ( 'publish' !== get_post_status( $gate_id ) ) {
				$dormant[] = $gate_id;
				continue;
			}
			$enforcing[] = $gate_id;
		}

		// The distinct values each setting was voted for.
		$votes = array_fill_keys( array_keys( self::get_default_settings() ), [] );
		foreach ( $enforcing as $gate_id ) {
			foreach ( self::get_reader_configs( $gate_id ) as $audience => $configs ) {
				foreach ( $configs as $config ) {
					$votes[ "{$audience}_count" ][ $config['count'] ]   = $config['count'];
					$votes[ "{$audience}_period" ][ $config['period'] ] = $config['period'];
				}
			}
		}

		// A daily reset is still accepted on a gate but cannot be held here, and would be
		// rewritten to monthly on the way in.
		$periods_representable = empty( array_diff( $votes['anonymous_period'] + $votes['registered_period'], [ 'week', 'month' ] ) );

		$agrees = $periods_representable && max( array_map( 'count', $votes ) ) <= 1;

		$adopted_settings = self::get_default_settings();
		if ( $agrees ) {
			foreach ( array_filter( $votes ) as $setting_key => $values ) {
				$adopted_settings[ $setting_key ] = reset( $values );
			}
		}
		// A period saved for both audiences is a publisher's save too, and outranks the vote.
		$shared_period = get_option( self::SHARED_PERIOD_OPTION, null );
		if ( null !== $shared_period ) {
			$adopted_settings['anonymous_period']  = $shared_period;
			$adopted_settings['registered_period'] = $shared_period;
		}

		// One writer, first write wins, per key. A value already stored is a
		// publisher's save — configuration the vote may not replace — so every key is
		// written with add_option(), which loses to an existing row. That guarantee is
		// only as strong as add_option()'s duplicate check: the check is skipped when
		// this request has already cached the key as absent, and the INSERT behind it
		// overwrites on a duplicate key, so the cache is dropped first to force a real
		// existence check. What remains is the check-to-insert gap of one statement.
		wp_cache_delete( 'notoptions', 'options' );
		foreach ( $adopted_settings as $setting_key => $value ) {
			add_option( self::OPTION_PREFIX . $setting_key, self::sanitize_setting( $setting_key, $value ) );
		}

		// A write that did not stick leaves its option absent. Bail before the pins:
		// they compare gates against the stored meter, so pinning here would judge
		// them against a value the vote never wrote — and a pin, once stamped, is not
		// retried away. Left unmarked, the next request retries the whole vote.
		foreach ( array_keys( self::get_default_settings() ) as $setting_key ) {
			if ( null === get_option( self::OPTION_PREFIX . $setting_key, null ) ) {
				return;
			}
		}

		if ( $agrees ) {
			// Enforcing gates included: the stored meter is not always the vote — a
			// value saved before adoption ran outranks it — and a published gate whose
			// grant differs from what was stored must keep that grant.
			foreach ( array_merge( $enforcing, $dormant ) as $gate_id ) {
				self::pin_differing_paths( $gate_id );
			}
		} else {
			foreach ( array_merge( $enforcing, $dormant ) as $gate_id ) {
				self::pin_gate_to_own_meter( $gate_id );
			}
		}

		foreach ( $newsletter as $gate_id ) {
			self::pin_gate_to_own_meter( $gate_id );
		}

		self::mark_adopted();
	}

	/**
	 * Stamp only the paths of a gate that would grant something else on the shared meter.
	 *
	 * Judged and applied per path. Pinning a whole gate because one of its paths
	 * disagrees would give the agreeing path a private counter as well as the shared
	 * one, so a reader could spend an allowance on the shared pool and then a second
	 * allowance of the same size on that gate: the multiplication a shared meter
	 * exists to remove.
	 *
	 * @param int $gate_id Gate ID.
	 *
	 * @return void
	 */
	private static function pin_differing_paths( int $gate_id ): void {
		$site  = self::get_settings();
		$paths = self::get_gate_paths( $gate_id );

		foreach ( self::get_path_audiences( $gate_id ) as $path_key => $audiences ) {
			$config = self::get_path_config( $paths[ $path_key ] );
			if ( null === $config ) {
				continue;
			}
			$differs = false;
			foreach ( $audiences as $audience ) {
				if ( $config['count'] !== $site[ "{$audience}_count" ] || $config['period'] !== $site[ "{$audience}_period" ] ) {
					$differs = true;
				}
			}
			if ( $differs ) {
				self::pin_path( $gate_id, $path_key );
			}
		}
	}

	/**
	 * Record that adoption has completed.
	 *
	 * Written after the work rather than before it: a run that dies part-way would
	 * otherwise leave the gates it never reached on the shared allowance with no
	 * retry. Adoption is idempotent, so the cost of that ordering is a rare repeat
	 * run rather than a half-migrated site.
	 *
	 * @return void
	 */
	private static function mark_adopted(): void {
		update_option( self::ADOPTED_OPTION, 1 );
	}

	/**
	 * Get the metered allowance each audience of readers is served by a gate.
	 *
	 * Mirrors how the allowance is resolved at runtime. Signed-out readers are governed
	 * by the registration wall when it is active and fall through to the paywall when it
	 * is not. Signed-in readers are governed by the paywall, including on a wall
	 * requiring a verification they have not completed: that reader is held, not
	 * metered, so the wall imposes no signed-in allowance to reconcile.
	 *
	 * Only paths that actually meter are returned: a disabled meter imposes no allowance,
	 * so it cannot conflict with another gate's.
	 *
	 * @param int $gate_id Gate ID.
	 *
	 * @return array{anonymous: array[], registered: array[]} Allowances as `[ 'count' => int, 'period' => string ]`.
	 */
	private static function get_reader_configs( int $gate_id ): array {
		$paths   = self::get_gate_paths( $gate_id );
		$configs = array_fill_keys( self::AUDIENCES, [] );

		foreach ( self::get_path_audiences( $gate_id ) as $path_key => $audiences ) {
			$config = self::get_path_config( $paths[ $path_key ] );
			if ( null === $config ) {
				continue;
			}
			foreach ( $audiences as $audience ) {
				$configs[ $audience ][] = $config;
			}
		}

		return $configs;
	}

	/**
	 * A gate's two audience paths, keyed as `get_path_audiences()` keys them.
	 *
	 * @param int $gate_id Gate ID.
	 *
	 * @return array{registration: array, custom_access: array} The paths' settings.
	 */
	private static function get_gate_paths( int $gate_id ): array {
		return [
			'registration'  => Content_Gate::get_registration_settings( $gate_id ),
			'custom_access' => Content_Gate::get_custom_access_settings( $gate_id ),
		];
	}

	/**
	 * Which audiences each access path governs.
	 *
	 * The single source of truth for the mapping the vote and the per-path pinning
	 * both need. A path can govern both audiences, so this returns a list rather than
	 * one: with no registration wall the paywall governs signed-out readers as well as
	 * signed-in ones.
	 *
	 * A wall requiring verification holds an unverified signed-in reader, but never
	 * meters them: `Metering::is_logged_in_metering_allowed()` bails on that state
	 * before it reads a counter, so the wall's signed-in allowance is not served to
	 * anyone. A vote from it would make a wall that agrees with its own paywall read
	 * as a site-wide conflict, and adoption would answer by pinning every gate.
	 *
	 * @param int $gate_id Gate ID.
	 *
	 * @return array{registration: string[], custom_access: string[]} Members of AUDIENCES per path.
	 */
	private static function get_path_audiences( int $gate_id ): array {
		$paths     = self::get_gate_paths( $gate_id );
		$audiences = [
			'registration'  => [],
			'custom_access' => [],
		];

		if ( $paths['registration']['active'] ) {
			$audiences['registration'][] = self::AUDIENCE_ANONYMOUS;
		} elseif ( $paths['custom_access']['active'] ) {
			$audiences['custom_access'][] = self::AUDIENCE_ANONYMOUS;
		}

		if ( $paths['custom_access']['active'] ) {
			$audiences['custom_access'][] = self::AUDIENCE_REGISTERED;
		}

		return $audiences;
	}

	/**
	 * Get the allowance an audience path imposes, if it meters at all.
	 *
	 * @param array|null $path An audience path's settings, or null when none applies.
	 *
	 * @return array|null `[ 'count' => int, 'period' => string ]`, or null when the path does not meter.
	 */
	private static function get_path_config( ?array $path ): ?array {
		if ( null === $path || empty( $path['metering']['enabled'] ) ) {
			return null;
		}
		return [
			'count'  => absint( $path['metering']['count'] ),
			'period' => $path['metering']['period'],
		];
	}

	/**
	 * Stamp every metering path of a gate as using its own allowance.
	 *
	 * For gates the site meter cannot speak for at all: the conflict case, where the
	 * meter keeps its defaults, and premium newsletter gates, which no publisher-facing
	 * surface can show. Where the meter does hold the publisher's configuration, use
	 * {@see self::pin_differing_paths()} so an agreeing path stays on the shared pool.
	 *
	 * @param int $gate_id Gate ID.
	 *
	 * @return void
	 */
	private static function pin_gate_to_own_meter( int $gate_id ): void {
		self::pin_path( $gate_id, 'registration' );
		self::pin_path( $gate_id, 'custom_access' );
	}

	/**
	 * Stamp one audience path as using its own allowance.
	 *
	 * Only a path that meters is stamped. Pinning a path whose meter is off would
	 * hand the publisher a per-gate counter they never asked for the day they turn
	 * that meter on.
	 *
	 * @param int    $gate_id  Gate ID.
	 * @param string $path_key Either `registration` or `custom_access`.
	 *
	 * @return void
	 */
	private static function pin_path( int $gate_id, string $path_key ): void {
		$path = self::get_gate_paths( $gate_id )[ $path_key ];
		if ( ! $path['active'] || empty( $path['metering']['enabled'] ) ) {
			return;
		}
		$path['metering']['scope'] = self::SCOPE_GATE;
		if ( 'registration' === $path_key ) {
			Content_Gate::update_registration_settings( $gate_id, [ 'metering' => $path['metering'] ] );
			return;
		}
		Content_Gate::update_custom_access_settings( $gate_id, [ 'metering' => $path['metering'] ] );
	}
}
