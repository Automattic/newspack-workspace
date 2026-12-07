<?php
/**
 * Approval records for money abilities.
 *
 * @package Newspack
 */

namespace Newspack\Abilities;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * A money ability runs only against an approval that a named person gave for
 * that exact input, before it expired, and that no other call has used.
 *
 * The approval also pins what the ability expected at approval time (its
 * preflight: an amount, a currency, an order). If the world moved since, the
 * call is refused, so a deferred approval or an agent caller can never move a
 * different amount than the one the person approved.
 *
 * Agents may request approvals. Only a person approves: the current actor
 * must resolve to a person (see Actor). That holds only if every server-side
 * agent runs its calls inside Actor::as_agent(); an agent that does not is
 * recorded, and allowed, as the person it runs as. That wrapper is the
 * contract for any code that lets a model act.
 */
final class Approvals {
	const TABLE_NAME           = 'newspack_reader_ability_approvals';
	const TABLE_VERSION        = '1.0';
	const TABLE_VERSION_OPTION = '_newspack_reader_ability_approvals_version';

	const STATUS_PENDING  = 'pending';
	const STATUS_APPROVED = 'approved';
	const STATUS_REJECTED = 'rejected';
	const STATUS_CONSUMED = 'consumed';

	/**
	 * Approved, then withdrawn because the call it was given for never spent it.
	 */
	const STATUS_WITHDRAWN = 'withdrawn';

