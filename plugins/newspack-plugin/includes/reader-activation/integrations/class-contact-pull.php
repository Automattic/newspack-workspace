<?php
/**
 * Contact Pull class
 *
 * Handles pulling contact data from active integrations,
 * with retry logic via ActionScheduler.
 *
 * @package Newspack
 */

namespace Newspack\Reader_Activation\Integrations;

use Newspack\Reader_Activation\Integration;
use Newspack\Reader_Activation;
use Newspack\Reader_Activation\Integrations;
use Newspack\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Contact Pull Class.
 */
class Contact_Pull {

	/**
	 * Threshold in seconds (24 hours) for synchronous vs async pull.
	 *
	 * If the last pull is older than this, the pull runs synchronously.
	 * Otherwise it is queued for the next cron run.
	 *
	 * @var int
	 */
	const PULL_SYNC_THRESHOLD = 86400;

	/**
	 * AJAX action name for the loopback pull endpoint.
	 *
	 * @var string
	 */
	const AJAX_ACTION = 'newspack_pull_integration';

	/**
	 * Nonce action name for the loopback pull endpoint.
	 *
	 * @var string
	 */
	const NONCE_ACTION = 'newspack_pull_integration_nonce';

	/**
	 * Registration method of a reader created from integration data, such as
	 * a webhook that reports a contact Newspack has no account for.
	 *
	 * @var string
	 */
	const REGISTRATION_METHOD = 'integration-webhook';

	/**
	 * What Sync Activity shows as the trigger of the push that announces such
	 * a reader to the other integrations.
	 *
	 * @var string
	 */
	const NEW_READER_SYNC_CONTEXT = 'Reader created by an integration webhook';

	/**
	 * ActionScheduler hook for retrying a failed integration pull.
	 */
	const RETRY_HOOK = 'newspack_contact_pull_retry';

	/**
	 * Maximum number of retries for a failed integration pull.
	 */
	const MAX_RETRIES = 5;

	/**
	 * Backoff schedule in seconds for integration pull retries.
	 * 30s, 2min, 8min, 30min, 2h.
	 */
	const RETRY_BACKOFF = [ 30, 120, 480, 1800, 7200 ];

	/**
	 * Logger header for Contact Pull messages.
	 *
	 * @var string
	 */
	const LOGGER_HEADER = 'NEWSPACK-CONTACT-PULL';

	/**
	 * Initialize hooks.
	 */
	public static function init_hooks() {
		add_action( 'wp_ajax_' . self::AJAX_ACTION, [ __CLASS__, 'handle_ajax_pull' ] );
		add_action( self::RETRY_HOOK, [ __CLASS__, 'execute_integration_retry' ] );
		add_filter( 'newspack_action_scheduler_hook_labels', [ __CLASS__, 'register_hook_labels' ] );
	}

	/**
	 * Register hook labels for Contact Pull actions.
	 *
	 * @param array $labels Existing labels.
	 * @return array
	 */
	public static function register_hook_labels( $labels ) {
		$labels[ self::RETRY_HOOK ] = __( 'Contact Pull Retry', 'newspack-plugin' );
		return $labels;
	}

	/**
	 * Get the timeout for loopback pull requests.
	 *
	 * @return int Timeout in seconds.
	 */
	private static function get_pull_request_timeout() {
		/**
		 * Newspack Integrations: Filter the max amount of time (in seconds) to allow for a synchronous contact metadata pull request before falling back to async scheduling.
		 */
		return apply_filters( 'newspack_pull_integration_request_timeout', 1 );
	}

	/**
	 * Whether the timestamp is stale (older than PULL_SYNC_THRESHOLD).
	 *
	 * @param int $timestamp Timestamp.
	 * @return bool True if the timestamp is stale.
	 */
	public static function is_stale( $timestamp ) {
		return ( time() - $timestamp ) >= self::PULL_SYNC_THRESHOLD;
	}

	/**
	 * Run synchronous pull for the current user via per-integration loopback requests.
	 *
	 * Each integration is pulled via a blocking wp_remote_post to the AJAX
	 * endpoint. Returns WP_Error if any integration fails, so the caller
	 * can enqueue the user for the next cron batch.
	 *
	 * @param \Newspack\Reader_Activation\Integration[] $integrations Active integrations to pull from. Defaults to all active integrations.
	 * @return true|\WP_Error True if all succeeded, WP_Error with combined messages.
	 */
	public static function pull_sync( $integrations = [] ) {
		if ( empty( $integrations ) ) {
			$integrations = Integrations::get_active_configured_integrations();
		}

		Logger::log( 'Synchronous pull started for user "' . get_current_user_id() . '".', self::LOGGER_HEADER );
		$errors = [];

		foreach ( $integrations as $id => $integration ) {
			// Skip integrations without an (enabled) pull: pausing the inbound
			// toggle stops pulls while the stored incoming-field selection waits
			// for re-enable, and pull-less integrations have nothing to pull from.
			if ( ! $integration->is_pull_enabled() ) {
				continue;
			}

			$selected_fields = $integration->get_enabled_incoming_fields();
			if ( empty( $selected_fields ) ) {
				continue;
			}

			$response = self::fire_pull_request( $id );

			if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
				$error_message = is_wp_error( $response ) ? $response->get_error_message() : 'Unexpected response code: ' . wp_remote_retrieve_response_code( $response );
				Logger::log( 'Loopback pull failed for ' . $id . '. Error: ' . $error_message, self::LOGGER_HEADER );
				$errors[] = sprintf( '[%s] %s', $id, $error_message );
			} else {
				Logger::log( 'Loopback pull succeeded for ' . $id . '.', self::LOGGER_HEADER );
			}
		}

