<?php
/**
 * A reader ability: a WP_Ability that carries Newspack's three contracts.
 *
 * @package Newspack
 */

namespace Newspack\Abilities;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Every reader ability is an instance of this class, so the contracts hold
 * whoever calls it: the Subscribers screens, the Inbox or an agent. They live
 * here rather than in a caller because a caller can be bypassed and the
 * ability object cannot. Core's REST run endpoint checks permissions before
 * execute(), so a refusal there is not recorded; no ability is on REST yet.
 *
 * - Capabilities: the caller needs the ability's staff tier, or, for an
 *   ability with group scope, must manage the group the input names. A money
 *   ability never admits a group manager.
 * - Approval: a money call carries an approval a person gave for this exact
 *   input and an idempotency key. See Approvals.
 * - Audit: every call writes a row, refusals included. See Audit_Log.
 */
class Ability extends \WP_Ability {
	const CONTROL_APPROVAL_ID     = 'approval_id';
	const CONTROL_IDEMPOTENCY_KEY = 'idempotency_key';

	/**
	 * Core's error code when the execute callback throws.
	 */
	const ERROR_EXCEPTION = 'ability_callback_exception';

	/**
	 * Staff tier: read, account or money.
	 *
	 * @var string
	 */
	protected string $tier = Registry::TIER_READ;

	/**
	 * Decides whether a caller without the staff tier manages the group the
	 * input names. False when the ability has no group scope.
	 *
	 * @var callable|false
	 */
	protected $group_scope = false;

	/**
	 * Resolves the reader and object a call acts on.
	 *
	 * @var callable|null
	 */
	protected $reader = null;

	/**
	 * Money only: what the ability expects to do, pinned at approval time.
	 *
	 * @var callable|null
	 */
	protected $preflight = null;

	/**
	 * What a call changed, for the audit row.
	 *
	 * @var callable|null
	 */
	protected $changes = null;

	/**
	 * Money only: what a call did before the site crashed. See Registry::register().
	 *
	 * @var callable|null
	 */
	protected $recover = null;

	/**
	 * Seconds an approval for this ability stays valid, or null for the default.
	 *
	 * @var int|null
	 */
	protected ?int $approval_ttl = null;

	/**
	 * Per call in progress: whether do_execute() already wrote its audit row.
	 *
	 * @var bool[]
	 */
	private array $calls = [];

	/**
	 * The staff tier.
	 */
	public function get_tier(): string {
		return $this->tier;
	}

	/**
	 * Whether a group manager may call this ability for their own group.
	 */
	public function is_group_scoped(): bool {
		return is_callable( $this->group_scope );
	}

	/**
	 * Approval lifetime for this ability, or null for the default.
	 */
	public function get_approval_ttl(): ?int {
		return $this->approval_ttl;
	}

	/**
	 * Execute, writing an audit row for calls core refuses before do_execute()
	 * runs: invalid input, a failed permission check, or a short-circuit.
	 *
	 * @param mixed $input Input.
	 * @return mixed|WP_Error
	 */
	public function execute( $input = null ) {
		$this->calls[] = false;
		try {
			$result = parent::execute( $input );
			if ( ! end( $this->calls ) ) {
				$clean = is_array( $input ) ? $this->strip_control_keys( $input ) : [];
				Audit_Log::insert(
					$this->row(
						$clean,
						[
							'outcome'    => is_wp_error( $result ) ? Audit_Log::OUTCOME_REFUSED : Audit_Log::OUTCOME_OK,
							'error_code' => is_wp_error( $result ) ? $result->get_error_code() : 'short_circuited',
						]
					)
				);
			}
			return $result;
		} finally {
			array_pop( $this->calls );
		}
	}

	/**
	 * The staff tier, or group management for a group-scoped ability. A
	 * registered permission_callback and core's permission filter run after,
	 * and can only narrow this.
	 *
	 * @param mixed $input Input.
	 * @return bool|WP_Error
	 */
	public function check_permissions( $input = null ) {
		$input   = is_array( $input ) ? $this->strip_control_keys( $input ) : [];
		$allowed = current_user_can( Registry::tier_cap( $this->tier ) );
		if ( ! $allowed && $this->is_group_scoped() && Registry::TIER_MONEY !== $this->tier ) {
			$allowed = (bool) call_user_func( $this->group_scope, $input, get_current_user_id() );
		}
		if ( ! $allowed ) {
			return false;
		}
		return parent::check_permissions( $input );
	}