	/**
	 * Default seconds an approval stays valid.
	 */
	const DEFAULT_TTL = 900;

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'maybe_create_table' ] );
	}

	/**
	 * The table name.
	 */
	public static function get_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_NAME;
	}

	/**
	 * Create or update the table.
	 */
	public static function maybe_create_table() {
		Schema::maybe_install(
			self::get_table_name(),
			'id char(36) NOT NULL,
			ability varchar(100) NOT NULL,
			input longtext NOT NULL,
			input_hash char(64) NOT NULL,
			expectation longtext DEFAULT NULL,
			reader_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			requested_by_type varchar(20) NOT NULL,
			requested_by_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			requested_by_agent varchar(100) DEFAULT NULL,
			approver_user_id bigint(20) unsigned DEFAULT NULL,
			status varchar(20) NOT NULL,
			created_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			decided_at datetime DEFAULT NULL,
			consumed_log_id bigint(20) unsigned DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY status_expires (status,expires_at),
			KEY reader (reader_user_id,created_at)',
			self::TABLE_VERSION,
			self::TABLE_VERSION_OPTION
		);
	}

	/**
	 * Ask for approval to run a money ability with this input.
	 *
	 * The caller must be allowed to run the ability; an approval is a second
	 * gate, never a way around the first.
	 *
	 * @param string $name  Ability name.
	 * @param array  $input The input the call will carry, without control keys.
	 * @return array|WP_Error The pending approval record.
	 */
	public static function request( string $name, array $input ) {
		$ability = self::money_ability( $name );
		if ( is_wp_error( $ability ) ) {
			return $ability;
		}
		// The same normalization core applies before a call, so both hash alike.
		$input = $ability->normalize_input( $input );
		if ( is_wp_error( $input ) ) {
			return $input;
		}
		$input = $ability->strip_control_keys( (array) $input );
		$valid = $ability->validate_input( $input );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		if ( true !== $ability->check_permissions( $input ) ) {
			return new WP_Error( 'newspack_abilities_forbidden', __( 'You cannot request this action.', 'newspack-plugin' ), [ 'status' => 403 ] );
		}
		$input       = $ability->canonical_input( $input );
		$expectation = $ability->run_preflight( $input );
		if ( is_wp_error( $expectation ) ) {
			return $expectation;
		}

		/**
		 * Filters how long an approval stays valid, in seconds.
		 *
		 * @param int    $ttl  Seconds.
		 * @param string $name Ability name.
		 */
		$ttl    = (int) apply_filters( 'newspack_reader_ability_approval_ttl', $ability->get_approval_ttl() ?? self::DEFAULT_TTL, $name );
		$actor  = Actor::current();
		$now    = time();
		$record = [
			'id'                   => wp_generate_uuid4(),
			'ability'              => $name,
			'input'                => wp_json_encode( $input ),
			'input_hash'           => self::hash( $input ),
			'expectation'          => Schema::canonical_json( $expectation ),
			'reader_user_id'       => $ability->resolve_reader( $input )['user_id'],
			'requested_by_type'    => $actor['type'],
			'requested_by_user_id' => $actor['user_id'],
			'requested_by_agent'   => $actor['agent'],
			'status'               => self::STATUS_PENDING,
			'created_at'           => gmdate( 'Y-m-d H:i:s', $now ),
			'expires_at'           => gmdate( 'Y-m-d H:i:s', $now + max( 0, $ttl ) ),
		];

		global $wpdb;
		if ( ! Schema::quietly( fn() => $wpdb->insert( self::get_table_name(), $record ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			return new WP_Error( 'newspack_abilities_approval_unavailable', __( 'The approval could not be recorded.', 'newspack-plugin' ), [ 'status' => 500 ] );
		}
		return self::get( $record['id'] );
	}

	/**
	 * Approve a pending request as the current person.
	 *
	 * @param string $id Approval ID.
	 * @return true|WP_Error
	 */
	public static function approve( string $id ) {
		return self::decide( $id, self::STATUS_APPROVED );
	}

	/**
	 * Reject a pending request as the current person.
	 *
	 * @param string $id Approval ID.
	 * @return true|WP_Error
	 */
	public static function reject( string $id ) {
		return self::decide( $id, self::STATUS_REJECTED );
	}

	/**
	 * Request, approve and run in one step, for a person confirming an action
	 * in an admin screen: the click is the approval.
	 *
	 * @param string $name            Ability name.
	 * @param array  $input           Input, without control keys.
	 * @param string $idempotency_key Key the caller keeps for retries.
	 * @return mixed|WP_Error The ability's result.
	 */
	public static function approve_and_run( string $name, array $input, string $idempotency_key ) {
		if ( ! Actor::is_person() ) {
			return self::not_a_person();
		}
		$ability = wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
		$control = [
			Ability::CONTROL_APPROVAL_ID     => '',
			Ability::CONTROL_IDEMPOTENCY_KEY => $idempotency_key,
		];
		// A retried click: the key's first call answers it, and no new approval
		// is created that nothing would spend.
		if ( $ability && Audit_Log::find_by_key( $name, $idempotency_key ) ) {
			return $ability->execute( array_merge( $input, $control ) );
		}
		$approval = self::request( $name, $input );
		if ( is_wp_error( $approval ) ) {
			return $approval;
		}
		$approved = self::approve( $approval['id'] );
		if ( is_wp_error( $approved ) ) {
			return $approved;
		}
		$control[ Ability::CONTROL_APPROVAL_ID ] = $approval['id'];
		try {
			return $ability->execute( array_merge( $input, $control ) );
		} finally {
			// A call refused before it spent the approval must not leave it live.
			self::withdraw( $approval['id'] );
		}
	}

	/**
	 * One approval record.
	 *
	 * @param string $id Approval ID.
	 * @return array|null
	 */
	public static function get( string $id ): ?array {
		global $wpdb;
		$row = Schema::quietly(
			fn() => $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %s', self::get_table_name(), $id ), ARRAY_A ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		);
		return $row ? $row : null;
	}

	/**
	 * Check an approval covers this call. Read-only: nothing is consumed.
	 *
	 * @param string $name        Ability name.
	 * @param string $approval_id Approval ID.
	 * @param string $input_hash  The call's canonical input hash.
	 * @return array|WP_Error The approval record.
	 */
	public static function verify( string $name, string $approval_id, string $input_hash ) {
		$approval = self::get( $approval_id );
		$valid    = $approval
			&& self::STATUS_APPROVED === $approval['status']
			&& $approval['ability'] === $name
			&& hash_equals( $approval['input_hash'], $input_hash )
			&& ! self::is_expired( $approval );
		if ( ! $valid ) {
			return new WP_Error(
				'newspack_abilities_approval_invalid',
				__( 'This action has no valid approval: it was not approved, was approved for something else, has expired or was already used.', 'newspack-plugin' ),
				[ 'status' => 403 ]
			);
		}
		return $approval;
	}

	/**
	 * Mark an approval used. Atomic: of two calls racing on one approval, one
	 * wins.
	 *
	 * @param string $approval_id Approval ID.
	 * @param int    $log_id      The audit row of the call that used it.
	 */
	public static function consume( string $approval_id, int $log_id ): bool {
		global $wpdb;
		$updated = Schema::quietly(
			fn() => $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				self::get_table_name(),
				[
					'status'          => self::STATUS_CONSUMED,
					'consumed_log_id' => $log_id,
				],
				[
					'id'     => $approval_id,
					'status' => self::STATUS_APPROVED,
				]
			)
		);
		return 1 === $updated;
	}

	/**
	 * Withdraw an approved approval nothing spent.
	 *
	 * @param string $approval_id Approval ID.
	 */
	private static function withdraw( string $approval_id ): void {
		global $wpdb;
		Schema::quietly(
			fn() => $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				self::get_table_name(),
				[ 'status' => self::STATUS_WITHDRAWN ],
				[
					'id'     => $approval_id,
					'status' => self::STATUS_APPROVED,
				]
			)
		);
	}

	/**
	 * Remove a reader's data from their approval records, and their link to
	 * them, keeping who requested and approved what, and when. For the
	 * privacy eraser.
	 *
	 * @param int $user_id Reader.
	 * @return int Records redacted.
	 */
	public static function redact_reader( int $user_id ): int {
		global $wpdb;
		return (int) Schema::quietly(
			fn() => $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare( "UPDATE %i SET input = '{}', expectation = NULL, reader_user_id = 0 WHERE reader_user_id = %d", self::get_table_name(), $user_id )
			)
		);
	}

	/**
	 * The hash an approval and a call are matched on.
	 *
	 * @param array $input Input, without control keys.
	 */
	public static function hash( array $input ): string {
		return hash( 'sha256', Schema::canonical_json( $input ) );
	}

	/**
	 * Whether an approval is past its expiry.
	 *
	 * @param array $approval Approval record.
	 */
	private static function is_expired( array $approval ): bool {
		return strtotime( $approval['expires_at'] . ' UTC' ) <= time();
	}

	/**
	 * Record a person's decision on a pending request.
	 *
	 * @param string $id     Approval ID.
	 * @param string $status Approved or rejected.
	 * @return true|WP_Error
	 */
	private static function decide( string $id, string $status ) {
		if ( ! Actor::is_person() ) {
			return self::not_a_person();
		}
		$approval = self::get( $id );
		if ( ! $approval || self::STATUS_PENDING !== $approval['status'] || self::is_expired( $approval ) ) {
			return new WP_Error( 'newspack_abilities_approval_not_pending', __( 'This request is no longer waiting for a decision.', 'newspack-plugin' ), [ 'status' => 409 ] );
		}
		$ability = self::money_ability( $approval['ability'] );
		if ( is_wp_error( $ability ) ) {
			return $ability;
		}
		if ( true !== $ability->check_permissions( json_decode( $approval['input'], true ) ) ) {
			return new WP_Error( 'newspack_abilities_forbidden', __( 'You cannot approve this action.', 'newspack-plugin' ), [ 'status' => 403 ] );
		}

		global $wpdb;
		$updated = Schema::quietly(
			fn() => $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				self::get_table_name(),
				[
					'status'           => $status,
					'approver_user_id' => get_current_user_id(),
					'decided_at'       => current_time( 'mysql', true ),
				],
				[
					'id'     => $id,
					'status' => self::STATUS_PENDING,
				]
			)
		);
		if ( 1 !== $updated ) {
			return new WP_Error( 'newspack_abilities_approval_not_pending', __( 'This request is no longer waiting for a decision.', 'newspack-plugin' ), [ 'status' => 409 ] );
		}
		return true;
	}

	/**
	 * A registered money ability, or the error saying why not.
	 *
	 * @param string $name Ability name.
	 * @return Ability|WP_Error
	 */
	private static function money_ability( string $name ) {
		$ability = wp_has_ability( $name ) ? wp_get_ability( $name ) : null;
		if ( ! $ability instanceof Ability || Registry::TIER_MONEY !== $ability->get_tier() ) {
			return new WP_Error( 'newspack_abilities_not_a_money_ability', __( 'Only money actions take approvals.', 'newspack-plugin' ), [ 'status' => 400 ] );
		}
		return $ability;
	}

	/**
	 * The refusal for an agent or application trying to approve.
	 */
	private static function not_a_person(): WP_Error {
		return new WP_Error( 'newspack_abilities_approver_not_a_person', __( 'Only a person can approve a money action.', 'newspack-plugin' ), [ 'status' => 403 ] );
	}
}
Approvals::init();
