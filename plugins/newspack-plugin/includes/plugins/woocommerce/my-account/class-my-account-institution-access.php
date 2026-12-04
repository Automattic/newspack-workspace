<?php
/**
 * My Account: access through institutions, on the Subscriptions page.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the institutions that give a reader access through Access Control's
 * institution rule. An institution is listed only while the reader matches it,
 * by the same match the gate makes, so the list agrees with the paywall the
 * reader meets.
 */
class My_Account_Institution_Access {
	/**
	 * Per-request memo of entries, per reader and current user: an IP range matches
	 * only for the current user.
	 *
	 * @var array<string, array[]>
	 */
	private static array $entries_cache = [];

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		// After WooCommerce_My_Account's own filter, which answers without reading the value it is given.
		\add_filter( 'wcs_my_account_redirect_to_single_subscription', [ __CLASS__, 'filter_redirect_to_single_subscription' ], 20 );
	}

	/**
	 * Clear the per-request memo.
	 */
	public static function reset_cache(): void {
		self::$entries_cache = [];
	}

	/**
	 * Whether the Subscriptions page lists institutions: the site uses Newspack's
	 * My Account, whose template renders the list, Access Control's gates are active, and WooCommerce
	 * Memberships, which turns Access Control's gates off, is off.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return version_compare( WooCommerce_My_Account::get_version(), '1.0.0', '>=' )
			&& Content_Gate::is_gating_active()
			&& ! Memberships::is_active();
	}

	/**
	 * Whether an institution gives the reader access.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function user_has_entries( int $user_id ): bool {
		return ! empty( self::get_entries( $user_id ) );
	}

	/**
	 * Keep the Subscriptions page, rather than the reader's only subscription, as the
	 * tab's destination when it also lists institutions.
	 *
	 * @param bool $redirect Whether to send the reader to their only subscription.
	 * @return bool
	 */
	public static function filter_redirect_to_single_subscription( $redirect ) {
		if ( ! $redirect ) {
			return false;
		}
		return ! self::user_has_entries( \get_current_user_id() );
	}

	/**
	 * The institutions named by the institution rules of every published gate with
	 * custom access on.
	 *
	 * @return int[] Institution IDs. A rule that shares its group with another is left
	 *               out: a group grants access only when all its rules pass, so the
	 *               institution alone gives none.
	 */
	private static function get_institution_ids(): array {
		$gates = array_merge(
			Content_Gate::get_gates( Content_Gate::GATE_CPT, 'publish' ),
			Content_Gate::get_gates( Content_Gate::GATE_CPT, 'publish', true )
		);
		$ids   = [];
		foreach ( $gates as $gate ) {
			if ( \is_wp_error( $gate ) || empty( $gate['custom_access']['active'] ) ) {
				continue;
			}
			foreach ( Access_Rules::normalize_rules( (array) ( $gate['custom_access']['access_rules'] ?? [] ) ) as $group ) {
				$group = array_filter( (array) $group, fn( $rule ) => is_array( $rule ) && isset( $rule['slug'] ) );
				$rule  = reset( $group );
				if ( 1 !== count( $group ) || 'institution' !== $rule['slug'] || ! is_array( $rule['value'] ?? null ) ) {
					continue;
				}
				$ids = array_merge( $ids, array_filter( array_map( 'absint', $rule['value'] ) ) );
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * The institutions that give the reader access now, by name.
	 *
	 * @param int $user_id User ID.
	 * @return array[] {
	 *     @type int    $id    Institution ID.
	 *     @type string $name  Institution name, decoded.
	 *     @type string $match How the reader matches: `email_domain`, `reader_data`,
	 *                         `ip_range`, or an empty string when no single
	 *                         rule matches alone.
	 * }
	 */
	public static function get_entries( int $user_id ): array {
		$cache_key = $user_id . '|' . \get_current_user_id();
		if ( isset( self::$entries_cache[ $cache_key ] ) ) {
			return self::$entries_cache[ $cache_key ];
		}
		self::$entries_cache[ $cache_key ] = [];
		if ( ! $user_id || ! self::is_enabled() ) {
			return [];
		}
		$institution_ids = self::get_institution_ids();
		if ( empty( $institution_ids ) ) {
			return [];
		}

		$institutions = Institution::get_cached_institutions();
		$entries      = [];
		foreach ( Institution::get_matching_ids_for_user( $user_id, $institution_ids ) as $institution_id ) {
			$entries[] = [
				'id'    => $institution_id,
				'name'  => Institution::get_decoded_name( $institution_id ),
				'match' => self::get_match( $user_id, (array) ( $institutions[ $institution_id ] ?? [] ) ),
			];
		}
		usort( $entries, fn( $a, $b ) => strnatcasecmp( $a['name'], $b['name'] ) );

		self::$entries_cache[ $cache_key ] = $entries;
		return $entries;
	}

	/**
	 * Which of an institution's rules the reader matches, preferring those that hold
	 * wherever the reader is: the email domain, then reader data, then the network.
	 *
	 * @param int   $user_id User ID.
	 * @param array $rules   The institution's rules.
	 * @return string The rule's key, or an empty string when none matches alone.
	 */
	private static function get_match( int $user_id, array $rules ): string {
		foreach ( [ 'email_domain', 'reader_data', 'ip_range' ] as $key ) {
			if ( ! empty( $rules[ $key ] ) && Institution::user_matches_institution( $user_id, [ $key => $rules[ $key ] ] ) ) {
				return $key;
			}
		}
		return '';
	}

	/**
	 * Render the institutions as cards, in the subscription cards' pattern.
	 *
	 * @param int $user_id User ID.
	 */
	public static function render_section( int $user_id ): void {
		$entries = self::get_entries( $user_id );
		if ( empty( $entries ) ) {
			return;
		}
		$meta_by_match = [
			'email_domain' => __( 'Through your email address', 'newspack-plugin' ),
			'reader_data'  => __( 'Through your account details', 'newspack-plugin' ),
			/* translators: "their" is the institution named on the card. */
			'ip_range'     => __( "While you're on their network", 'newspack-plugin' ),
		];
		?>
		<section class="newspack-my-account__subscriptions newspack-my-account__subscriptions--institutions">
			<h2><?php esc_html_e( 'Institutional access', 'newspack-plugin' ); ?></h2>
			<div class="newspack-ui__stack newspack-ui__stack--vertical newspack-ui__stack--gap-3 newspack-my-account__subscription-list">
				<?php
				foreach ( $entries as $entry ) :
					My_Account_Subscriptions::render_card(
						[
							'title'        => esc_html( $entry['name'] ),
							'status'       => 'active',
							'status_label' => __( 'Active', 'newspack-plugin' ),
							'meta'         => [ esc_html( $meta_by_match[ $entry['match'] ] ?? '' ) ],
						]
					);
				endforeach;
				?>
			</div>
		</section>
		<?php
	}
}
My_Account_Institution_Access::init();