	/**
	 * Run the call under the approval contract and record it.
	 *
	 * @param mixed $input Input, validated and permitted.
	 * @return mixed|WP_Error
	 */
	protected function do_execute( $input = null ) {
		$this->calls[ array_key_last( $this->calls ) ] = true;
		$input = is_array( $input ) ? $input : [];
		// The callback, the preflight and the approval hash all see one form.
		$clean = $this->canonical_input( $input );

		if ( Registry::TIER_MONEY === $this->tier ) {
			return $this->execute_money( $input, $clean );
		}

		if ( Registry::TIER_READ === $this->tier ) {
			// A lookup changes nothing, so its row is written once, after it ran,
			// and an unrecorded lookup hands back nothing.
			$result = parent::do_execute( $clean );
			// Core withholds a result that breaks the output schema only after
			// this returns, so the row has to say so here. Core validates again;
			// this check is the one that keeps the row honest.
			$valid = is_wp_error( $result ) ? true : $this->validate_output( $result );
			if ( is_wp_error( $valid ) ) {
				$result = $valid;
			}
			if ( ! Audit_Log::insert( $this->row( $clean, self::outcome_fields( $result ) ) ) ) {
				return new WP_Error( 'newspack_abilities_audit_unavailable', __( 'This lookup could not be recorded, so its result is withheld.', 'newspack-plugin' ), [ 'status' => 500 ] );
			}
			return $result;
		}

		$log_id = Audit_Log::insert( $this->row( $clean, [ 'outcome' => Audit_Log::OUTCOME_STARTED ] ) );
		if ( ! $log_id ) {
			return self::audit_unavailable();
		}
		return $this->run( $log_id, $clean );
	}

	/**
	 * A money call: answer a reused key from its first call, otherwise require
	 * an approval that covers this input and an unchanged preflight, claim the
	 * key, consume the approval, then run.
	 *
	 * @param array $input Input with control keys.
	 * @param array $clean Input without them.
	 * @return mixed|WP_Error
	 */
	private function execute_money( array $input, array $clean ) {
		$key         = (string) ( $input[ self::CONTROL_IDEMPOTENCY_KEY ] ?? '' );
		$approval_id = (string) ( $input[ self::CONTROL_APPROVAL_ID ] ?? '' );
		$input_hash  = Approvals::hash( $clean );

		if ( '' === $key ) {
			return $this->refuse( $clean, new WP_Error( 'newspack_abilities_idempotency_key_required', __( 'A money action needs an idempotency key.', 'newspack-plugin' ), [ 'status' => 400 ] ) );
		}

		// Held for as long as the call runs, and released by the database when
		// the request dies. So whoever gets it knows the key's call is over.
		$key_lock = $this->key_lock_name( $key );
		if ( ! self::acquire_lock( $key_lock ) ) {
			return $this->refuse( $clean, self::in_progress( null !== Audit_Log::find_by_key( $this->get_name(), $key ) ), $approval_id );
		}
		try {
			$prior = Audit_Log::find_by_key( $this->get_name(), $key );
			return $prior ? $this->replay( $clean, $prior, $input_hash ) : $this->execute_new_money_call( $key, $approval_id, $input_hash, $clean );
		} finally {
			self::release_lock( $key_lock );
		}
	}

	/**
	 * A money call whose key is new, run when no other is running on its reader.
	 *
	 * @param string $key         Idempotency key.
	 * @param string $approval_id Approval the call presents.
	 * @param string $input_hash  Hash of the input without control keys.
	 * @param array  $clean       Input without control keys.
	 * @return mixed|WP_Error
	 */
	private function execute_new_money_call( string $key, string $approval_id, string $input_hash, array $clean ) {
		// Two approved calls on one reader, each checked against what was left
		// before either ran, would both pass and both move money. One money call
		// per reader at a time makes the second see what the first changed.
		$lock = $this->money_lock_name( $clean );
		if ( ! self::acquire_lock( $lock ) ) {
			return $this->refuse( $clean, new WP_Error( 'newspack_abilities_reader_busy', __( 'Another money action on this reader is running. Try again in a moment.', 'newspack-plugin' ), [ 'status' => 409 ] ), $approval_id );
		}
		try {
			return $this->execute_money_locked( $key, $approval_id, $input_hash, $clean );
		} finally {
			self::release_lock( $lock );
		}
	}