		if ( ! empty( $errors ) ) {
			return new \WP_Error( 'newspack_sync_pull_failed', implode( '; ', $errors ) );
		}

		return true;
	}

	/**
	 * Pull all active integrations for a user.
	 *
	 * @param int      $user_id              WordPress user ID.
	 * @param string[] $skip_integration_ids Optional. IDs of integrations to leave out, such as
	 *                                       those a pending retry will fetch for this reader.
	 * @return true|\WP_Error True if all succeeded or had no contact for the reader, WP_Error with combined messages.
	 */
	public static function pull_all( $user_id, array $skip_integration_ids = [] ) {
		$active_integrations = Integrations::get_active_configured_integrations();
		$errors              = [];

		foreach ( $active_integrations as $integration ) {
			if ( in_array( $integration->get_id(), $skip_integration_ids, true ) ) {
				continue;
			}
			if ( ! $integration->is_pull_enabled() ) {
				continue;
			}
			$selected_fields = $integration->get_enabled_incoming_fields();
			if ( empty( $selected_fields ) ) {
				continue;
			}
			$result = self::pull_single_integration( $user_id, $integration, false, $selected_fields );
			if ( self::is_contact_not_found( $result ) ) {
				Logger::log( sprintf( 'Integration "%s" has no contact for user %d; nothing to pull.', $integration->get_id(), $user_id ), self::LOGGER_HEADER );
				continue;
			}
			if ( is_wp_error( $result ) ) {
				if ( self::is_permanent_pull_error( $result ) ) {
					Logger::log( sprintf( 'Not scheduling pull retries for integration "%s" of user %d — the failure is permanent: %s', $integration->get_id(), $user_id, $result->get_error_message() ), self::LOGGER_HEADER );
				} else {
					self::schedule_integration_retry( $integration->get_id(), $user_id, 0, $result );
				}
				$errors[] = sprintf( '[%s] %s', $integration->get_id(), $result->get_error_message() );
			}
		}

		if ( ! empty( $errors ) ) {
			return new \WP_Error( 'newspack_contact_pull_failed', implode( '; ', $errors ) );
		}

		return true;
	}

	/**
	 * Fire a blocking loopback request to pull data for a single integration.
	 *
	 * @param string $integration_id The integration identifier.
	 * @return array|\WP_Error The response or WP_Error on failure.
	 */
	private static function fire_pull_request( $integration_id ) {
		$url = add_query_arg(
			[
				'action' => self::AJAX_ACTION,
				'nonce'  => wp_create_nonce( self::NONCE_ACTION ),
			],
			admin_url( 'admin-ajax.php' )
		);

		return wp_remote_post(
			$url,
			[
				'timeout'   => self::get_pull_request_timeout(),
				'blocking'  => true,
				'body'      => [ 'integration_id' => $integration_id ],
				'cookies'   => $_COOKIE, // phpcs:ignore
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
			]
		);
	}

	/**
	 * Handle the AJAX loopback request for pulling a single integration.
	 */
	public static function handle_ajax_pull() {
		if ( ! isset( $_REQUEST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( $_REQUEST['nonce'] ), self::NONCE_ACTION ) ) { // phpcs:ignore
			wp_send_json_error( 'Invalid nonce.', 403 );
		}

		$integration_id = isset( $_POST['integration_id'] ) ? sanitize_text_field( $_POST['integration_id'] ) : ''; // phpcs:ignore
		if ( empty( $integration_id ) ) {
			wp_send_json_error( 'Missing integration_id.', 400 );
		}

		$integration = Integrations::get_integration( $integration_id );
		if ( ! $integration || ! Integrations::is_enabled( $integration_id ) ) {
			wp_send_json_error( 'Integration not found or not enabled.', 404 );
		}

		// Defense-in-depth: pull_sync already filters to set-up integrations,
		// but a direct AJAX call could still arrive here for an unconfigured
		// integration. Skip silently with success — "not set up" is a no-op,
		// not an error worth surfacing to the loopback caller.
		if ( ! $integration->is_set_up() ) {
			wp_send_json_success();
		}

		// Same defense-in-depth for a paused or pull-less integration.
		if ( ! $integration->is_pull_enabled() ) {
			wp_send_json_success();
		}

		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			wp_send_json_error( 'No user context.', 403 );
		}

		$result = self::pull_single_integration( $user_id, $integration );

		// No contact is nothing to pull, not a failure: answering one would
		// queue the reader for a batch pull that finds no contact either.
		if ( is_wp_error( $result ) && ! self::is_contact_not_found( $result ) ) {
			wp_send_json_error( $result->get_error_message(), 500 );
		}

		wp_send_json_success();
	}

	/**
	 * Pull data from a single integration and store selected fields.
	 *
	 * A pull whose reader-data writes fail returns a WP_Error: fetching alone
	 * does not count as success, so batch callers tally the reader as an error.
	 * The organic path schedules its usual bounded retries for transient
	 * failures, but not for permanent ones (see is_permanent_pull_error()).
	 *
	 * @param int                                     $user_id         WordPress user ID.
	 * @param \Newspack\Reader_Activation\Integration $integration     The integration instance.
	 * @param bool                                    $dry_run         Optional. When true, fetch and filter but skip
	 *                                                                 persistence, logging the would-be writes instead.
	 *                                                                 The external read still happens. Default false.
	 * @param Incoming_Field[]|null                   $selected_fields Optional. Pre-resolved enabled incoming fields.
	 *                                                                 Batch callers resolve once per integration and
	 *                                                                 pass them in: resolution may hit the provider's
	 *                                                                 API on legacy-shaped settings, so re-resolving
	 *                                                                 per reader multiplies external requests. Default
	 *                                                                 null (resolve here).
	 * @param string[]                                $pending_keys    Optional. Dry-run only, by reference. Keys a
	 *                                                                 preview has already accepted for this reader but
	 *                                                                 not persisted; appended to as more are accepted.
	 *                                                                 A caller pulling the same reader from several
	 *                                                                 integrations passes one array through all of
	 *                                                                 them, so the preview sees the key list a wet run
	 *                                                                 would have grown. Ignored outside a dry run,
	 *                                                                 where real writes make it observable anyway.
	 * @param bool                                    $announce        Optional. Whether storing fires the change actions.
	 *                                                                 See store_contact_data(). Default true.
	 * @return true|\WP_Error True on success, WP_Error on failure.
	 */
	public static function pull_single_integration( $user_id, $integration, $dry_run = false, $selected_fields = null, &$pending_keys = [], $announce = true ) {
		if ( null === $selected_fields ) {
			$selected_fields = $integration->get_enabled_incoming_fields();
		}
		if ( empty( $selected_fields ) ) {
			return new \WP_Error( 'no_selected_incoming_fields', 'No selected incoming fields for ' . $integration->get_id() );
		}

		try {
			$data = $integration->pull_contact_data( $user_id );

			if ( is_wp_error( $data ) ) {
				Logger::log( 'Pull error from ' . $integration->get_id() . ': ' . $data->get_error_message(), self::LOGGER_HEADER );
				return $data;
			}

			// A provider that returns a non-array payload cannot be filtered or
			// stored. Reject it explicitly instead of letting array_intersect_key()
			// raise a TypeError that the catch below would misclassify as a
			// transient exception and retry five times.
			if ( ! is_array( $data ) ) {
				return new \WP_Error(
					'invalid_pull_payload',
					sprintf( 'Integration "%s" returned a %s instead of an array of contact data.', $integration->get_id(), gettype( $data ) )
				);
			}

			$stored = self::store_contact_data(
				$user_id,
				$integration,
				$data,
				[
					'dry_run'         => $dry_run,
					'selected_fields' => $selected_fields,
					'announce'        => $announce,
				],
				$pending_keys
			);

			return is_wp_error( $stored ) ? $stored : true;
		} catch ( \Throwable $e ) {
			Logger::log( 'Pull exception from ' . $integration->get_id() . ': ' . $e->getMessage(), self::LOGGER_HEADER );
			// The exception rides along so a caller that keeps a record can
			// describe it without the message, which may quote reader data.
			return new \WP_Error( 'pull_exception', $e->getMessage(), [ 'exception' => $e ] );
		}
	}

	/**
	 * Store contact data an integration provided for a reader.
	 *
	 * The store half of a pull, and the one place integration data is written
	 * to a reader: whatever obtained the data, it gets the same filtering to
	 * the enabled incoming fields, the same date handling and the same write
	 * rules.
	 *
	 * Two actions announce a change, so code that depends on a reader's
	 * integration data can react without this class knowing about it:
	 * `newspack_integration_contact_data_before_change` fires before the first
	 * write and `newspack_integration_contact_data_changed` after the last.
	 * Neither fires on a dry run, when no stored value would change, or when
	 * `announce` is off. A caller that turns it off takes on whatever the
	 * listeners would have done.
	 *
	 * @param int         $user_id      WordPress user ID.
	 * @param Integration $integration  The integration the data came from.
	 * @param array       $data         Field key => value pairs, as pull_contact_data() returns them.
	 * @param array       $args         {
	 *     Optional.
	 *
	 *     @type bool                  $dry_run         Validate each write without persisting. Default false.
	 *     @type Incoming_Field[]|null $selected_fields Incoming fields to keep. Default: the integration's enabled ones.
	 *     @type bool                  $announce        Fire the change actions. Default true.
	 * }
	 * @param string[]    $pending_keys Optional. Dry-run only, by reference. See pull_single_integration().
	 * @return string[]|\WP_Error The keys whose stored value changed (none on a dry run), WP_Error on failure.
	 *                            A `reader_data_write_failed` error carries, as `changed_keys` in its
	 *                            data, the keys that were stored before another write was refused.
	 */
	public static function store_contact_data( $user_id, $integration, array $data, array $args = [], &$pending_keys = [] ) {
		Webhooks::note_direct_store();
		$dry_run         = ! empty( $args['dry_run'] );
		$announce        = ! isset( $args['announce'] ) || $args['announce'];
		$selected_fields = $args['selected_fields'] ?? null;
		if ( null === $selected_fields ) {
			$selected_fields = $integration->get_enabled_incoming_fields();
		}
		if ( empty( $selected_fields ) ) {
			return new \WP_Error( 'no_selected_incoming_fields', 'No selected incoming fields for ' . $integration->get_id() );
		}

		$fields_by_key = [];
		foreach ( $selected_fields as $field ) {
			$fields_by_key[ $field->get_key() ] = $field;
		}
		$fetched_keys = array_keys( $data );
		$data         = array_intersect_key( $data, $fields_by_key );
		// Keys only: the values are reader data, and a full backfill runs this
		// line once per reader across the whole base.
		Logger::log( 'Pulled data from ' . $integration->get_id() . ': ' . wp_json_encode( array_keys( $data ) ) );

		// A pull that stores nothing is a legitimate outcome — the contact may
		// simply have no values — but it is indistinguishable from a broken read
		// path, which is how an ESP pull returning the wrong payload key went
		// unnoticed. Name the reason so an operator can tell "this reader has no
		// data" from "this integration handed us keys we don't recognise".
		if ( empty( $data ) ) {
			Logger::log(
				sprintf(
					'Nothing to store for user %d from %s: the provider returned %s, none matching the %d enabled incoming field(s) (%s).',
					$user_id,
					$integration->get_id(),
					empty( $fetched_keys ) ? 'no fields' : sprintf( '%d field(s) (%s)', count( $fetched_keys ), implode( ', ', $fetched_keys ) ),
					count( $fields_by_key ),
					implode( ', ', array_keys( $fields_by_key ) )
				),
				self::LOGGER_HEADER
			);
		}

		$prepared = [];
		foreach ( $data as $key => $value ) {
			$field      = $fields_by_key[ $key ];
			$value_type = $field->get_value_type();
			// Only rewrite the stored value when the publisher has chosen Date range
			// matching for this field. A date-typed field left on another operator
			// (e.g. Text) keeps its raw provider value, so any existing content-gate
			// rule or segment matching the literal string keeps working unless the
			// publisher deliberately switches the operator.
			if ( ( 'date' === $value_type || 'datetime' === $value_type ) && 'date_range' === $field->get_matching_function() ) {
				$normalized = Date_Value::normalize( $value, $field->get_date_format(), $value_type );
				// A non-empty value that comes back still not matcher-readable is
				// the fail-closed path: the segment silently matches nobody, which
				// is indistinguishable from "no reader qualifies" out in the admin —
				// so say so here. It is the only signal that the provider's declared
				// source format is missing or wrong.
				if ( is_string( $normalized ) && '' !== trim( $normalized ) && null === Date_Value::to_calendar_date( $normalized ) ) {
					Logger::log(
						sprintf(
							'Date field "%s" from %s could not be normalized (source format: %s); it will not match any date range.',
							$key,
							$integration->get_id(),
							'' === $field->get_date_format() ? 'none declared' : $field->get_date_format()
						),
						self::LOGGER_HEADER
					);
				}
				$value = $normalized;
			}

			$prepared[ $key ] = wp_json_encode( $value );
		}

		// What Reader_Data keeps is the encoded value after its own sanitizing
		// and the unslashing every meta write applies, so that is what a new
		// value has to differ from to count as a change.
		$changing_keys = [];
		if ( ! $dry_run ) {
			foreach ( $prepared as $key => $encoded ) {
				if ( \Newspack\Reader_Data::get_data( $user_id, $key ) !== wp_unslash( sanitize_text_field( $encoded ) ) ) {
					$changing_keys[] = $key;
				}
			}
		}
		$announce = $announce && ! empty( $changing_keys );

		if ( $announce ) {
			/**
			 * Fires before a reader's stored integration data changes.
			 *
			 * The stored values are still the old ones, so a listener can
			 * record state that depends on them and compare it once
			 * `newspack_integration_contact_data_changed` fires.
			 *
			 * @param int         $user_id       WordPress user ID.
			 * @param Integration $integration   The integration the data came from.
			 * @param string[]    $changing_keys Keys whose stored value is about to change.
			 */
			do_action( 'newspack_integration_contact_data_before_change', $user_id, $integration, $changing_keys );
		}

		// Additive by design: only keys present in the payload are written, and
		// nothing deletes a stored key the provider stopped reporting — a field
		// cleared upstream (or filtered out as empty) leaves the previously
		// stored value in place, and consumers reading stored values (access
		// rules, segmentation) keep matching it. See the README's Pull section.
		$write_errors = [];
		$changed_keys = [];
		foreach ( $prepared as $key => $encoded ) {
			if ( $dry_run ) {
				// Both of update_item()'s rejection causes are deterministic, so
				// the preview can report them without persisting — an operator
				// green-lighting a run deserves to see writes that are guaranteed
				// to fail. Keys already accepted are threaded through as pending:
				// nothing is written, so without them a set of new keys that
				// collectively crosses the cap would preview clean and then fail
				// for real. $pending_keys spans the caller's whole pull of this
				// reader, so keys accepted by an earlier integration count too —
				// in a wet run those writes would have landed before this one.
				$would_store = \Newspack\Reader_Data::validate_item( $user_id, $key, $encoded, $pending_keys );
				if ( is_wp_error( $would_store ) ) {
					Logger::log( sprintf( '[dry-run] Would FAIL storing reader data "%s" for user %d: %s', $key, $user_id, $would_store->get_error_message() ), self::LOGGER_HEADER );
					$write_errors[] = sprintf( '"%s": %s', $key, $would_store->get_error_message() );
					continue;
				}
				$pending_keys[] = $key;
				Logger::log( sprintf( '[dry-run] Would store reader data "%s" for user %d.', $key, $user_id ), self::LOGGER_HEADER );
				continue;
			}

			$stored = \Newspack\Reader_Data::update_item( $user_id, $key, $encoded );
			if ( is_wp_error( $stored ) ) {
				Logger::log( sprintf( 'Failed storing reader data "%s" for user %d: %s', $key, $user_id, $stored->get_error_message() ), self::LOGGER_HEADER );
				$write_errors[] = sprintf( '"%s": %s', $key, $stored->get_error_message() );
				continue;
			}
			if ( in_array( $key, $changing_keys, true ) ) {
				$changed_keys[] = $key;
			}
		}

		if ( $announce ) {
			/**
			 * Fires after a reader's stored integration data changed.
			 *
			 * Always follows `newspack_integration_contact_data_before_change`,
			 * including when a write failed: the list then leaves out the keys
			 * that could not be stored, and can be empty.
			 *
			 * @param int         $user_id      WordPress user ID.
			 * @param Integration $integration  The integration the data came from.
			 * @param string[]    $changed_keys Keys whose stored value changed.
			 */
			do_action( 'newspack_integration_contact_data_changed', $user_id, $integration, $changed_keys );
		}

		// A store that could not persist is a failed pull: callers
		// tally or retry on WP_Error, and the CLI backfill's recovery model
		// (re-run the window for tallied errors) needs write failures visible
		// rather than counted as processed.
		if ( ! empty( $write_errors ) ) {
			return new \WP_Error(
				'reader_data_write_failed',
				sprintf(
					'Failed storing %1$d of %2$d reader data item(s) for user %3$d from %4$s: %5$s',
					count( $write_errors ),
					count( $data ),
					$user_id,
					$integration->get_id(),
					implode( '; ', $write_errors )
				),
				// The writes that did go through still changed the reader.
				[ 'changed_keys' => $changed_keys ]
			);
		}

		return $changed_keys;
	}

	/**
	 * Find the reader account an integration refers to.
	 *
	 * An integer is a user ID and a string is an email address, matched
	 * ignoring case and surrounding whitespace. Only reader accounts are
	 * returned: integration data is never stored on a staff account.
	 *
	 * @param int|string $reader User ID or email address.
	 * @return int|\WP_Error The reader's user ID, or WP_Error `invalid_email`,
	 *                       `reader_not_found` or `not_a_reader`.
	 */
	public static function resolve_reader( $reader ) {
		if ( is_int( $reader ) ) {
			$user = $reader > 0 ? \get_user_by( 'id', $reader ) : false;
		} else {
			$email = self::normalize_reader_email( $reader );
			if ( '' === $email ) {
				return new \WP_Error( 'invalid_email', 'The reader reference is not a valid email address.' );
			}
			$user = \get_user_by( 'email', $email );
		}
		if ( ! $user ) {
			return new \WP_Error( 'reader_not_found', 'No account matches the reader reference.' );
		}
		if ( ! Reader_Activation::is_user_reader( $user ) ) {
			return new \WP_Error( 'not_a_reader', 'The account is not a reader account.' );
		}
		return (int) $user->ID;
	}

	/**
	 * Normalize an email address used as a reader reference.
	 *
	 * @param mixed $reader The reference.
	 * @return string The address, or an empty string when it is not one.
	 */
	private static function normalize_reader_email( $reader ): string {
		if ( ! is_string( $reader ) ) {
			return '';
		}
		$email = trim( $reader );
		// An address that only becomes valid once characters are stripped from
		// it is refused: cleaned up, it could be someone else's.
		return \is_email( $email ) && \sanitize_email( $email ) === $email ? $email : '';
	}

	/**
	 * Store integration data for a reader named by email or user ID.
	 *
	 * This is the store step for a caller that has the values but not the
	 * account, such as a webhook. A pull never comes through here, so a pull
	 * is always an update.
	 *
	 * With `create_if_missing`, an email address no account uses gets a reader
	 * account first, whether or not there is anything to store for it. The
	 * account is created signed out and unverified, and the reader is sent the
	 * email the publisher chose in the integration's webhook settings, if any.
	 * Its registration names the integration so the push that announces the
	 * new reader leaves that integration out. A user ID that matches nobody
	 * never creates an account.
	 *
	 * @param int|string  $reader      User ID or email address.
	 * @param Integration $integration The integration the data came from.
	 * @param array       $data        Field key => value pairs, as pull_contact_data() returns them.
	 * @param array       $options     {
	 *     Optional.
	 *
	 *     @type bool   $create_if_missing Create the reader when the email has no account. Default false.
	 *     @type string $display_name      Display name for a created reader. Default empty.
	 * }
	 * @return array|\WP_Error {
	 *     The outcome, or the WP_Error from resolve_reader(), from the
	 *     registration, or from store_contact_data(). A store error carries
	 *     `user_id`, `created` and `changed_keys` as error data.
	 *
	 *     @type int      $user_id      The reader's user ID.
	 *     @type bool     $created      Whether this call created the reader.
	 *     @type string[] $changed_keys The keys whose stored value changed.
	 * }
	 */
	public static function store_contact_data_for_reader( $reader, $integration, array $data, array $options = [] ) {
		$created = false;
		$user_id = self::resolve_reader( $reader );

		$can_create = ! empty( $options['create_if_missing'] ) && is_string( $reader );

		if ( \is_wp_error( $user_id ) && 'reader_not_found' === $user_id->get_error_code() && $can_create ) {
			$registered = self::register_reader_for_integration( self::normalize_reader_email( $reader ), $integration, (string) ( $options['display_name'] ?? '' ) );
			// False, or an insert refused because the address now has an
			// account, means the account appeared after the lookup above, as
			// when two requests report the same new contact: carry on as an
			// update.
			$created = ! \is_wp_error( $registered ) && false !== $registered;
			$user_id = $created ? (int) $registered : self::resolve_reader( $reader );
			if ( \is_wp_error( $registered ) && \is_wp_error( $user_id ) ) {
				return $registered;
			}
		}
		if ( \is_wp_error( $user_id ) ) {
			return $user_id;
		}
		if ( $created ) {
			self::send_created_reader_email( $user_id, $integration );
		}

		$changed_keys = self::store_contact_data( $user_id, $integration, $data );
		if ( \is_wp_error( $changed_keys ) ) {
			$store_data = $changed_keys->get_error_data();
			$changed_keys->add_data(
				[
					'user_id'      => $user_id,
					'created'      => $created,
					'changed_keys' => is_array( $store_data ) ? (array) ( $store_data['changed_keys'] ?? [] ) : [],
				]
			);
			return $changed_keys;
		}

		return [
			'user_id'      => $user_id,
			'created'      => $created,
			'changed_keys' => $changed_keys,
		];
	}

	/**
	 * Create a reader account for a contact an integration reported.
	 *
	 * Nobody is at the keyboard: the request comes from the platform, not from
	 * the reader. So the account is not signed in, no cookie is set on the
	 * response, and an address that turns out to have an account gets no
	 * sign-in link.
	 *
	 * @param string      $email        The contact's email address.
	 * @param Integration $integration  The integration that reported the contact.
	 * @param string      $display_name Display name for the account.
	 * @return int|false|\WP_Error The new user ID, false when the account already exists, or WP_Error.
	 */
	private static function register_reader_for_integration( string $email, $integration, string $display_name ) {
		\add_filter( 'send_auth_cookies', '__return_false', PHP_INT_MAX );
		\add_filter( 'newspack_reader_activation_send_magic_link_on_reregistration', '__return_false', PHP_INT_MAX );
		try {
			return Reader_Activation::register_reader(
				$email,
				\sanitize_text_field( $display_name ),
				false,
				[
					'registration_method' => self::REGISTRATION_METHOD,
					'integration_id'      => $integration->get_id(),
				]
			);
		} finally {
			\remove_filter( 'send_auth_cookies', '__return_false', PHP_INT_MAX );
			\remove_filter( 'newspack_reader_activation_send_magic_link_on_reregistration', '__return_false', PHP_INT_MAX );
		}
	}

	/**
	 * Send a reader an integration created the email the publisher chose for
	 * that integration: its own, or the Verification email a reader can ask
	 * for from My Account. Either tells them the account exists, and its link
	 * verifies the address and signs them in. The publisher can also have none
	 * sent.
	 *
	 * A link is normally tied to the client that asked for it. Here that is
	 * the platform, so the link is left untied: tied, it would refuse the
	 * reader who follows it. A send that fails does not fail the store, since
	 * the account exists either way and the reader can still sign in.
	 *
	 * @param int         $user_id     The new reader's user ID.
	 * @param Integration $integration The integration that created them.
	 */
	private static function send_created_reader_email( int $user_id, $integration ) {
		$email_type = $integration->get_created_reader_email();
		$user       = '' !== $email_type ? \get_user_by( 'id', $user_id ) : false;
		if ( ! $user ) {
			return;
		}
		\add_filter( 'newspack_magic_link_hash_use_secret', '__return_false', PHP_INT_MAX );
		\add_filter( 'newspack_magic_link_client_hash_args', '__return_empty_array', PHP_INT_MAX );
		try {
			$sent = Reader_Activation::send_verification_email( $user, $email_type );
		} catch ( \Throwable $e ) {
			// The class only: a mailer's message can quote the address.
			$sent = new \WP_Error( get_class( $e ) );
		} finally {
			\remove_filter( 'newspack_magic_link_hash_use_secret', '__return_false', PHP_INT_MAX );
			\remove_filter( 'newspack_magic_link_client_hash_args', '__return_empty_array', PHP_INT_MAX );
		}
		if ( true !== $sent ) {
			Logger::log(
				sprintf(
					'The email (%s) for user %d, created by an integration webhook, was not sent%s.',
					$email_type,
					$user_id,
					\is_wp_error( $sent ) ? ': ' . $sent->get_error_code() : ''
				),
				self::LOGGER_HEADER
			);
		}
	}

	/**
	 * Get the set of user IDs with pending pull retries in ActionScheduler.
	 *
	 * Useful for batch processing: fetch once, then check membership with isset()
	 * instead of calling has_pending_retries() per user.
	 *
	 * @return array<int, bool> Map keyed by user ID for O(1) lookup.
	 */
	public static function get_pending_retry_user_ids() {
		return array_fill_keys( array_keys( self::get_pending_retry_integration_ids() ), true );
	}

	/**
	 * Get the integrations each user has a pending pull retry for.
	 *
	 * A retry fetches its own integration and no other, so a caller pulling a
	 * reader in the meantime leaves those out and still pulls the rest.
	 *
	 * @return array<int, string[]> Integration IDs keyed by user ID. Only users with a pending retry are listed.
	 */
	public static function get_pending_retry_integration_ids() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return [];
		}
		$actions = \as_get_scheduled_actions(
			[
				'hook'     => self::RETRY_HOOK,
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => -1,
			]
		);
		$pending = [];
		foreach ( $actions as $action ) {
			$args = $action->get_args();
			if ( empty( $args[0]['user_id'] ) ) {
				continue;
			}
			$user_id             = (int) $args[0]['user_id'];
			$pending[ $user_id ] = $pending[ $user_id ] ?? [];
			if ( ! empty( $args[0]['integration_id'] ) ) {
				$pending[ $user_id ][ (string) $args[0]['integration_id'] ] = true;
			}
		}
		return array_map( 'array_keys', $pending );
	}

	/**
	 * Check if a user has any pending pull retries in ActionScheduler.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return bool True if there are pending retries.
	 */
	public static function has_pending_retries( $user_id ) {
		return isset( self::get_pending_retry_user_ids()[ (int) $user_id ] );
	}

	/**
	 * Pull error codes that no retry can resolve.
	 *
	 * `reader_data_write_failed` — Reader_Data::update_item() rejections are
	 * validation-level and deterministic (`invalid_value` for an empty
	 * sanitized value, `too_many_items` at the per-reader key cap for a field
	 * that is not read-only), so a retry would re-fetch from the provider only
	 * to fail the exact same write again.
	 * `no_selected_incoming_fields` — a configuration state, not a failure the
	 * provider can recover from. `invalid_pull_payload` — the integration's own
	 * return type is wrong, which no amount of waiting fixes.
	 *
	 * Fetch-side errors (network, provider 5xx/429) stay retryable. A provider
	 * with no contact for the reader is not a failure at all; see
	 * is_contact_not_found().
	 *
	 * @var string[]
	 */
	const PERMANENT_PULL_ERRORS = [
		'reader_data_write_failed',
		'no_selected_incoming_fields',
		'invalid_pull_payload',
	];

	/**
	 * Whether a pull failure is permanent — retrying cannot succeed.
	 *
	 * @param \WP_Error|mixed $error The pull result.
	 * @return bool True when the error can never be resolved by retrying.
	 */
	public static function is_permanent_pull_error( $error ) {
		return $error instanceof \WP_Error && in_array( $error->get_error_code(), self::PERMANENT_PULL_ERRORS, true );
	}

	/**
	 * Whether the provider has no contact for the reader.
	 *
	 * Nothing to pull, so neither an error nor a reason to retry: a contact
	 * created later is found by the pull the reader's next visit queues.
	 *
	 * @param \WP_Error|mixed $result The pull result.
	 * @return bool
	 */
	public static function is_contact_not_found( $result ) {
		return $result instanceof \WP_Error && Integration::CONTACT_NOT_FOUND_ERROR_CODE === $result->get_error_code();
	}

	/**
	 * Schedule a retry for a failed integration pull via ActionScheduler.
	 *
	 * @param string           $integration_id The integration ID.
	 * @param int              $user_id        The WordPress user ID.
	 * @param int              $retry_count    Current retry count (0 = first failure).
	 * @param string|\WP_Error $error          The error from the failure.
	 */
	private static function schedule_integration_retry( $integration_id, $user_id, $retry_count, $error ) {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		$user = ! empty( $user_id ) ? get_userdata( $user_id ) : false;
		if ( ! $user ) {
			Logger::log( sprintf( 'Cannot schedule pull retry for integration "%s": user %d not found.', $integration_id, $user_id ), self::LOGGER_HEADER );
			return;
		}

		$error_message = $error instanceof \WP_Error ? $error->get_error_message() : (string) $error;

		$next_retry = $retry_count + 1;
		if ( $next_retry > self::MAX_RETRIES ) {
			Logger::log(
				sprintf(
					'Max pull retries (%d) reached for integration "%s" of user %d. Giving up. Last error: %s',
					self::MAX_RETRIES,
					$integration_id,
					$user_id,
					$error_message
				),
				self::LOGGER_HEADER
			);
			return;
		}

		$backoff_index   = min( $retry_count, count( self::RETRY_BACKOFF ) - 1 );
		$backoff_seconds = self::RETRY_BACKOFF[ $backoff_index ];

		$retry_data = [
			'integration_id' => $integration_id,
			'user_id'        => $user_id,
			'retry_count'    => $next_retry,
			'max_retries'    => self::MAX_RETRIES,
			'reason'         => $error_message,
		];

		\as_schedule_single_action(
			time() + $backoff_seconds,
			self::RETRY_HOOK,
			[ $retry_data ],
			Integrations::get_action_group( $integration_id )
		);

		Logger::log(
			sprintf(
				'Scheduled pull retry %d/%d for integration "%s" of user %d in %ds. Error: %s',
				$next_retry,
				self::MAX_RETRIES,
				$integration_id,
				$user_id,
				$backoff_seconds,
				$error_message
			),
			self::LOGGER_HEADER
		);
	}

	/**
	 * Execute an integration pull retry from ActionScheduler.
	 *
	 * @param array $retry_data The retry data.
	 *
	 * @throws \Exception When the final retry fails — or the failure is permanent and
	 *                    further retries cannot succeed — so ActionScheduler marks the
	 *                    action as "failed".
	 */
	public static function execute_integration_retry( $retry_data ) {
		if ( ! is_array( $retry_data ) || empty( $retry_data['integration_id'] ) || empty( $retry_data['user_id'] ) ) {
			Logger::log( 'Invalid pull retry data received from Action Scheduler.', self::LOGGER_HEADER, 'error' );
			return;
		}

		$integration_id = $retry_data['integration_id'];
		$user_id        = $retry_data['user_id'];
		$retry_count    = $retry_data['retry_count'] ?? 1;

		$user = \get_userdata( $user_id );
		if ( ! $user ) {
			Logger::log( sprintf( 'User %d not found on pull retry %d.', $user_id, $retry_count ), self::LOGGER_HEADER, 'error' );
			return;
		}

		$integration = Integrations::get_integration( $integration_id );
		if ( ! $integration || ! Integrations::is_enabled( $integration_id ) ) {
			Logger::log( sprintf( 'Integration "%s" not found or not enabled on pull retry %d.', $integration_id, $retry_count ), self::LOGGER_HEADER, 'error' );
			return;
		}

		if ( ! $integration->is_set_up() ) {
			Logger::log( sprintf( 'Integration "%s" no longer set up on pull retry %d; aborting retry chain.', $integration_id, $retry_count ), self::LOGGER_HEADER );
			return;
		}

		// Checked before resolving fields: resolution may hit the provider's API
		// on legacy-shaped settings, and a paused inbound toggle means we have no
		// business calling out at all.
		if ( ! $integration->is_pull_enabled() ) {
			Logger::log( sprintf( 'Inbound sync disabled for integration "%s" on pull retry %d; aborting retry chain.', $integration_id, $retry_count ), self::LOGGER_HEADER );
			return;
		}

		// Fields disabled mid-chain is a configuration change, not a failure:
		// end the chain quietly like the is_set_up() guard above, rather than
		// letting the pull return no_selected_incoming_fields and fail the
		// ActionScheduler action. Resolved once here and threaded in, since
		// resolution may hit the provider's API on legacy-shaped settings.
		$selected_fields = $integration->get_enabled_incoming_fields();
		if ( empty( $selected_fields ) ) {
			Logger::log( sprintf( 'Integration "%s" has no enabled incoming fields on pull retry %d; aborting retry chain.', $integration_id, $retry_count ), self::LOGGER_HEADER );
			return;
		}

		Logger::log( sprintf( 'Executing pull retry %d/%d for integration "%s" of user %d.', $retry_count, self::MAX_RETRIES, $integration_id, $user_id ), self::LOGGER_HEADER );

		$result = self::pull_single_integration( $user_id, $integration, false, $selected_fields );
		if ( self::is_contact_not_found( $result ) ) {
			Logger::log( sprintf( 'Integration "%s" has no contact for user %d on pull retry %d; ending retry chain.', $integration_id, $user_id, $retry_count ), self::LOGGER_HEADER );
			return;
		}
		if ( is_wp_error( $result ) ) {
			$error_message = sprintf(
				'Pull retry %d/%d failed for integration "%s" of user %d: %s',
				$retry_count,
				self::MAX_RETRIES,
				$integration_id,
				$user_id,
				$result->get_error_message()
			);
			Logger::log( $error_message, self::LOGGER_HEADER );

			// A permanent failure (e.g. the reader-data write is rejected by
			// validation) fails identically on every attempt: end the chain now
			// so ActionScheduler marks the action failed, instead of burning the
			// remaining retries on provider re-fetches that cannot succeed.
			if ( self::is_permanent_pull_error( $result ) ) {
				throw new \Exception( esc_html( $error_message ) );
			}

			self::schedule_integration_retry( $integration_id, $user_id, $retry_count, $result );

			if ( $retry_count >= self::MAX_RETRIES ) {
				throw new \Exception( esc_html( $error_message ) );
			}
		} else {
			Logger::log(
				sprintf(
					'Pull retry %d/%d succeeded for integration "%s" of user %d.',
					$retry_count,
					self::MAX_RETRIES,
					$integration_id,
					$user_id
				),
				self::LOGGER_HEADER
			);
		}
	}
}
Contact_Pull::init_hooks();
