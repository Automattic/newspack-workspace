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
 * whoever calls it: the Subscribers screens, the Inbox, core's REST run
 * endpoint or an agent. They live here rather than in a caller because a
 * caller can be bypassed and the ability object cannot.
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
	 * Staff tier: read, account or money.
	 *
	 * @var string
	 */
	protected $tier = Registry::TIER_READ;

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
	 * What a successful call changed, for the audit row.
	 *
	 * @var callable|null
	 */
	protected $changes = null;

	/**
	 * Seconds an approval for this ability stays valid, or null for the default.
	 *
	 * @var int|null
	 */
	protected $approval_ttl = null;

	/**
	 * Per call in progress: whether do_execute() already wrote its audit row.
	 *
	 * @var bool[]
	 */
	private $calls = [];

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
		$clean = $this->strip_control_keys( $input );

		if ( Registry::TIER_MONEY === $this->tier ) {
			return $this->execute_money( $input, $clean );
		}

		$log_id = Audit_Log::insert( $this->row( $clean, [ 'outcome' => Audit_Log::OUTCOME_STARTED ] ) );
		if ( ! $log_id ) {
			return self::audit_unavailable();
		}
		return $this->run( $log_id, $clean );
	}

	/**
	 * A money call: replay a finished key, otherwise require an approval that
	 * covers this input and an unchanged preflight, claim the key, consume the
	 * approval, then run.
	 *
	 * @param array $input Input with control keys.
	 * @param array $clean Input without them.
	 * @return mixed|WP_Error
	 */
	private function execute_money( array $input, array $clean ) {
		$key         = (string) ( $input[ self::CONTROL_IDEMPOTENCY_KEY ] ?? '' );
		$approval_id = (string) ( $input[ self::CONTROL_APPROVAL_ID ] ?? '' );

		if ( '' === $key ) {
			return $this->refuse( $clean, new WP_Error( 'newspack_abilities_idempotency_key_required', __( 'A money action needs an idempotency key.', 'newspack-plugin' ), [ 'status' => 400 ] ) );
		}

		$prior = Audit_Log::find_by_key( $this->get_name(), $key );
		if ( $prior ) {
			return $this->replay( $clean, $prior );
		}

		if ( '' === $approval_id ) {
			return $this->refuse( $clean, new WP_Error( 'newspack_abilities_approval_required', __( 'A money action needs an approval from a person.', 'newspack-plugin' ), [ 'status' => 403 ] ) );
		}
		$approval = Approvals::verify( $this->get_name(), $approval_id, $clean );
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
				]
			)
		);
		if ( ! $log_id ) {
			// The key was claimed between the lookup and this insert, or the
			// table is unavailable. Either way nothing may run.
			return new WP_Error( 'newspack_abilities_call_in_progress', __( 'This action is already running or could not be recorded. Try again in a moment.', 'newspack-plugin' ), [ 'status' => 409 ] );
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
		return $this->run( $log_id, $clean );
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
		if ( is_wp_error( $result ) ) {
			Audit_Log::finish(
				$log_id,
				[
					'outcome'    => Audit_Log::OUTCOME_ERROR,
					'error_code' => $result->get_error_code(),
				]
			);
			return $result;
		}
		Audit_Log::finish(
			$log_id,
			[
				'outcome' => Audit_Log::OUTCOME_OK,
				'output'  => $result,
				'changes' => is_callable( $this->changes ) ? call_user_func( $this->changes, $clean, $result ) : null,
			]
		);
		return $result;
	}

	/**
	 * Answer a reused idempotency key with the first call's result, without
	 * running anything.
	 *
	 * @param array $clean Input without control keys.
	 * @param array $prior The audit row that claimed the key.
	 * @return mixed|WP_Error
	 */
	private function replay( array $clean, array $prior ) {
		if ( Audit_Log::OUTCOME_STARTED === $prior['outcome'] ) {
			return new WP_Error( 'newspack_abilities_call_in_progress', __( 'This action is already running.', 'newspack-plugin' ), [ 'status' => 409 ] );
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
			return new WP_Error(
				(string) $prior['error_code'],
				__( 'This action already ran under this key and failed. Approve it again to retry.', 'newspack-plugin' ),
				[ 'status' => 409 ]
			);
		}
		return json_decode( (string) $prior['output'], true );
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
	 * The refusal when no audit row can be written: an unrecorded call does
	 * not run.
	 */
	private static function audit_unavailable(): WP_Error {
		return new WP_Error( 'newspack_abilities_audit_unavailable', __( 'This action could not be recorded, so it did not run.', 'newspack-plugin' ), [ 'status' => 500 ] );
	}
}