	/**
	 * The money call, run while it holds its reader's lock.
	 *
	 * @param string $key         Idempotency key.
	 * @param string $approval_id Approval the call presents.
	 * @param string $input_hash  Hash of the input without control keys.
	 * @param array  $clean       Input without control keys.
	 * @return mixed|WP_Error
	 */
	private function execute_money_locked( string $key, string $approval_id, string $input_hash, array $clean ) {
		if ( '' === $approval_id ) {
			return $this->refuse( $clean, new WP_Error( 'newspack_abilities_approval_required', __( 'A money action needs an approval from a person. Ask a person with store access to approve this exact input, then call again with approval_id.', 'newspack-plugin' ), [ 'status' => 403 ] ) );
		}
		$approval = Approvals::verify( $this->get_name(), $approval_id, $input_hash );
		if ( is_wp_error( $approval ) ) {
			return $this->refuse( $clean, $approval, $approval_id );
		}

		$expectation = $this->run_preflight( $clean );
		if ( is_wp_error( $expectation ) ) {
			return $this->refuse( $clean, $expectation, $approval_id );
		}
		if ( Schema::canonical_json( $expectation ) !== $approval['expectation'] ) {
			return $this->refuse(
				$clean,
				new WP_Error(
					'newspack_abilities_expectation_changed',
					__( 'Something changed since this action was approved, such as the amount left to refund. Review it and approve it again.', 'newspack-plugin' ),
					[ 'status' => 409 ]
				),
				$approval_id
			);
		}

		$log_id = Audit_Log::insert(
			$this->row(
				$clean,
				[
					'outcome'         => Audit_Log::OUTCOME_STARTED,
					'approval_id'     => $approval_id,
					'idempotency_key' => $key,
					'input_hash'      => $input_hash,
					'changes'         => [],
				]
			)
		);
		if ( ! $log_id ) {
			// Another call claimed the key between the lookup and this insert,
			// or the table is unavailable. Either way nothing may run.
			return $this->refuse( $clean, self::in_progress( false ), $approval_id );
		}
		if ( ! Approvals::consume( $approval_id, $log_id ) ) {
			$refusal = new WP_Error( 'newspack_abilities_approval_invalid', __( 'This approval was used by another call.', 'newspack-plugin' ), [ 'status' => 403 ] );
			Audit_Log::finish(
				$log_id,
				[
					'outcome'    => Audit_Log::OUTCOME_REFUSED,
					'error_code' => $refusal->get_error_code(),
				]
			);
			return $refusal;
		}
		return Money_Call::track( $log_id, fn() => $this->run( $log_id, $clean ) );
	}

	/**
	 * Run the execute callback and finish the call's audit row.
	 *
	 * @param int   $log_id The started row.
	 * @param array $clean  Input without control keys.
	 * @return mixed|WP_Error
	 */
	private function run( int $log_id, array $clean ) {
		$result = parent::do_execute( $clean );
		$fields = $this->result_fields( $clean, $result );
		if ( self::ERROR_EXCEPTION === ( $fields['error_code'] ?? '' ) ) {
			// Keep what a money call noted, so that a repeat can say what it did.
			unset( $fields['changes'] );
		}
		// A call that creates what it acts on, such as a grant, names it only in
		// its result, or in its error when it kept or found one to review, so the
		// row is pointed at it now.
		$named = is_wp_error( $result ) ? $result->get_error_data() : $result;
		$named = is_array( $named ) ? array_filter( array_intersect_key( $named, array_flip( [ 'subscription_id', 'membership_id' ] ) ) ) : [];
		if ( $named && null === $this->resolve_reader( $clean )['object_id'] ) {
			$fields['object_type'] = isset( $named['subscription_id'] ) ? 'subscription' : 'membership';
			$fields['object_id']   = (int) ( $named['subscription_id'] ?? $named['membership_id'] );
		}
		Audit_Log::finish( $log_id, $fields );
		return $result;
	}

	/**
	 * The columns that finish a call's row.
	 *
	 * @param array $clean  Input without control keys.
	 * @param mixed $result What the call returned.
	 */
	private function result_fields( array $clean, $result ): array {
		$fields = self::outcome_fields( $result );
		if ( ! is_wp_error( $result ) ) {
			$fields['output']  = $result;
			$fields['changes'] = is_callable( $this->changes ) ? call_user_func( $this->changes, $clean, $result ) : null;
		}
		return $fields;
	}

	/**
	 * Settle the row of a call that crashed, from what it did. The caller holds
	 * the key's lock.
	 *
	 * @param array $clean Input without control keys.
	 * @param array $prior The row the call left.
	 * @return array|WP_Error The settled row, or why it can't be settled.
	 */
	private function recover( array $clean, array $prior ) {
		$progress = json_decode( (string) $prior['changes'], true );
		if ( ! is_array( $progress ) || ! is_callable( $this->recover ) ) {
			return Money_Call::crashed();
		}
		try {
			$result = call_user_func( $this->recover, $clean, (int) $prior['id'], $progress ) ?? Money_Call::never_ran();
		} catch ( \Throwable $e ) {
			$result = Money_Call::crashed();
		}
		if ( is_wp_error( $result ) && Money_Call::crashed()->get_error_code() === $result->get_error_code() ) {
			return $result;
		}
		// A call can outlive its lock, when its database connection drops while
		// it waits for the gateway. It then either noted something new, which
		// stops this write, or finds its row closed and can't start a refund or a
		// cancellation.
		$is_settled = Audit_Log::settle( $prior, array_merge( [ 'error_code' => null ], $this->result_fields( $clean, $result ) ) );
		$row        = Audit_Log::find_by_key( $this->get_name(), (string) $prior['idempotency_key'] );
		return $row && ( $is_settled || Audit_Log::OUTCOME_STARTED !== $row['outcome'] ) ? $row : self::in_progress( false );
	}

	/**
	 * Answer a reused idempotency key with the first call's result, without
	 * running anything. A key reused for different input is refused: replaying
	 * would report an action that never happened.
	 *
	 * @param array  $clean      Input without control keys.
	 * @param array  $prior      The audit row that claimed the key.
	 * @param string $input_hash This call's input hash.
	 * @return mixed|WP_Error
	 */
	private function replay( array $clean, array $prior, string $input_hash ) {
		if ( ! hash_equals( (string) $prior['input_hash'], $input_hash ) ) {
			return $this->refuse( $clean, new WP_Error( 'newspack_abilities_idempotency_key_reused', __( 'This idempotency key was used for a different action. Use a new key.', 'newspack-plugin' ), [ 'status' => 409 ] ) );
		}
		if ( Audit_Log::OUTCOME_STARTED === $prior['outcome'] || self::ERROR_EXCEPTION === $prior['error_code'] ) {
			$prior = $this->recover( $clean, $prior );
			if ( is_wp_error( $prior ) ) {
				return $this->refuse( $clean, $prior );
			}
		}
		Audit_Log::insert(
			$this->row(
				$clean,
				[
					'outcome'     => Audit_Log::OUTCOME_REPLAYED,
					'approval_id' => $prior['approval_id'],
					'error_code'  => $prior['error_code'],
				]
			)
		);
		if ( Audit_Log::OUTCOME_OK !== $prior['outcome'] ) {
			$never_ran = Money_Call::never_ran();
			if ( $never_ran->get_error_code() === $prior['error_code'] ) {
				return $never_ran;
			}
			// What the call did before it failed, such as the money it refunded.
			$done = (array) json_decode( (string) $prior['changes'], true );
			return new WP_Error( (string) $prior['error_code'], self::failure_message( $done ), array_merge( $done, [ 'status' => 409 ] ) );
		}
		return json_decode( (string) $prior['output'], true );
	}

	/**
	 * What to tell staff about a call that failed.
	 *
	 * @param array $done What it did before it failed.
	 */
	private static function failure_message( array $done ): string {
		if ( ! empty( $done['refunded'] ) && false === ( $done['cancelled'] ?? null ) ) {
			return empty( $done['gatewayRefund'] )
				? __( 'The refund was recorded, but the subscription was not canceled. Cancel it separately.', 'newspack-plugin' )
				: __( 'The money was returned, but the subscription was not canceled. Cancel it separately.', 'newspack-plugin' );
		}
		return __( 'This action already ran under this key and failed, possibly after money moved. Check the order notes before trying again with a new key and a new approval.', 'newspack-plugin' );
	}

	/**
	 * Record a refusal and return it.
	 *
	 * @param array    $clean       Input without control keys.
	 * @param WP_Error $refusal     Why.
	 * @param string   $approval_id The approval the call presented, if any.
	 */
	private function refuse( array $clean, WP_Error $refusal, string $approval_id = '' ): WP_Error {
		$logged = Audit_Log::insert(
			$this->row(
				$clean,
				[
					'outcome'     => Audit_Log::OUTCOME_REFUSED,
					'error_code'  => $refusal->get_error_code(),
					'approval_id' => '' === $approval_id ? null : $approval_id,
				]
			)
		);
		return $logged ? $refusal : self::audit_unavailable();
	}

	/**
	 * The ability's expectation for this input.
	 *
	 * @param array $input Input without control keys.
	 * @return array|WP_Error
	 */
	public function run_preflight( array $input ) {
		return is_callable( $this->preflight ) ? call_user_func( $this->preflight, $input ) : [];
	}

	/**
	 * Input in the one form an approval, a preflight and a callback all see:
	 * control keys removed, schema defaults filled in, and top-level properties
	 * with a single scalar type cast to that type. So `20` and `"20.0"`, an omitted flag and its
	 * default, are the same request, and `"false"` is false rather than a
	 * non-empty string. Strings stay exactly as validated: a sanitizer would
	 * rewrite a valid address such as `a%41b@` into another one.
	 *
	 * @param array $input Input, validated against the schema.
	 */
	public function canonical_input( array $input ): array {
		$input = $this->strip_control_keys( $input );
		foreach ( $this->get_input_schema()['properties'] ?? [] as $property => $property_schema ) {
			if ( ! array_key_exists( $property, $input ) ) {
				if ( array_key_exists( 'default', $property_schema ) ) {
					$input[ $property ] = $property_schema['default'];
				}
				continue;
			}
			$input[ $property ] = match ( $property_schema['type'] ?? '' ) {
				'number'  => is_numeric( $input[ $property ] ) ? (float) $input[ $property ] : $input[ $property ],
				'integer' => is_numeric( $input[ $property ] ) ? (int) $input[ $property ] : $input[ $property ],
				'boolean' => rest_is_boolean( $input[ $property ] ) ? rest_sanitize_boolean( $input[ $property ] ) : $input[ $property ],
				default   => $input[ $property ],
			};
		}
		return $input;
	}

	/**
	 * The reader and object a call acts on. Never fails: a call on input that
	 * names no reader is still recorded, against reader 0.
	 *
	 * @param array $input Input without control keys.
	 * @return array{user_id:int,object_type:?string,object_id:?int}
	 */
	public function resolve_reader( array $input ): array {
		$reader = [];
		if ( is_callable( $this->reader ) ) {
			try {
				$reader = call_user_func( $this->reader, $input );
			} catch ( \Throwable $e ) {
				$reader = [];
			}
		}
		$reader = is_array( $reader ) ? $reader : [];
		return [
			'user_id'     => (int) ( $reader['user_id'] ?? 0 ),
			'object_type' => isset( $reader['object_type'] ) ? (string) $reader['object_type'] : null,
			'object_id'   => isset( $reader['object_id'] ) ? (int) $reader['object_id'] : null,
		];
	}

	/**
	 * Input without the approval and idempotency keys, which belong to the
	 * call rather than to what it does.
	 *
	 * @param array $input Input.
	 */
	public function strip_control_keys( array $input ): array {
		unset( $input[ self::CONTROL_APPROVAL_ID ], $input[ self::CONTROL_IDEMPOTENCY_KEY ] );
		return $input;
	}

	/**
	 * An audit row for this call.
	 *
	 * @param array $clean  Input without control keys.
	 * @param array $fields Outcome and any other columns.
	 */
	private function row( array $clean, array $fields ): array {
		$actor  = Actor::current();
		$reader = $this->resolve_reader( $clean );
		return array_merge(
			[
				'ability'        => $this->get_name(),
				'tier'           => $this->tier,
				'actor_type'     => $actor['type'],
				'actor_user_id'  => $actor['user_id'],
				'agent'          => $actor['agent'],
				'on_behalf_of'   => $actor['on_behalf_of'],
				'reader_user_id' => $reader['user_id'],
				'object_type'    => $reader['object_type'],
				'object_id'      => $reader['object_id'],
				'input'          => $clean,
			],
			$fields
		);
	}

	/**
	 * The outcome columns for a callback's result. A failure keeps the data
	 * the callback attached to it: a refund that went through before a later
	 * step failed reports the money it moved there, and the row must show it.
	 *
	 * @param mixed $result The callback's result.
	 */
	private static function outcome_fields( $result ): array {
		if ( ! is_wp_error( $result ) ) {
			return [ 'outcome' => Audit_Log::OUTCOME_OK ];
		}
		$data = $result->get_error_data();
		if ( is_array( $data ) ) {
			unset( $data['status'] );
		}
		return [
			'outcome'    => Audit_Log::OUTCOME_ERROR,
			'error_code' => $result->get_error_code(),
			'changes'    => is_array( $data ) && $data ? $data : null,
		];
	}

	/**
	 * The lock a money call holds: its reader's, so every money ability on one
	 * reader takes turns, or its object's when no reader resolves.
	 *
	 * @param array $clean Input without control keys.
	 */
	private function money_lock_name( array $clean ): string {
		$reader = $this->resolve_reader( $clean );
		if ( $reader['user_id'] ) {
			return 'newspack_money_reader_' . $reader['user_id'];
		}
		if ( $reader['object_type'] && $reader['object_id'] ) {
			return 'newspack_money_' . $reader['object_type'] . '_' . $reader['object_id'];
		}
		return 'newspack_money_' . md5( $this->get_name() );
	}

	/**
	 * The lock a money call holds on its idempotency key. Lock names are shared
	 * by every site on the database server, so it includes this site's table. The
	 * table's collation ignores case in a key, so the lock does too.
	 *
	 * @param string $key Idempotency key.
	 */
	private function key_lock_name( string $key ): string {
		return 'newspack_money_key_' . md5( DB_NAME . Audit_Log::get_table_name() . $this->get_name() . strtolower( $key ) );
	}

	/**
	 * Take a database lock, waiting up to ten seconds.
	 *
	 * @param string $name Lock name.
	 */
	private static function acquire_lock( string $name ): bool {
		global $wpdb;
		/**
		 * Seconds a money call waits for another with the same key, and then for
		 * another on the same reader, to finish.
		 *
		 * @param int $seconds Seconds.
		 */
		$wait = max( 0, (int) apply_filters( 'newspack_reader_abilities_money_lock_wait', 10 ) );
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, $wait ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Release a database lock.
	 *
	 * @param string $name Lock name.
	 */
	private static function release_lock( string $name ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The refusal while another call holds the key.
	 *
	 * @param bool $running True when the key's call is known to be running;
	 *                      false when its row could not be written either.
	 */
	private static function in_progress( bool $running ): WP_Error {
		$message = $running
			? __( 'This action is already running under this key.', 'newspack-plugin' )
			: __( 'This action is already running under this key, or could not be recorded. Try again in a moment.', 'newspack-plugin' );
		return new WP_Error( 'newspack_abilities_call_in_progress', $message, [ 'status' => 409 ] );
	}

	/**
	 * The refusal when no audit row can be written: an unrecorded call does
	 * not run.
	 */
	private static function audit_unavailable(): WP_Error {
		return new WP_Error( 'newspack_abilities_audit_unavailable', __( 'This action could not be recorded, so it did not run.', 'newspack-plugin' ), [ 'status' => 500 ] );
	}
}
