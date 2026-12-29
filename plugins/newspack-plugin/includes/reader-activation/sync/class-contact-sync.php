<?php
/**
 * Reader contact data syncing with the active integrations.
 *
 * @package Newspack
 */

namespace Newspack\Reader_Activation;

use Newspack\Reader_Activation;
use Newspack\Reader_Activation\Integration;
use Newspack\Reader_Activation\Integrations;
use Newspack\Reader_Activation\Integrations\Push_Log;
use Newspack\Data_Events;
use Newspack\Group_Subscription;
use Newspack\Logger;
use Newspack\Reader_Activation\Sync\Metadata;

defined( 'ABSPATH' ) || exit;

/**
 * Contact Sync Class.
 */
class Contact_Sync extends Sync {
	/**
	 * Context of the sync.
	 *
	 * @var string
	 */
	protected static $context = 'Contact Sync';

	/**
	 * Queued syncs containing their contexts keyed by email address.
	 *
	 * @var array[]
	 */
	protected static $queued_syncs = [];

	/**
	 * Emails deleted during the current request, keyed for O(1) lookup.
	 *
	 * Populated by handle_account_deletion() and consulted by run_queued_syncs()
	 * so a sync queued by a later event in the same Action Scheduler batch cannot
	 * resurrect a just-deleted contact at shutdown, regardless of hook ordering.
	 *
	 * @var array<string, bool>
	 */
	protected static $deleted_emails = [];

	/**
	 * The ID of the currently-executing ActionScheduler action.
	 *
	 * @var int|null
	 */
	private static $current_as_action_id = null;

	/**
	 * Membership status value written to the ESP when a reader account is deleted.
	 *
	 * Preserved for backward compatibility with publisher automations that keyed on
	 * this value under the pre-integrations delete-sync path.
	 */
	const DELETED_MEMBERSHIP_STATUS = 'user-deleted';

	/**
	 * ActionScheduler hook for retrying a failed integration sync.
	 */
	const RETRY_HOOK = 'newspack_contact_sync_retry';

	/**
	 * ActionScheduler hook for retrying a failed deletion sync.
	 *
	 * Separate from RETRY_HOOK because the WP user is gone by the time we retry,
	 * so the retry payload keys on email + mode (delete/flag) instead of user_id.
	 */
	const RETRY_DELETION_HOOK = 'newspack_contact_sync_deletion_retry';

	/**
	 * Maximum number of retries for a failed integration sync.
	 */
	const MAX_RETRIES = 5;

	/**
	 * Backoff schedule in seconds for integration sync retries.
	 * 30s, 2min, 8min, 30min, 2h.
	 */
	const RETRY_BACKOFF = [ 30, 120, 480, 1800, 7200 ];

	/**
	 * Substring signatures (lowercase) that classify an ESP error message on
	 * the push/upsert direction.
	 *
	 * Matched in order against the lowercased error message, so a message
	 * carrying two signatures takes the first class: Mailchimp's
	 * compliance-state refusal also says "already a list member", and has to
	 * meet 'compliance state' before the benign signatures. The Newsletters
	 * ESP layer behind the `esp` integration discards the HTTP status that
	 * would identify these cleanly (only a "{Title}: {detail}" string
	 * survives), so its errors classify by text. An auth or payment status
	 * that does survive classifies on its own; see classify_error(). Extend
	 * the lists as ESP error copy evolves — they are private so they can do so
	 * without becoming public API (tests reach classify_error() via reflection).
	 *
	 *   - permanent_contact: bad contact data; retrying can never succeed.
	 *   - permanent_config:  site-level ESP account problem; actionable.
	 *   - benign:            the contact already exists; no retry needed.
	 *
	 * Anything not matched here is treated as 'transient' and retried. Some
	 * Mailchimp errors that no retry fixes stay unmatched on purpose, because
	 * the transient path is what pages for them: a deleted audience or group
	 * ("Resource Not Found", "Invalid interest ID"), which the hourly health
	 * check never looks for, and the generic "could not be validated" detail on
	 * Mailchimp's field errors, which also covers a payload problem that fails
	 * every contact.
	 */
	private const ERROR_SIGNATURES = [
		'permanent_contact' => [
			'was permanently deleted',
			'looks fake or invalid',
			'merge fields were invalid',
			'please provide a valid email',
			'contact email address is not valid',
			'email address already exists',
			'not a valid choice',
			'compliance state',
			'invalid email address and cannot be imported',
		],
		'permanent_config'  => [
			'api access has been disabled',
			'payment required',
			'api key invalid',
			'invalid mailchimp api key',
			'user disabled',
			'authorization failure',
		],
		'benign'            => [
			'member exists',
			'already a list member',
		],
	];

	/**
	 * Signature map for the deletion direction, where two push-oriented classes
	 * invert their meaning:
	 *
	 *   - 'member exists' / 'already a list member' are deliberately absent: on
	 *     a deletion push they mean the ESP contact still exists WITHOUT the
	 *     account_deleted/membership_status flags, so the push must be retried
	 *     (they fall through to 'transient') rather than skipped as benign.
	 *   - 'was permanently deleted' is benign here: the contact is already gone
	 *     from the ESP, which is the deletion end-state for both modes.
	 *
	 * The account problems in `permanent_config` are absent too. A disabled or
	 * unpaid account is often fixed within hours, and nothing re-sends a
	 * deletion that stopped, so they fall through to 'transient' and retry
	 * through the backoff. A longer outage ends in retry exhaustion, which
	 * Alert_Manager pings for a deletion.
	 */
	private const DELETION_ERROR_SIGNATURES = [
		'permanent_contact' => [
			'looks fake or invalid',
			'merge fields were invalid',
			'please provide a valid email',
			'contact email address is not valid',
			'email address already exists',
			'not a valid choice',
			'compliance state',
			'invalid email address and cannot be imported',
		],
		'benign'            => [
			'was permanently deleted',
		],
	];

	/**
	 * Initialize hooks.
	 */
	public static function init_hooks() {
		add_action( 'newspack_scheduled_esp_sync', [ __CLASS__, 'scheduled_sync' ], 10, 2 );
		add_action( 'shutdown', [ __CLASS__, 'run_queued_syncs' ] );
		add_action( self::RETRY_HOOK, [ __CLASS__, 'execute_integration_retry' ] );
		add_action( self::RETRY_DELETION_HOOK, [ __CLASS__, 'execute_deletion_retry' ] );
		add_action( 'action_scheduler_begin_execute', [ __CLASS__, 'set_current_as_action_id' ] );
		add_action( 'action_scheduler_after_execute', [ __CLASS__, 'clear_current_as_action_id' ] );
		add_filter( 'newspack_action_scheduler_hook_labels', [ __CLASS__, 'register_hook_labels' ] );
	}

	/**
	 * Register hook labels for Contact Sync actions.
	 *
	 * @param array $labels Existing labels.
	 * @return array
	 */
	public static function register_hook_labels( $labels ) {
		$labels[ self::RETRY_HOOK ]          = __( 'Contact Sync Retry', 'newspack-plugin' );
		$labels[ self::RETRY_DELETION_HOOK ] = __( 'Contact Sync Deletion Retry', 'newspack-plugin' );
		return $labels;
	}

	/**
	 * Set the current ActionScheduler action ID.
	 *
	 * @param int $action_id The AS action ID.
	 */
	public static function set_current_as_action_id( $action_id ) {
		self::$current_as_action_id = $action_id;
	}

	/**
	 * Clear the current ActionScheduler action ID.
	 */
	public static function clear_current_as_action_id() {
		self::$current_as_action_id = null;
	}

	/**
	 * Sync contact to the ESP.
	 *
	 * @param array  $contact          The contact data to sync.
	 * @param string $context          The context of the sync. Defaults to static::$context.
	 * @param array  $existing_contact Optional. Existing contact data to merge with. Defaults to null.
	 * @param array  $options          Optional. Sync options threaded to the integration push:
	 *                                 `skip_lists` (bool), `fields` (string[]|null) and `existing_only`
	 *                                 (bool); `integration_id` (string|null) restricts the push fan-out
	 *                                 to a single active integration and `exclude_integrations`
	 *                                 (string[]) leaves the listed ones out. A call that sets any
	 *                                 of them always takes the direct push path, even inside a
	 *                                 data event.
	 *
	 * @return true|\WP_Error True if succeeded or WP_Error. When a push failed, the error data lists
	 *                        each integration whose push failed under `failures`, with its
	 *                        `integration_id`, the `reason` and whether it `will_retry`.
	 */
	public static function sync( $contact, $context = '', $existing_contact = null, $options = [] ) {
		$can_sync = static::can_sync( true );
		if ( $can_sync->has_errors() ) {
			return $can_sync;
		}

		if ( empty( $context ) ) {
			$context = static::$context;
		}

		// If we're running in a data event, queue the sync to run on shutdown.
		// The queue keeps only the contact, so a call with any sync option
		// pushes now instead: a queued update-only push would create the
		// contact, and a queued scoped one would resend the master list and the
		// name, or reach every integration instead of the one it named, or
		// reach the ones it left out.
		if ( Data_Events::current_event() && self::options_are_default( $options ) && empty( $options['integration_id'] ) && empty( $options['exclude_integrations'] ) ) {
			if ( ! isset( self::$queued_syncs[ $contact['email'] ] ) ) {
				self::$queued_syncs[ $contact['email'] ] = [
					'contexts'     => [],
					'contact'      => [],
					'as_action_id' => self::$current_as_action_id,
				];
			}
			if ( ! empty( self::$queued_syncs[ $contact['email'] ]['contact']['metadata'] ) ) {
				$contact['metadata'] = array_merge( self::$queued_syncs[ $contact['email'] ]['contact']['metadata'], $contact['metadata'] );
			}
			self::$queued_syncs[ $contact['email'] ]['contexts'][] = $context;
			self::$queued_syncs[ $contact['email'] ]['contact']    = $contact;
			if ( ! did_action( 'shutdown' ) ) {
				return true;
			}
		}

		return self::push_to_integrations( $contact, $context, $existing_contact, $options );
	}

	/**
	 * Whether the sync options are the defaults every real-time sync uses: no
	 * list-less, field-scoped or update-only push. Only such a push may be
	 * queued inside a data event (the queue drops options), retried (the retry
	 * rebuilds the full contact and upserts it without the existence check) or
	 * previewed without the scoped dry-run log. `integration_id` and
	 * `exclude_integrations` stay out: they choose which integrations are
	 * pushed, not what is pushed, so the queue gate checks them separately and
	 * a retry, which targets one integration, needs neither.
	 *
	 * @param array $options Sync options.
	 *
	 * @return bool True when none of `skip_lists`, `fields` or `existing_only` is set.
	 */
	private static function options_are_default( $options ): bool {
		return empty( $options['skip_lists'] ) && empty( $options['fields'] ) && empty( $options['existing_only'] );
	}

	/**
	 * Prepare a contact for a single integration, applying the integration's own
	 * `prepare_contact()` and then the CLI field/name scoping from `$options`.
	 *
	 * When `$options['fields']` is set: the reader `name` is dropped (so a
	 * field-scoped backfill can't rewrite reader names — ESPs only set first/last
	 * name when a name is present), and metadata is filtered to just the requested
	 * labels. Filtering runs after `prepare_contact()`, so keys already arrive
	 * prefixed; a key is kept when its de-prefixed remainder equals a requested
	 * label, or begins with a requested label ending in `': '` (the UTM label
	 * shape, e.g. `Signup UTM: source`). The sync-control keys
	 * (`Metadata::SYNC_CONTROL_KEYS`) are kept, since they are not fields: without
	 * `status_if_new`, Mailchimp's upsert sends `status: subscribed` and turns every
	 * existing transactional member it updates into a subscribed one. Everything
	 * else is dropped.
	 *
	 * @param \Newspack\Reader_Activation\Integration $integration The target integration.
	 * @param array                                   $contact     The contact data.
	 * @param array                                   $options     Sync options.
	 *
	 * @return array The prepared, scoped contact.
	 */
	private static function prepare_contact_for_integration( $integration, $contact, $options = [] ): array {
		$integration_contact = $integration->prepare_contact( $contact );

		if ( empty( $options['fields'] ) ) {
			return $integration_contact;
		}

		// Drop the reader name so a field-scoped backfill can't rewrite names (ESPs
		// only set first/last name when a name is present). Applied to the prepared
		// contact — after prepare_contact() — so an integration override that derives
		// a name can't re-introduce it and defeat the guarantee.
		unset( $integration_contact['name'] );

		$prefix   = $integration->get_metadata_prefix();
		$labels   = $options['fields'];
		$filtered = [];
		foreach ( $integration_contact['metadata'] ?? [] as $key => $value ) {
			if ( in_array( $key, Metadata::SYNC_CONTROL_KEYS, true ) ) {
				$filtered[ $key ] = $value;
				continue;
			}
			$remainder = 0 === strpos( $key, $prefix ) ? substr( $key, strlen( $prefix ) ) : $key;
			foreach ( $labels as $label ) {
				if ( $remainder === $label ) {
					$filtered[ $key ] = $value;
					break;
				}
				// UTM-style labels end in ": " and match any suffixed key (e.g. "Signup UTM: source").
				// This trailing-": " shape is the contract defined by the UTM labels in
				// Legacy_Basic::get_fields() ("Signup UTM: ") and
				// Legacy_Payment::get_fields() ("Payment UTM: ").
				if ( ': ' === substr( $label, -2 ) && 0 === strpos( $remainder, $label ) ) {
					$filtered[ $key ] = $value;
					break;
				}
			}
		}

		$integration_contact['metadata'] = $filtered;
		return $integration_contact;
	}

	/**
	 * Record an outbound operation in the push log.
	 *
	 * Recorded here rather than inside Integration::push_contact() because
	 * only this class knows which attempt of a chain a push was and whether
	 * another attempt follows.
	 *
	 * A result that names `unsynced_fields` was accepted without those fields,
	 * for example by a Mailchimp audience at its merge field cap. The row is
	 * written as a permanent failure so it needs attention, while the caller
	 * keeps its success: a retry would meet the same limit.
	 *
	 * @param Integration $integration The integration the operation targeted.
	 * @param array       $args        Push_Log::record_attempt() arguments, without the
	 *                                 integration's own. `direction` ('push' or 'deletion')
	 *                                 picks the error classification map.
	 *
	 * @return int The push log row ID, or 0 when nothing was written.
	 */
	private static function log_push_attempt( $integration, array $args ) {
		$result = $args['result'] ?? true;
		// `direction` is this method's own argument, not a push log field.
		$direction = $args['direction'] ?? 'push';
		unset( $args['direction'] );
		$error_class = \is_wp_error( $result ) ? self::classify_error( $result, $direction ) : null;
		if ( \is_array( $result ) && ! empty( $result['unsynced_fields'] ) ) {
			$args['result'] = new \WP_Error(
				Push_Log::ERROR_FIELDS_NOT_SYNCED,
				sprintf( 'The provider saved the contact without these fields: %s.', implode( ', ', (array) $result['unsynced_fields'] ) )
			);
			$error_class    = 'permanent_config';
		}
		return Push_Log::record_attempt(
			array_merge(
				$args,
				[
					'integration_id' => $integration->get_id(),
					'hash_prefix'    => $integration->get_metadata_prefix(),
					'error_class'    => $error_class,
				]
			)
		);
	}

	/**
	 * Push contact data to all active integrations.
	 *
	 * Failed integrations are scheduled for retry via ActionScheduler
	 * with exponential backoff — unless `$options` carries CLI scoping (update-only,
	 * list-less or field-scoped), in which case retries are suppressed (see below).
	 *
	 * @param array  $contact          The contact data to sync.
	 * @param string $context          The context of the sync.
	 * @param array  $existing_contact Optional. Existing contact data to merge with.
	 * @param array  $options          Optional. Sync options: `skip_lists` (bool),
	 *                                 `fields` (string[]|null) and `existing_only` (bool).
	 *                                 When `fields` is set, contacts are field/name-scoped
	 *                                 per integration. When any of the three is set, failed
	 *                                 pushes are NOT auto-retried — the AS retry handler
	 *                                 rebuilds the full contact and upserts it with the
	 *                                 master list and no existence check, undoing the
	 *                                 list-less, field-scoped or update-only intent.
	 *                                 Operators re-run the affected `--offset` window instead.
	 *                                 Under `existing_only` each integration's
	 *                                 `contact_exists()` is consulted first: `false` skips
	 *                                 that integration, a `WP_Error` is handled as a failed
	 *                                 push. `integration_id` (string|null) restricts the
	 *                                 fan-out to that integration; retries for it are
	 *                                 scheduled normally. `exclude_integrations` (string[])
	 *                                 leaves the listed integrations out: no push, no log
	 *                                 row, and normal retries for the rest.
	 *
	 * @return true|\WP_Error True if at least one integration was pushed (or none needed to
	 *                        be), WP_Error with combined messages on failure, or WP_Error
	 *                        with `Integration::CONTACT_NOT_FOUND_ERROR_CODE` when every
	 *                        push-enabled integration declined the contact under
	 *                        `existing_only`.
	 */
	private static function push_to_integrations( $contact, $context, $existing_contact = null, $options = [] ) {
		/**
		 * Filters the contact data before syncing to the integration, allowing modifications or additions to the contact data.
		 *
		 * @param array  $contact The contact data to sync.
		 * @param string $context The context of the sync.
		 */
		$contact = \apply_filters( 'newspack_esp_sync_contact', $contact, $context );
		$integrations = Integrations::get_active_configured_integrations();
		if ( ! empty( $options['integration_id'] ) ) {
			$integrations = array_intersect_key( $integrations, [ $options['integration_id'] => true ] );
		}
		if ( ! empty( $options['exclude_integrations'] ) ) {
			$integrations = array_diff_key( $integrations, array_flip( (array) $options['exclude_integrations'] ) );
		}
		$errors   = [];
		$failures = [];
		$skipped  = [];
		$pushed   = 0;

		// Resolve user ID for retry scheduling.
		$user    = ! empty( $contact['email'] ) ? \get_user_by( 'email', $contact['email'] ) : false;
		$user_id = $user ? $user->ID : 0;

		// Preserve the previous email for retry when the contact's email has changed
		// (e.g. Email_Change context) so integrations can upsert against the old address.
		$previous_email = '';
		if ( ! empty( $existing_contact['email'] ) && $existing_contact['email'] !== $contact['email'] ) {
			$previous_email = $existing_contact['email'];
		}

		foreach ( $integrations as $integration_id => $integration ) {
			// Skip integrations without an (enabled) push: pausing the outbound
			// toggle stops pushes while the stored outgoing-field selection waits
			// for re-enable, and push-less integrations have nothing to push to.
			if ( ! $integration->is_push_enabled() ) {
				continue;
			}

			$integration_contact = self::prepare_contact_for_integration( $integration, $contact, $options );

			// On an update-only run (`existing_only`, the CLI backfill default),
			// ask the integration before pushing: the push is an upsert at every
			// provider, so this is the one place "update, never create" can be
			// enforced. An integration that cannot answer gets no push at all:
			// the unknown must resolve to "do not create", or the run would
			// create contacts and read as clean.
			if ( ! empty( $options['existing_only'] ) && ! $integration->supports_contact_lookup() ) {
				$errors[] = sprintf( '[%s] %s', $integration_id, __( 'cannot check whether the contact exists, so the update-only run withheld the push.', 'newspack-plugin' ) );
				static::log( sprintf( 'Withheld integration "%s" sync of %s: it cannot check for an existing contact (update-only run).', $integration_id, $integration_contact['email'] ?? 'unknown' ) );
				continue;
			}
			$result = empty( $options['existing_only'] ) ? true : self::check_existing_contact( $integration, $integration_contact['email'] ?? '' );
			if ( false === $result ) {
				$skipped[] = $integration_id;
				static::log( sprintf( 'Skipped integration "%s" sync of %s: no existing contact (update-only run).', $integration_id, $integration_contact['email'] ?? 'unknown' ) );
				continue;
			}

			// The push log records pushes; a failed existence read never reached one.
			$log_id = 0;
			if ( ! \is_wp_error( $result ) ) {
				$result = $integration->push_contact( $integration_contact, $context, $existing_contact, $options );
				$pushed++;

				// A failure is only retried for a full, unscoped push of a contact
				// with an account to rebuild it from (see schedule_integration_retry()).
				$can_retry = self::options_are_default( $options ) && $user_id > 0;
				$log_id    = self::log_push_attempt(
					$integration,
					[
						'operation'    => Push_Log::OPERATION_UPSERT,
						'email'        => $integration_contact['email'] ?? '',
						'user_id'      => $user_id,
						'context'      => $context,
						'payload'      => '' === (string) $previous_email ? $integration_contact : array_merge( $integration_contact, [ 'previous_email' => $previous_email ] ),
						'result'       => $result,
						'max_attempts' => $can_retry ? self::MAX_RETRIES + 1 : 1,
					]
				);
			}

			if ( \is_wp_error( $result ) ) {
				/**
				 * Fires when a contact sync fails on the original attempt (before retries).
				 *
				 * Used by Alert_Manager to record failures for early pattern detection.
				 *
				 * @param array $failure_data {
				 *     Failure data.
				 *
				 *     @type string $integration_id The integration that failed.
				 *     @type array  $contact        The contact data that failed to sync.
				 *     @type string $context        The sync context.
				 *     @type string $reason         The error message.
				 *     @type string $error_class    Error classification — 'transient', 'benign',
				 *                                  'permanent_contact' or 'permanent_config' — so
				 *                                  consumers can keep never-fixable failures out
				 *                                  of pattern detection.
				 * }
				 */
				do_action(
					'newspack_sync_contact_failed',
					[
						'integration_id' => $integration_id,
						'contact'        => $contact,
						'context'        => $context,
						'reason'         => $result->get_error_message(),
						'error_class'    => self::classify_error( $result ),
					]
				);
				$retry_action_id = 0;
				if ( self::options_are_default( $options ) ) {
					$retry_action_id = self::schedule_integration_retry( $integration_id, $user_id, $context, 0, $result, $previous_email, $log_id );
				} else {
					static::log( sprintf( 'Retry skipped for integration "%s" sync of %s: scoped CLI sync (update-only, --skip-lists or --fields). Re-run the affected batch to retry.', $integration_id, $contact['email'] ?? 'unknown' ) );
				}
				$errors[]   = sprintf( '[%s] %s', $integration_id, $result->get_error_message() );
				$failures[] = [
					'integration_id' => $integration_id,
					'reason'         => implode( '; ', $result->get_error_messages() ),
					'will_retry'     => $retry_action_id > 0,
				];
				if ( self::$current_as_action_id ) {
					\ActionScheduler_Logger::instance()->log(
						self::$current_as_action_id,
						sprintf( 'Sync failed for integration "%s" of %s: %s', $integration_id, $contact['email'] ?? 'unknown', $result->get_error_message() )
					);
				}
			} elseif ( self::$current_as_action_id ) {
				\ActionScheduler_Logger::instance()->log(
					self::$current_as_action_id,
					sprintf( 'Sync succeeded for integration "%s" of %s.', $integration_id, $contact['email'] ?? 'unknown' )
				);
			}
		}

		return self::resolve_push_result( $contact['email'] ?? 'unknown', $errors, $skipped, $pushed, $failures );
	}

	/**
	 * Ask an integration whether it holds the contact, for `existing_only`.
	 *
	 * `contact_exists()` declares no return type, so an override that answers a
	 * miss with `null` or `0` would read as "exists" and get the upsert the flag
	 * exists to prevent. Only `true` or `false` is an answer; anything else comes
	 * back as a failed check. Shared by the wet push and the dry-run preview.
	 *
	 * @param Integration $integration The integration to ask.
	 * @param string      $email       The contact's email address.
	 *
	 * @return bool|\WP_Error
	 */
	private static function check_existing_contact( Integration $integration, string $email ): bool|\WP_Error {
		$exists = $integration->contact_exists( $email );
		if ( \is_bool( $exists ) || \is_wp_error( $exists ) ) {
			return $exists;
		}
		return new \WP_Error(
			'newspack_integration_contact_lookup_invalid',
			__( 'contact_exists() returned neither true, false nor an error, so the update-only run withheld the push.', 'newspack-plugin' )
		);
	}

	/**
	 * Fold a per-integration push (or preview) outcome into one result.
	 *
	 * Errors win. Otherwise, a contact every push-enabled integration declined
	 * under `existing_only` comes back with the canonical not-found code, so the
	 * CLI tallies the reader as skipped — as the pull leg already does — rather
	 * than as a failure no re-run could clear. Shared by the wet push and the
	 * dry-run preview so the two report the same outcome.
	 *
	 * @param string   $email   The contact's email address, for the message.
	 * @param string[] $errors  Per-integration error messages.
	 * @param string[] $skipped Ids of integrations that declined the contact.
	 * @param int      $pushed  Number of integrations that received a push.
	 * @param array[]  $failures Failed integrations, for the error's data; see sync().
	 *
	 * @return true|\WP_Error
	 */
	private static function resolve_push_result( string $email, array $errors, array $skipped, int $pushed, array $failures = [] ): bool|\WP_Error {
		if ( ! empty( $errors ) ) {
			return new \WP_Error( 'newspack_esp_sync_failed', implode( '; ', $errors ), $failures ? [ 'failures' => $failures ] : '' );
		}

		if ( ! empty( $skipped ) && 0 === $pushed ) {
			return new \WP_Error(
				Integration::CONTACT_NOT_FOUND_ERROR_CODE,
				sprintf(
					// Translators: 1: contact email, 2: comma-separated integration ids.
					__( 'No existing contact for %1$s at: %2$s.', 'newspack-plugin' ),
					$email,
					implode( ', ', $skipped )
				)
			);
		}

		return true;
	}

	/**
	 * Handle account deletion across all active integrations.
	 *
	 * Iterates active integrations and routes deletion per-integration based on
	 * the `sync_account_deletion` and `account_deletion_handling` settings:
	 *
	 * - sync_account_deletion=false → skip this integration entirely.
	 * - sync_account_deletion=true + handling='delete' → call $integration->delete_contact($email).
	 * - sync_account_deletion=true + handling='flag' → push the contact with the
	 *   `account_deleted` metadata field set to an ISO8601 timestamp. The push
	 *   carries `skip_lists` (a deletion must never add the reader to a list) and
	 *   runs only for integrations that implement flag_deletion_cleanup() —
	 *   the base no-op cannot stop outreach, so those integrations are skipped.
	 *
	 * The WP user no longer exists by the time this runs, so the standard
	 * push_to_integrations() retry path (which keys retries on user_id) is
	 * not used. Transient ESP errors are retried via RETRY_DELETION_HOOK with
	 * a payload keyed on email + mode so a 5xx/429 doesn't strand the contact
	 * in undeleted state (a GDPR exposure for "right to be forgotten" flows).
	 *
	 * @param string $email   Email of the deleted reader.
	 * @param array  $contact Contact data to push in flag mode (email + metadata).
	 * @param string $context Optional context for logging.
	 *
	 * @return true|\WP_Error True on success, WP_Error if any integration returned an error.
	 */
	public static function handle_account_deletion( $email, $contact, $context = '' ) {
		$can_sync = static::can_sync( true );
		if ( $can_sync->has_errors() ) {
			return $can_sync;
		}
		if ( empty( $context ) ) {
			$context = static::$context;
		}

		// Drop any upsert queued earlier in this same request for the deleted email.
		// Without this, the shutdown queue (see sync()/run_queued_syncs()) would run
		// after the ESP delete below and recreate the contact — e.g. when WCS cancels
		// subscriptions during the delete_user cascade and fires subscription_updated,
		// which queues a Contact_Sync via the Data Event dispatcher.
		unset( self::$queued_syncs[ $email ] );
		// The unset() above only clears syncs already queued at this instant. Data
		// events for the same email can be dispatched *after* this deletion within the
		// same Action Scheduler batch (delete_user cascade ordering isn't guaranteed),
		// re-queueing an upsert that run_queued_syncs() would flush at shutdown —
		// silently undoing a right-to-be-forgotten deletion. Record the email so the
		// shutdown queue refuses to re-push it for the rest of the request.
		self::$deleted_emails[ $email ] = true;

		// Only act on integrations the admin has finished configuring. This path
		// performs real I/O (delete_contact / flag-mode upserts) and schedules AS
		// retries per integration, so it must use the same configured-only gate as
		// the sync path to avoid deleting against, or retrying on, an integration
		// whose external prerequisites are not set up.
		$integrations = Integrations::get_active_configured_integrations();
		$errors       = [];

		// Build the flag-mode contact once. The timestamp uses the same format constant
		// as peer datetime metadata fields (Sync\Metadata::DATE_FORMAT) so publishers can
		// apply consistent automation rules across reader events, and so the deletion
		// timestamp stays in lockstep if that format ever changes.
		$flag_contact          = $contact;
		$flag_contact['email'] = $email;
		$flag_contact['metadata'] = isset( $flag_contact['metadata'] ) ? $flag_contact['metadata'] : [];
		$flag_contact['metadata']['account_deleted'] = gmdate( Metadata::DATE_FORMAT );
		// Preserve the historical deletion signal: before the per-integration deletion
		// settings, the delete-sync path always wrote membership_status='user-deleted'
		// to the ESP. Publishers may have automations keyed on that value, so keep
		// emitting it in flag mode alongside the newer account_deleted timestamp.
		$flag_contact['metadata']['membership_status'] = self::DELETED_MEMBERSHIP_STATUS;

		/**
		 * Apply the same contact-data filter used by the regular sync path
		 * (push_to_integrations) so publishers' existing `newspack_esp_sync_contact`
		 * filters (e.g. Mailchimp `status_if_new`, custom metadata enrichment) keep
		 * running during deletion flag-mode upserts.
		 *
		 * This filter is documented in includes/reader-activation/sync/class-contact-sync.php.
		 */
		$flag_contact = \apply_filters( 'newspack_esp_sync_contact', $flag_contact, $context );

		foreach ( $integrations as $integration_id => $integration ) {
			// Deletion propagates through the push pipeline (delete_contact() /
			// flag-mode push_contact_data()), so it follows the push capability
			// and the outbound toggle like any other outbound sync.
			if ( ! $integration->is_push_enabled() ) {
				continue;
			}
			if ( ! $integration->get_settings_field_value( 'sync_account_deletion' ) ) {
				continue;
			}
			$mode = $integration->get_settings_field_value( 'account_deletion_handling' );

			if ( 'delete' === $mode ) {
				$result = $integration->delete_contact( $email );
				// The WP user is already gone, so deletion rows carry the email alone.
				$log_id = self::log_push_attempt(
					$integration,
					[
						'operation'    => Push_Log::OPERATION_DELETE,
						'email'        => $email,
						'context'      => $context,
						'result'       => $result,
						'direction'    => 'deletion',
						'max_attempts' => self::MAX_RETRIES + 1,
					]
				);
				if ( \is_wp_error( $result ) ) {
					$errors[] = sprintf( '[%s] %s', $integration_id, $result->get_error_message() );
					static::log( sprintf( 'Delete failed for integration "%s" of %s: %s', $integration_id, $email, $result->get_error_message() ) );
					$error_class = self::schedule_deletion_retry( $integration_id, 'delete', $email, [], $context, 0, $result, $log_id );
					/**
					 * Fires when a contact deletion sync fails.
					 *
					 * Used by Alert_Manager to record failures for early pattern detection.
					 * The `mode` field carries the deletion handling mode (`delete` or
					 * `flag`) so consumers can distinguish them.
					 *
					 * @param array $failure_data {
					 *     Failure data.
					 *
					 *     @type string $integration_id The integration that failed.
					 *     @type array  $contact        The contact data that failed to sync.
					 *     @type string $context        The sync context.
					 *     @type string $reason         The error message.
					 *     @type string $mode           The deletion mode: 'delete' or 'flag'.
					 *     @type string $error_class    Error classification, from the
					 *                                  deletion-direction signature map.
					 * }
					 */
					do_action(
						'newspack_sync_contact_failed',
						[
							'integration_id' => $integration_id,
							'contact'        => [ 'email' => $email ],
							'context'        => $context,
							'reason'         => $result->get_error_message(),
							'mode'           => 'delete',
							'error_class'    => $error_class,
						]
					);
					if ( self::$current_as_action_id ) {
						\ActionScheduler_Logger::instance()->log(
							self::$current_as_action_id,
							sprintf( 'Delete failed for integration "%s" of %s: %s', $integration_id, $email, $result->get_error_message() )
						);
					}
				} else {
					static::log( sprintf( 'Delete succeeded for integration "%s" of %s.', $integration_id, $email ) );
					if ( self::$current_as_action_id ) {
						\ActionScheduler_Logger::instance()->log(
							self::$current_as_action_id,
							sprintf( 'Delete succeeded for integration "%s" of %s.', $integration_id, $email )
						);
					}
				}
			} elseif ( 'flag' === $mode ) {
				// Flag mode's contract is a two-step: push the deletion signal,
				// then flag_deletion_cleanup() stops list/audience outreach. An
				// integration inheriting the base no-op cleanup cannot complete
				// the second step, so pushing would leave the deleted reader
				// reachable at the provider (and an upsert may even create the
				// contact there). Skip those entirely — the pre-unification
				// behavior for integrations without deletion support.
				if ( ! self::implements_flag_deletion_cleanup( $integration ) ) {
					static::log( sprintf( 'Integration "%s" implements no flag-deletion cleanup; skipping flag-mode deletion sync of %s.', $integration_id, $email ) );
					continue;
				}
				// Push through the integration's normal pipeline so prepare_contact applies metadata
				// prefixing and outgoing-field filtering to publisher-configured metadata. Then
				// re-inject the account_deleted signal: it's a system-level signal that must
				// always reach the ESP on deletion, independent of the integration's
				// outgoing-fields config. Apply the integration's prefix so the field is named
				// consistently with other metadata on the ESP side.
				$integration_contact = $integration->prepare_contact( $flag_contact );
				// Use Title_Case_With_Underscores to match the convention of peer prefixed
				// metadata fields (e.g. `NP_Registration_Date`, `NP_Last_Active`).
				$prefix              = $integration->get_metadata_prefix();
				$integration_contact['metadata'] = $integration_contact['metadata'] ?? [];
				$integration_contact['metadata'][ $prefix . 'Account_Deleted' ] = $flag_contact['metadata']['account_deleted'];
				// Re-inject the membership status too: it's a system-level deletion
				// signal that must reach the ESP regardless of outgoing-fields
				// config, same as Account_Deleted. But unlike Account_Deleted,
				// `membership_status` is itself a registered catalog field
				// ('Membership Status', declared by Legacy_Payment) — so on
				// legacy-era sites where it's selected, prepare_contact() may
				// already have emitted it under that spelling. Both can land in
				// the payload (`NP_Membership Status` alongside this re-injection's
				// `NP_Membership_Status`) — accepted duplication, since the signal
				// must never depend on selection state.
				$integration_contact['metadata'][ $prefix . 'Membership_Status' ] = $flag_contact['metadata']['membership_status'];

				// skip_lists: a deletion push must never add the deleted reader to
				// a list, or create them on one, so the un-retried cleanup below
				// stays a best-effort extra rather than the only thing standing
				// between a deleted reader and a list.
				$result = $integration->push_contact( $integration_contact, $context, null, [ 'skip_lists' => true ] );
				$log_id = self::log_push_attempt(
					$integration,
					[
						'operation'    => Push_Log::OPERATION_FLAG,
						'email'        => $email,
						'context'      => $context,
						'payload'      => $integration_contact,
						'result'       => $result,
						'direction'    => 'deletion',
						'max_attempts' => self::MAX_RETRIES + 1,
					]
				);
				if ( \is_wp_error( $result ) ) {
					$errors[] = sprintf( '[%s] %s', $integration_id, $result->get_error_message() );
					static::log( sprintf( 'Flag-push failed for integration "%s" of %s: %s', $integration_id, $email, $result->get_error_message() ) );
					// Stash the already-prepared payload so the retry re-pushes the
					// exact contact (prefix + Account_Deleted re-injection) without
					// rebuilding it from a user that no longer exists.
					$error_class = self::schedule_deletion_retry( $integration_id, 'flag', $email, $integration_contact, $context, 0, $result, $log_id );
					/** This action is documented above in the 'delete' branch of this method. */
					do_action(
						'newspack_sync_contact_failed',
						[
							'integration_id' => $integration_id,
							'contact'        => $flag_contact,
							'context'        => $context,
							'reason'         => $result->get_error_message(),
							'mode'           => 'flag',
							'error_class'    => $error_class,
						]
					);
					if ( self::$current_as_action_id ) {
						\ActionScheduler_Logger::instance()->log(
							self::$current_as_action_id,
							sprintf( 'Flag-push failed for integration "%s" of %s: %s', $integration_id, $email, $result->get_error_message() )
						);
					}
				} else {
					$unsynced_fields = self::report_unsynced_flag_fields( $integration, $email, $context, $result );
					$success_message = empty( $unsynced_fields )
						? sprintf( 'Flag-push succeeded for integration "%s" of %s.', $integration_id, $email )
						: sprintf( 'Flag-push succeeded for integration "%s" of %s, without these fields: %s.', $integration_id, $email, implode( ', ', $unsynced_fields ) );
					static::log( $success_message );
					if ( self::$current_as_action_id ) {
						\ActionScheduler_Logger::instance()->log( self::$current_as_action_id, $success_message );
					}
				}

				// List cleanup is independent of whether the flag metadata push
				// landed: the reader must stop receiving outreach either way.
				// No retry scheduling here — parity with the legacy deletion
				// path this replaces; retry hardening is tracked separately.
				$cleanup_result = $integration->flag_deletion_cleanup( $email );
				if ( \is_wp_error( $cleanup_result ) ) {
					$errors[] = sprintf( '[%s] %s', $integration_id, $cleanup_result->get_error_message() );
					static::log( sprintf( 'Flag-deletion cleanup failed for integration "%s" of %s: %s', $integration_id, $email, $cleanup_result->get_error_message() ) );
					// Only when the push reached the integration: it landed,
					// landed without some fields, or came back benign. A push that
					// failed is already on the row and must not be overwritten, and
					// a transient one is retried, and the retry that ends the chain
					// runs the cleanup again. The other outcomes have no retry
					// behind them, so nothing else would record that the reader is
					// still on a list.
					$push_was_benign = \is_wp_error( $result ) && 'benign' === $error_class;
					if ( ! \is_wp_error( $result ) || $push_was_benign ) {
						$reason = $push_was_benign
							? 'The contact was already deleted at the integration, but removing the reader from lists failed: %s'
							: 'The deletion flag reached the integration, but removing the reader from lists failed: %s';
						Push_Log::mark_failed( $log_id, 'flag_cleanup_failed', sprintf( $reason, $cleanup_result->get_error_message() ) );
					}
				} else {
					static::log( sprintf( 'Flag-deletion cleanup succeeded for integration "%s" of %s.', $integration_id, $email ) );
				}
			} else {
				static::log( sprintf( 'Unknown handling mode "%s" for integration "%s"; skipping.', $mode, $integration_id ) );
			}
		}

		if ( ! empty( $errors ) ) {
			return new \WP_Error( 'newspack_esp_delete_failed', implode( '; ', $errors ) );
		}
		return true;
	}

	/**
	 * Whether an integration provides its own flag_deletion_cleanup(),
	 * rather than inheriting the base no-op.
	 *
	 * Flag-mode deletion is gated on this: the cleanup is the half of the
	 * contract that stops outreach to the deleted reader, and an integration
	 * lands in flag mode precisely because it cannot hard-delete — so one
	 * that also cannot clean up must not receive the flag push at all.
	 *
	 * @param Integration $integration The integration instance.
	 *
	 * @return bool
	 */
	private static function implements_flag_deletion_cleanup( Integration $integration ) {
		return Integration::class !== ( new \ReflectionMethod( $integration, 'flag_deletion_cleanup' ) )->getDeclaringClass()->getName();
	}

	/**
	 * Report a deletion flag the provider saved without its deletion fields.
	 *
	 * A Mailchimp audience at its merge field cap accepts the flag push but
	 * leaves out the fields it has no room for, and the deletion fields are
	 * the likely ones, since they are created on first use. The push log row
	 * records the gap, but a publisher who processes deletions by those
	 * fields never sees the contact, and a retry would meet the same cap. So
	 * it is reported as a config failure, which outlasts the row once it is
	 * pruned. Any other field left out is not a deletion problem, and is only
	 * named in the log.
	 *
	 * @param Integration $integration The integration the flag was pushed to.
	 * @param string      $email       Email of the deleted reader.
	 * @param string      $context     The sync context.
	 * @param mixed       $result      The flag push result.
	 *
	 * @return string[] Every field the provider left out, empty when it saved them all.
	 */
	private static function report_unsynced_flag_fields( Integration $integration, string $email, string $context, mixed $result ): array {
		if ( ! \is_array( $result ) || empty( $result['unsynced_fields'] ) ) {
			return [];
		}
		$unsynced_fields = array_values( (array) $result['unsynced_fields'] );
		// Matched by suffix rather than the current prefix: a retry pushes the
		// keys it prepared first, so a prefix changed during the backoff
		// would otherwise hide the gap.
		$missing_flags = array_values(
			array_filter(
				$unsynced_fields,
				fn( $field ) => \is_string( $field ) && ( str_ends_with( $field, 'Account_Deleted' ) || str_ends_with( $field, 'Membership_Status' ) )
			)
		);
		if ( ! empty( $missing_flags ) ) {
			/** This action is documented in schedule_deletion_retry(). */
			do_action(
				'newspack_sync_permanent_failure',
				[
					'integration_id' => $integration->get_id(),
					'email'          => $email,
					'mode'           => 'flag',
					'context'        => $context,
					'reason'         => sprintf( 'The provider saved the deletion flag without these fields: %s.', implode( ', ', $missing_flags ) ),
					'error_class'    => 'permanent_config',
				]
			);
		}
		return $unsynced_fields;
	}

	/**
	 * Classify an ESP sync error to decide retry behavior.
	 *
	 * Matches against every message carried by the error — the ESP layer
	 * aggregates messages (invalid-list errors, exception detail) ahead of the
	 * provider's own error, so reading only the first message would miss a
	 * real signature exactly when a site is misconfigured. On the deletion path,
	 * an error whose only code is Integration::CONTACT_NOT_FOUND_ERROR_CODE is
	 * benign whatever its message. On the push path, an error no signature
	 * matches is a config failure when it carries a 401, 402 or 403 status:
	 * only the ESP account answers those, for every contact alike. A deletion
	 * keeps retrying such an error through the backoff instead, since no later
	 * event re-sends a deletion, and the same goes for a deletion whose message
	 * names an account problem, such as "payment required".
	 *
	 * @param string|\WP_Error $error     The error from a failed push.
	 * @param string           $direction The sync direction: 'push' (default) or 'deletion'.
	 *                                    Deletion uses its own signature map because some
	 *                                    push-oriented classes invert their meaning on the
	 *                                    removal path.
	 * @return string One of 'permanent_contact', 'permanent_config', 'benign', or 'transient'.
	 */
	private static function classify_error( $error, $direction = 'push' ) {
		// An integration answers with this code when it holds no contact for the
		// reader. A deletion has nothing left to remove or flag then, and no retry
		// can make the contact appear. Only as the error's sole code: alongside
		// another failure, that failure decides.
		if ( 'deletion' === $direction && $error instanceof \WP_Error && [ Integration::CONTACT_NOT_FOUND_ERROR_CODE ] === $error->get_error_codes() ) {
			return 'benign';
		}

		$message  = $error instanceof \WP_Error ? implode( ' ', $error->get_error_messages() ) : (string) $error;
		$haystack = strtolower( $message );

		$signature_map = 'deletion' === $direction ? self::DELETION_ERROR_SIGNATURES : self::ERROR_SIGNATURES;
		foreach ( $signature_map as $class => $signatures ) {
			foreach ( $signatures as $signature ) {
				if ( str_contains( $haystack, $signature ) ) {
					return $class;
				}
			}
		}

		if ( 'deletion' !== $direction && $error instanceof \WP_Error && Integration::has_account_status( $error ) ) {
			return 'permanent_config';
		}

		return 'transient';
	}

	/**
	 * Schedule a retry for a failed integration sync via ActionScheduler.
	 *
	 * @param string           $integration_id The integration ID.
	 * @param int              $user_id        The WordPress user ID (0 when the contact has no
	 *                                         resolvable WP user).
	 * @param string           $context        The sync context.
	 * @param int              $retry_count    Current retry count (0 = first failure).
	 * @param string|\WP_Error $error          The error from the failure.
	 * @param string           $previous_email Optional. Previous email for email-change retries.
	 * @param int              $log_id         Optional. The push log row of this sync, carried by the
	 *                                         retry so its attempt lands on the same row.
	 *
	 * @return int The scheduled retry's action ID, or 0 when the failure is not retried.
	 */
	private static function schedule_integration_retry( $integration_id, $user_id, $context, $retry_count, $error, $previous_email = '', $log_id = 0 ) {
		$error_message = $error instanceof \WP_Error ? $error->get_error_message() : (string) $error;
		$error_class   = self::classify_error( $error );

		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return 0;
		}

		// Classification handling runs before the user-existence bail below so
		// benign and permanent results — including the actionable permanent_config
		// alert — apply even to syncs without a resolvable WP user (guest
		// checkouts, users deleted mid-flight).
		$user       = ! empty( $user_id ) ? get_userdata( $user_id ) : false;
		$user_email = $user ? $user->user_email : 'unknown';

		if ( 'benign' === $error_class ) {
			static::log(
				sprintf(
					'Skipping retry for integration "%s" sync of user %d (%s); ESP reports contact already synced. Detail: %s',
					$integration_id,
					$user_id,
					$user_email,
					$error_message
				)
			);
			if ( self::$current_as_action_id ) {
				\ActionScheduler_Logger::instance()->log(
					self::$current_as_action_id,
					'Benign result (contact already synced); retry chain deliberately ended.'
				);
			}
			return 0;
		}
		if ( 'transient' !== $error_class ) {
			static::log(
				sprintf(
					'Permanent %s failure for integration "%s" sync of user %d (%s); not retrying. Error: %s',
					$error_class,
					$integration_id,
					$user_id,
					$user_email,
					$error_message
				)
			);
			if ( self::$current_as_action_id ) {
				\ActionScheduler_Logger::instance()->log(
					self::$current_as_action_id,
					sprintf( 'Permanent failure (%s); not retrying.', $error_class )
				);
			}
			if ( 'permanent_config' === $error_class ) {
				/**
				 * Fires when a contact sync fails with a permanent config-level
				 * error (an ESP account that is disabled, unpaid or rejects the
				 * site's credentials), which no retry can fix. Permanent
				 * contact-data errors are skipped silently on this path — the
				 * contact re-syncs on the reader's next event; only actionable
				 * config failures are surfaced. (The deletion
				 * path also fires this hook, with a `mode` in place of
				 * `user_id` — see schedule_deletion_retry() and
				 * report_unsynced_flag_fields().)
				 *
				 * @param array $alert_data {
				 *     Alert data.
				 *
				 *     @type string $integration_id The integration that failed.
				 *     @type int    $user_id        The WordPress user ID (0 when the contact
				 *                                  has no resolvable WP user).
				 *     @type string $email          The contact's email address; empty when no
				 *                                  WP user could be resolved.
				 *     @type string $context        The sync context.
				 *     @type string $reason         The final error message.
				 *     @type string $error_class    'permanent_config' on this path.
				 * }
				 */
				do_action(
					'newspack_sync_permanent_failure',
					[
						'integration_id' => $integration_id,
						'user_id'        => $user_id,
						'email'          => $user ? $user->user_email : '',
						'context'        => $context,
						'reason'         => $error_message,
						'error_class'    => $error_class,
					]
				);
			}
			return 0;
		}

		if ( ! $user ) {
			static::log( sprintf( 'Cannot schedule retry for integration "%s": user %d not found.', $integration_id, $user_id ) );
			return 0;
		}

		$next_retry = $retry_count + 1;
		if ( $next_retry > self::MAX_RETRIES ) {
			static::log(
				sprintf(
					'Max retries (%d) reached for integration "%s" sync of user %d (%s). Giving up. Last error: %s',
					self::MAX_RETRIES,
					$integration_id,
					$user_id,
					$user_email,
					$error_message
				)
			);
			if ( self::$current_as_action_id ) {
				\ActionScheduler_Logger::instance()->log(
					self::$current_as_action_id,
					'Max retries exhausted.'
				);
			}
			/**
			 * Fires when a contact sync integration has exhausted all retry attempts.
			 *
			 * @param array $alert_data {
			 *     Alert data.
			 *
			 *     @type string $integration_id The integration that failed.
			 *     @type int    $user_id        The WordPress user ID.
			 *     @type string $context        The sync context.
			 *     @type int    $retry_count    Total retries attempted.
			 *     @type string $reason         The final error message.
			 * }
			 */
			do_action(
				'newspack_sync_retry_exhausted',
				[
					'integration_id' => $integration_id,
					'user_id'        => $user_id,
					'context'        => $context,
					'retry_count'    => self::MAX_RETRIES,
					'reason'         => $error_message,
				]
			);
			return 0;
		}

		$backoff_index   = min( $retry_count, count( self::RETRY_BACKOFF ) - 1 );
		$backoff_seconds = self::RETRY_BACKOFF[ $backoff_index ];

		$retry_data = [
			'integration_id' => $integration_id,
			'user_id'        => $user_id,
			'context'        => $context,
			'retry_count'    => $next_retry,
			'max_retries'    => self::MAX_RETRIES,
			'reason'         => $error_message,
			'previous_email' => $previous_email,
			'log_id'         => (int) $log_id,
		];

		$action_id = \as_schedule_single_action(
			time() + $backoff_seconds,
			self::RETRY_HOOK,
			[ $retry_data ],
			Integrations::get_action_group( $integration_id )
		);
		Push_Log::mark_retrying( (int) $log_id, (int) $action_id );

		static::log(
			sprintf(
				'Scheduled retry %d/%d for integration "%s" sync of user %d (%s) in %ds. Error: %s',
				$next_retry,
				self::MAX_RETRIES,
				$integration_id,
				$user_id,
				$user_email,
				$backoff_seconds,
				$error_message
			)
		);
		return (int) $action_id;
	}

	/**
	 * Execute an integration sync retry from ActionScheduler.
	 *
	 * @param array $retry_data The retry data containing integration_id, user_id, context, and retry_count.
	 *
	 * @throws \Exception When the final retry fails, so ActionScheduler marks the action as "failed".
	 */
	public static function execute_integration_retry( $retry_data ) {
		if ( ! is_array( $retry_data ) || empty( $retry_data['integration_id'] ) || empty( $retry_data['user_id'] ) ) {
			Logger::log( 'Invalid integration retry data received from Action Scheduler.', 'NEWSPACK-SYNC', 'error' );
			return;
		}

		$integration_id = $retry_data['integration_id'];
		$user_id        = $retry_data['user_id'];
		$context        = $retry_data['context'] ?? static::$context;
		$retry_count    = $retry_data['retry_count'] ?? 1;
		$previous_email = $retry_data['previous_email'] ?? '';
		$log_id         = (int) ( $retry_data['log_id'] ?? 0 );

		// Each early return below ends the chain without pushing, so it ends the
		// push log row too: nothing else will ever update it.
		$user = \get_userdata( $user_id );
		if ( ! $user ) {
			Logger::log( sprintf( 'User %d not found on retry %d.', $user_id, $retry_count ), 'NEWSPACK-SYNC', 'error' );
			Push_Log::mark_failed( $log_id, 'retry_aborted', 'The reader account no longer exists.' );
			return;
		}

		$contact = self::get_contact_data( $user_id );
		if ( is_wp_error( $contact ) ) {
			Logger::log( sprintf( 'Error getting contact data for user %d on retry %d: %s', $user_id, $retry_count, $contact->get_error_message() ), 'NEWSPACK-SYNC', 'error' );
			Push_Log::mark_failed( $log_id, 'retry_aborted', sprintf( 'The contact could not be rebuilt: %s', $contact->get_error_message() ) );
			return;
		}

		$integration = Integrations::get_integration( $integration_id );
		if ( ! $integration ) {
			Logger::log( sprintf( 'Integration "%s" not found on retry %d.', $integration_id, $retry_count ), 'NEWSPACK-SYNC', 'error' );
			Push_Log::mark_failed( $log_id, 'retry_aborted', 'The integration is no longer registered.' );
			return;
		}

		// The registry still returns a card disabled on Audience → Integrations,
		// and disabling one leaves its pending retries queued. This is what
		// stops them from pushing.
		if ( ! Integrations::is_enabled( $integration_id ) ) {
			static::log( sprintf( 'Integration "%s" disabled on retry %d; aborting retry chain.', $integration_id, $retry_count ) );
			Push_Log::mark_failed( $log_id, 'retry_aborted', 'The integration is disabled.' );
			return;
		}

		if ( ! $integration->is_set_up() ) {
			static::log( sprintf( 'Integration "%s" no longer set up on retry %d; aborting retry chain.', $integration_id, $retry_count ) );
			Push_Log::mark_failed( $log_id, 'retry_aborted', 'The integration is no longer set up.' );
			return;
		}

		if ( ! $integration->is_push_enabled() ) {
			static::log( sprintf( 'Outbound sync disabled for integration "%s" on retry %d; aborting retry chain.', $integration_id, $retry_count ) );
			Push_Log::mark_failed( $log_id, 'retry_aborted', 'Outbound sync is paused for this integration.' );
			return;
		}

		static::log( sprintf( 'Executing retry %d/%d for integration "%s" sync of user %d (%s).', $retry_count, self::MAX_RETRIES, $integration_id, $user_id, $contact['email'] ?? 'unknown' ) );

		// get_contact_data() already normalizes the contact when WooCommerce is
		// active, via get_contact_with_metadata(); normalizing again here would
		// fire `newspack_esp_sync_normalize_contact` a second time per retry,
		// double-applying any non-idempotent publisher callback. Without
		// WooCommerce, get_contact_data() early-returns before that call, so
		// the filter never fires here — but enrichment is a no-op on that path
		// too, since metadata is empty regardless.
		/** This filter is documented in includes/reader-activation/sync/class-contact-sync.php */
		$contact = \apply_filters( 'newspack_esp_sync_contact', $contact, $context );

		// Reconstruct existing_contact for email-change retries so integrations
		// can upsert against the previous email address.
		$existing_contact = null;
		if ( ! empty( $previous_email ) ) {
			$existing_contact = array_merge( $contact, [ 'email' => $previous_email ] );
		}

		$integration_contact = $integration->prepare_contact( $contact );
		$result              = $integration->push_contact( $integration_contact, $context, $existing_contact );
		$logged_row_id       = self::log_push_attempt(
			$integration,
			[
				'log_id'       => $log_id,
				'operation'    => Push_Log::OPERATION_UPSERT,
				'email'        => $integration_contact['email'] ?? $user->user_email,
				'user_id'      => $user_id,
				'context'      => $context,
				'payload'      => '' === (string) $previous_email ? $integration_contact : array_merge( $integration_contact, [ 'previous_email' => $previous_email ] ),
				'result'       => $result,
				'attempts'     => (int) $retry_count + 1,
				'max_attempts' => self::MAX_RETRIES + 1,
			]
		);
		// A failed log write answers 0. Keep the row this chain started on, so
		// the next retry still lands there instead of opening a second row and
		// leaving the first stuck retrying.
		if ( $logged_row_id > 0 ) {
			$log_id = $logged_row_id;
		}
		if ( \is_wp_error( $result ) ) {
			$error_messages = implode( '; ', $result->get_error_messages() );
			static::log(
				sprintf(
					'Retry %d failed for integration "%s" sync of user %d (%s): %s',
					$retry_count,
					$integration_id,
					$user_id,
					$contact['email'] ?? 'unknown',
					$error_messages
				)
			);
			self::schedule_integration_retry(
				$integration_id,
				$user_id,
				$context,
				$retry_count,
				$result,
				$previous_email,
				$log_id
			);
			$error_message = sprintf(
				'Retry %d/%d failed for integration "%s" sync of user %d (%s): %s',
				$retry_count,
				self::MAX_RETRIES,
				$integration_id,
				$user_id,
				$contact['email'] ?? 'unknown',
				$error_messages
			);
			if ( self::$current_as_action_id ) {
				\ActionScheduler_Logger::instance()->log(
					self::$current_as_action_id,
					$error_message
				);
			}
			// Only throw on the last retry so ActionScheduler marks it as "failed".
			// Intermediate retries schedule the next attempt and complete normally.
			// A benign result is an effectively-synced outcome, not a failure, so
			// its deliberately-ended chain must not mark the action as failed.
			if ( $retry_count >= self::MAX_RETRIES && 'benign' !== self::classify_error( $result ) ) {
				throw new \Exception( esc_html( $error_message ) );
			}
		} else {
			$success_message = sprintf(
				'Retry %d/%d succeeded for integration "%s" sync of user %d (%s).',
				$retry_count,
				self::MAX_RETRIES,
				$integration_id,
				$user_id,
				$contact['email'] ?? 'unknown'
			);
			static::log( $success_message );
			if ( self::$current_as_action_id ) {
				\ActionScheduler_Logger::instance()->log( self::$current_as_action_id, $success_message );
			}
		}
	}

	/**
	 * Schedule a retry for a failed deletion sync via ActionScheduler.
	 *
	 * Mirrors schedule_integration_retry() but keys on email + mode + payload,
	 * since the WP user is gone by the time we get here.
	 *
	 * @param string           $integration_id The integration ID.
	 * @param string           $mode           Deletion mode: 'delete' or 'flag'.
	 * @param string           $email          Email of the deleted reader.
	 * @param array            $contact        Prepared flag-mode contact payload (empty in delete mode).
	 * @param string           $context        The sync context.
	 * @param int              $retry_count    Current retry count (0 = first failure).
	 * @param string|\WP_Error $error          The error from the failure.
	 * @param int              $log_id         Optional. The push log row of this deletion, carried by
	 *                                         the retry so its attempt lands on the same row.
	 *
	 * @return string The error classification that decided the retry handling — one of
	 *                'benign', 'permanent_contact' or 'transient'.
	 *                Callers use 'benign' to detect a deliberately-ended retry chain.
	 */
	private static function schedule_deletion_retry( $integration_id, $mode, $email, $contact, $context, $retry_count, $error, $log_id = 0 ) {
		$error_message = $error instanceof \WP_Error ? $error->get_error_message() : (string) $error;
		$error_class   = self::classify_error( $error, 'deletion' );

		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return $error_class;
		}

		if ( 'benign' === $error_class ) {
			static::log(
				sprintf(
					'Skipping retry for deletion (%s) sync of %s in integration "%s"; ESP reports the contact is already gone. Detail: %s',
					$mode,
					$email,
					$integration_id,
					$error_message
				)
			);
			if ( self::$current_as_action_id ) {
				\ActionScheduler_Logger::instance()->log(
					self::$current_as_action_id,
					'Benign result (contact already gone from the ESP); retry chain deliberately ended.'
				);
			}
			return $error_class;
		}
		if ( 'transient' !== $error_class ) {
			static::log(
				sprintf(
					'Permanent %s failure for deletion (%s) sync of %s in integration "%s"; not retrying. Error: %s',
					$error_class,
					$mode,
					$email,
					$integration_id,
					$error_message
				)
			);
			if ( self::$current_as_action_id ) {
				\ActionScheduler_Logger::instance()->log(
					self::$current_as_action_id,
					sprintf( 'Permanent failure (%s); not retrying.', $error_class )
				);
			}
			/**
			 * Fires when a deletion sync fails with a permanent (non-retryable) error.
			 *
			 * Mirrors `newspack_sync_permanent_failure` on the contact-sync path
			 * (documented in includes/reader-activation/sync/class-contact-sync.php)
			 * with two differences: the payload substitutes `mode` for `user_id`,
			 * since the WP user is already gone, and the hook also fires
			 * for permanent contact-data errors — a skipped deletion retry has no
			 * natural re-trigger, so the dropped deletion signal must stay
			 * observable. It also fires, as `permanent_config` in flag mode, for
			 * a flag the provider saved without its deletion fields (see
			 * report_unsynced_flag_fields()).
			 *
			 * @param array $alert_data {
			 *     Alert data.
			 *
			 *     @type string $integration_id The integration that failed.
			 *     @type string $email          Email of the deleted reader.
			 *     @type string $mode           Deletion mode: 'delete' or 'flag'.
			 *     @type string $context        The sync context.
			 *     @type string $reason         The final error message.
			 *     @type string $error_class    'permanent_config' or 'permanent_contact'.
			 * }
			 */
			do_action(
				'newspack_sync_permanent_failure',
				[
					'integration_id' => $integration_id,
					'email'          => $email,
					'mode'           => $mode,
					'context'        => $context,
					'reason'         => $error_message,
					'error_class'    => $error_class,
				]
			);
			return $error_class;
		}

		$next_retry = $retry_count + 1;
		if ( $next_retry > self::MAX_RETRIES ) {
			static::log(
				sprintf(
					'Max retries (%d) reached for deletion (%s) sync of %s in integration "%s". Giving up. Last error: %s',
					self::MAX_RETRIES,
					$mode,
					$email,
					$integration_id,
					$error_message
				)
			);
			if ( self::$current_as_action_id ) {
				\ActionScheduler_Logger::instance()->log(
					self::$current_as_action_id,
					'Max retries exhausted.'
				);
			}
			/**
			 * Fires when a deletion sync has exhausted all retry attempts.
			 *
			 * Mirrors `newspack_sync_retry_exhausted` for the regular sync path; the
			 * `mode` field carries the deletion handling mode (`delete` or `flag`).
			 *
			 * @param array $alert_data {
			 *     Alert data.
			 *
			 *     @type string $integration_id The integration that failed.
			 *     @type string $email          Email of the deleted reader.
			 *     @type string $mode           Deletion mode: 'delete' or 'flag'.
			 *     @type string $context        The sync context.
			 *     @type int    $retry_count    Total retries attempted.
			 *     @type string $reason         The final error message.
			 * }
			 */
			do_action(
				'newspack_sync_retry_exhausted',
				[
					'integration_id' => $integration_id,
					'email'          => $email,
					'mode'           => $mode,
					'context'        => $context,
					'retry_count'    => self::MAX_RETRIES,
					'reason'         => $error_message,
				]
			);
			return $error_class;
		}

		$backoff_index   = min( $retry_count, count( self::RETRY_BACKOFF ) - 1 );
		$backoff_seconds = self::RETRY_BACKOFF[ $backoff_index ];

		$retry_data = [
			'integration_id' => $integration_id,
			'mode'           => $mode,
			'email'          => $email,
			'contact'        => $contact,
			'context'        => $context,
			'retry_count'    => $next_retry,
			'max_retries'    => self::MAX_RETRIES,
			'reason'         => $error_message,
			'log_id'         => (int) $log_id,
		];

		$action_id = \as_schedule_single_action(
			time() + $backoff_seconds,
			self::RETRY_DELETION_HOOK,
			[ $retry_data ],
			Integrations::get_action_group( $integration_id )
		);
		Push_Log::mark_retrying( (int) $log_id, (int) $action_id );

		static::log(
			sprintf(
				'Scheduled retry %d/%d for deletion (%s) sync of %s in integration "%s" in %ds. Error: %s',
				$next_retry,
				self::MAX_RETRIES,
				$mode,
				$email,
				$integration_id,
				$backoff_seconds,
				$error_message
			)
		);
		return $error_class;
	}

	/**
	 * Execute a deletion-sync retry from ActionScheduler.
	 *
	 * @param array $retry_data The retry data containing integration_id, mode, email, contact, context, and retry_count.
	 *
	 * @throws \Exception When the final retry fails, so ActionScheduler marks the action as "failed".
	 */
	public static function execute_deletion_retry( $retry_data ) {
		if (
			! is_array( $retry_data )
			|| empty( $retry_data['integration_id'] )
			|| empty( $retry_data['email'] )
			|| empty( $retry_data['mode'] )
		) {
			Logger::log( 'Invalid deletion retry data received from Action Scheduler.', 'NEWSPACK-SYNC', 'error' );
			return;
		}

		$integration_id = $retry_data['integration_id'];
		$mode           = $retry_data['mode'];
		$email          = $retry_data['email'];
		$contact        = isset( $retry_data['contact'] ) && is_array( $retry_data['contact'] ) ? $retry_data['contact'] : [];
		$context        = $retry_data['context'] ?? static::$context;
		$retry_count    = $retry_data['retry_count'] ?? 1;
		$log_id         = (int) ( $retry_data['log_id'] ?? 0 );

		// Each early return below ends the chain without reaching the provider,
		// so it ends the push log row too: a deletion has no later event to
		// re-trigger it.
		$integration = Integrations::get_integration( $integration_id );
		if ( ! $integration ) {
			Logger::log( sprintf( 'Integration "%s" not found on deletion retry %d.', $integration_id, $retry_count ), 'NEWSPACK-SYNC', 'error' );
			Push_Log::mark_failed( $log_id, 'retry_aborted', 'The integration is no longer registered.' );
			return;
		}

		// The registry still returns a card disabled on Audience → Integrations,
		// and disabling one leaves its pending retries queued. This is what
		// stops them from pushing.
		if ( ! Integrations::is_enabled( $integration_id ) ) {
			static::log( sprintf( 'Integration "%s" disabled on deletion retry %d; aborting retry chain.', $integration_id, $retry_count ) );
			Push_Log::mark_failed( $log_id, 'retry_aborted', 'The integration is disabled.' );
			return;
		}

		if ( ! $integration->is_set_up() ) {
			static::log( sprintf( 'Integration "%s" no longer set up on deletion retry %d; aborting retry chain.', $integration_id, $retry_count ) );
			Push_Log::mark_failed( $log_id, 'retry_aborted', 'The integration is no longer set up.' );
			return;
		}

		if ( ! $integration->is_push_enabled() ) {
			static::log( sprintf( 'Outbound sync disabled for integration "%s" on deletion retry %d; aborting retry chain.', $integration_id, $retry_count ) );
			Push_Log::mark_failed( $log_id, 'retry_aborted', 'Outbound sync is paused for this integration.' );
			return;
		}

		static::log( sprintf( 'Executing retry %d/%d for deletion (%s) sync of %s in integration "%s".', $retry_count, self::MAX_RETRIES, $mode, $email, $integration_id ) );

		if ( 'delete' === $mode ) {
			$result = $integration->delete_contact( $email );
		} elseif ( 'flag' === $mode ) {
			// Same skip_lists as the original flag push: the retry must not
			// add the reader to a list either.
			$result = $integration->push_contact( $contact, $context, null, [ 'skip_lists' => true ] );
		} else {
			Logger::log( sprintf( 'Unknown deletion retry mode "%s" for integration "%s".', $mode, $integration_id ), 'NEWSPACK-SYNC', 'error' );
			Push_Log::mark_failed( $log_id, 'retry_aborted', 'The deletion handling mode is no longer recognized.' );
			return;
		}

		$logged_row_id = self::log_push_attempt(
			$integration,
			[
				'log_id'       => $log_id,
				'operation'    => 'delete' === $mode ? Push_Log::OPERATION_DELETE : Push_Log::OPERATION_FLAG,
				'email'        => $email,
				'context'      => $context,
				'payload'      => 'flag' === $mode ? $contact : null,
				'result'       => $result,
				'direction'    => 'deletion',
				'attempts'     => (int) $retry_count + 1,
				'max_attempts' => self::MAX_RETRIES + 1,
			]
		);
		// A failed log write answers 0. Keep the row this chain started on, so
		// the next retry still lands there instead of opening a second row and
		// leaving the first stuck retrying.
		if ( $logged_row_id > 0 ) {
			$log_id = $logged_row_id;
		}

		$push_was_benign = false;
		$chain_ends      = true;
		if ( \is_wp_error( $result ) ) {
			$error_messages = implode( '; ', $result->get_error_messages() );
			static::log(
				sprintf(
					'Retry %d failed for deletion (%s) sync of %s in integration "%s": %s',
					$retry_count,
					$mode,
					$email,
					$integration_id,
					$error_messages
				)
			);
			$error_class     = self::schedule_deletion_retry( $integration_id, $mode, $email, $contact, $context, $retry_count, $result, $log_id );
			$push_was_benign = 'benign' === $error_class;
			// Only a transient failure below the cap schedules another retry.
			$chain_ends    = 'transient' !== $error_class || $retry_count >= self::MAX_RETRIES;
			$error_message = sprintf(
				'Retry %d/%d failed for deletion (%s) sync of %s in integration "%s": %s',
				$retry_count,
				self::MAX_RETRIES,
				$mode,
				$email,
				$integration_id,
				$error_messages
			);
			if ( self::$current_as_action_id ) {
				\ActionScheduler_Logger::instance()->log( self::$current_as_action_id, $error_message );
			}
		} else {
			$unsynced_fields = 'flag' === $mode ? self::report_unsynced_flag_fields( $integration, $email, $context, $result ) : [];
			$success_message = sprintf(
				'Retry %d/%d succeeded for deletion (%s) sync of %s in integration "%s"%s.',
				$retry_count,
				self::MAX_RETRIES,
				$mode,
				$email,
				$integration_id,
				empty( $unsynced_fields ) ? '' : ', without these fields: ' . implode( ', ', $unsynced_fields )
			);
			static::log( $success_message );
			if ( self::$current_as_action_id ) {
				\ActionScheduler_Logger::instance()->log( self::$current_as_action_id, $success_message );
			}
		}

		// The retry that ends the chain runs the cleanup again, whatever its push
		// answered. The first attempt leaves a failed cleanup off the row for
		// this retry to settle, and the retried push can re-attach the
		// reader to lists: `skip_lists` is advisory, and an integration on the
		// three-argument contract never sees it. As on the original path, a
		// cleanup failure is logged, not retried.
		if ( 'flag' === $mode && $chain_ends ) {
			$cleanup_result = $integration->flag_deletion_cleanup( $email );
			if ( \is_wp_error( $cleanup_result ) ) {
				static::log( sprintf( 'Flag-deletion cleanup failed after retry %d for integration "%s" of %s: %s', $retry_count, $integration_id, $email, $cleanup_result->get_error_message() ) );
				// Only when the push reached the integration: it landed, landed
				// without some fields, or came back benign. A push that failed
				// already ended the row as failed, and the Sync Activity screen
				// would read `flag_cleanup_failed` on it as a push that was
				// delivered.
				if ( ! \is_wp_error( $result ) || $push_was_benign ) {
					$reason = $push_was_benign
						? 'The contact was already deleted at the integration, but removing the reader from lists failed: %s'
						: 'The deletion flag reached the integration, but removing the reader from lists failed: %s';
					Push_Log::mark_failed( $log_id, 'flag_cleanup_failed', sprintf( $reason, $cleanup_result->get_error_message() ) );
				}
			} else {
				static::log( sprintf( 'Flag-deletion cleanup succeeded after retry %d for integration "%s" of %s.', $retry_count, $integration_id, $email ) );
			}
		}

		// Only throw on the last retry so ActionScheduler marks it as "failed",
		// and only after the cleanup, which a failed last retry still runs.
		// Intermediate retries schedule the next attempt and complete normally.
		// A benign result (contact already gone from the ESP) is the deletion
		// end-state, not a failure, so its deliberately-ended chain must not
		// mark the action as failed.
		if ( \is_wp_error( $result ) && $retry_count >= self::MAX_RETRIES && ! $push_was_benign ) {
			throw new \Exception( esc_html( $error_message ) );
		}
	}

	/**
	 * Get the set of user IDs with pending sync retries in ActionScheduler.
	 *
	 * Useful for batch processing: fetch once, then check membership with isset()
	 * instead of calling has_pending_retries() per user.
	 *
	 * @return array<int, bool> Map keyed by user ID for O(1) lookup.
	 */
	public static function get_pending_retry_user_ids() {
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
		$user_ids = [];
		foreach ( $actions as $action ) {
			$args = $action->get_args();
			if ( ! empty( $args[0]['user_id'] ) ) {
				$user_ids[ (int) $args[0]['user_id'] ] = true;
			}
		}
		return $user_ids;
	}

	/**
	 * Check if a user has any pending sync retries in ActionScheduler.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return bool True if there are pending retries.
	 */
	public static function has_pending_retries( $user_id ) {
		return isset( self::get_pending_retry_user_ids()[ (int) $user_id ] );
	}

	/**
	 * Schedule a future sync.
	 *
	 * @param int    $user_id The user ID for the contact to sync.
	 * @param string $context The context of the sync.
	 * @param int    $delay   The delay in seconds.
	 */
	public static function schedule_sync( $user_id, $context, $delay ) {
		// Schedule another sync in $delay number of seconds.
		if ( ! is_int( $delay ) ) {
			return;
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		static::log(
			sprintf(
				// Translators: %s is the email address of the contact to synced.
				__( 'Scheduling secondary sync for contact %s.', 'newspack-plugin' ),
				$user->data->user_email
			),
			[
				'user_email' => $user->data->user_email,
				'user_id'    => $user_id,
				'context'    => $context,
			]
		);
		\wp_schedule_single_event( \time() + $delay, 'newspack_scheduled_esp_sync', [ $user_id, $context ] );
	}

	/**
	 * Handle a scheduled sync event.
	 *
	 * @param int    $user_id The user ID for the contact to sync.
	 * @param string $context The context of the sync.
	 */
	public static function scheduled_sync( $user_id, $context ) {
		// One queue runner can sync a reader twice, and these outlive the first sync.
		Group_Subscription::reset_cache();
		Sync\Contact_Metadata\Content_Gate::reset_cache();

		$contact = Sync\Metadata::get_contact_with_metadata( $user_id );
		if ( empty( $contact['email'] ) ) {
			return;
		}
		self::sync( $contact, $context );
	}

	/**
	 * Get contact data for syncing.
	 *
	 * @param int           $user_id The user ID.
	 * @param string[]|null $fields  Optional. Canonical field labels to restrict the computed
	 *                               metadata to. `null` computes every available field.
	 *
	 * @return array|\WP_Error The contact data or WP_Error.
	 */
	public static function get_contact_data( $user_id, $fields = null ) {
		$user = \get_userdata( $user_id );
		if ( ! $user ) {
			return new \WP_Error( 'newspack_esp_sync_contact', __( 'User not found.', 'newspack-plugin' ) );
		}

		if ( ! class_exists( '\WC_Customer' ) ) {
			// No WooCommerce customer to read from: the providers still compute
			// everything they can from the WordPress user alone (registration,
			// content access, ...).
			return Sync\Metadata::get_contact_with_metadata( $user, $fields );
		}
		$customer = new \WC_Customer( $user_id );
		if ( ! $customer || ! $customer->get_id() ) {
			return new \WP_Error(
				'newspack_esp_sync_contact',
				sprintf(
				// Translators: %d is the user ID.
					__( 'Customer with ID %d does not exist.', 'newspack-plugin' ),
					$user_id
				)
			);
		}

		// Ensure the customer has a billing address.
		if ( ! $customer->get_billing_email() && $customer->get_email() ) {
			$customer->set_billing_email( $customer->get_email() );
			$customer->save();
		}

		$contact = Sync\Metadata::get_contact_with_metadata( $customer, $fields );

		return $contact;
	}

	/**
	 * Given a user ID or WooCommerce Order, sync that reader's contact data to
	 * the connected ESP.
	 *
	 * @param int|\WC_order $user_id_or_order User ID or WC_Order object.
	 * @param string        $context          The context of the sync.
	 * @param bool          $is_dry_run       True if a dry run.
	 * @param array         $options          Optional. Sync options: `skip_lists` (bool),
	 *                                        `fields` (string[]|null, canonical labels) and
	 *                                        `existing_only` (bool). `fields` restricts both what
	 *                                        metadata is computed and what is pushed;
	 *                                        `skip_lists` adds the contact to no list;
	 *                                        `existing_only` restricts the push to contacts the
	 *                                        integration already has. `integration_id`
	 *                                        (string|null) restricts the push fan-out to a
	 *                                        single active integration; `exclude_integrations`
	 *                                        (string[]) leaves the listed integrations out.
	 *
	 * @return true|\WP_Error True if the contact was synced successfully, WP_Error otherwise. Under
	 *                        `existing_only`, a reader every integration declined comes back
	 *                        with `Integration::CONTACT_NOT_FOUND_ERROR_CODE`, which callers can
	 *                        treat as a skip.
	 */
	public static function sync_contact( $user_id_or_order, $context = '', $is_dry_run = false, $options = [] ) {
		// A dry run that only builds payloads reads no contacts at the
		// provider, so it may run where syncing is refused; an update-only one
		// reads each contact there, so it is gated like the wet run it previews.
		$reaches_provider = ! $is_dry_run || ! empty( $options['existing_only'] );
		$can_sync         = static::can_sync( true );
		if ( $reaches_provider && $can_sync->has_errors() ) {
			return $can_sync;
		}

		$is_order = $user_id_or_order instanceof \WC_Order;
		$order    = $is_order ? $user_id_or_order : false;
		$user_id  = $is_order ? $order->get_customer_id() : $user_id_or_order;
		$fields   = $options['fields'] ?? null;

		$contact = $is_order ? Sync\Metadata::get_contact_with_metadata( $order, $fields ) : self::get_contact_data( $user_id, $fields );
		if ( \is_wp_error( $contact ) || empty( $contact['email'] ) ) {
			return \is_wp_error( $contact ) ? $contact : new \WP_Error( 'newspack_esp_sync_contact', __( 'Contact email is empty.', 'newspack-plugin' ) );
		}

		if ( $is_dry_run ) {
			// A preview with custom options reports the outcome the run would
			// (an update-only skip included), so the CLI tally matches.
			$result = self::options_are_default( $options ) ? true : self::log_dry_run_with_options( $contact, $context, $options );
		} else {
			$result = self::sync( $contact, $context, null, $options );
		}

		if ( $result && ! \is_wp_error( $result ) ) {
			static::log(
				sprintf(
					// Translators: %1$s is the status and %2$s is the contact's email address.
					__( '%1$s contact data for %2$s.', 'newspack-plugin' ),
					$is_dry_run ? __( 'Would sync', 'newspack-plugin' ) : __( 'Synced', 'newspack-plugin' ),
					$contact['email']
				)
			);
		}

		return $result;
	}

	/**
	 * Log, per active integration, the field/list-scoped payload a `--dry-run`
	 * with custom options would push, and report the outcome the run would.
	 * Warns when scoping leaves no metadata to send (e.g. requested fields
	 * aren't enabled as outgoing for that integration).
	 *
	 * Under `existing_only` the preview performs the same existence read the
	 * run would — that is what previewing the skip means, and it is the one
	 * contact read a push dry run makes.
	 *
	 * @param array  $contact The computed contact data.
	 * @param string $context The sync context.
	 * @param array  $options Sync options (`skip_lists`, `fields`, `existing_only`).
	 *
	 * @return true|\WP_Error The outcome the run would report; see resolve_push_result().
	 */
	private static function log_dry_run_with_options( $contact, $context, $options ) {
		// Mirror the real push path (push_to_integrations): run the contact filter
		// before per-integration scoping so the preview reflects any metadata a
		// publisher filter contributes.
		/** This filter is documented in includes/reader-activation/sync/class-contact-sync.php. */
		$contact       = \apply_filters( 'newspack_esp_sync_contact', $contact, $context );
		$skip_lists    = ! empty( $options['skip_lists'] );
		$existing_only = ! empty( $options['existing_only'] );
		$integrations  = Integrations::get_active_configured_integrations();
		if ( ! empty( $options['integration_id'] ) ) {
			$integrations = array_intersect_key( $integrations, [ $options['integration_id'] => true ] );
		}
		if ( ! empty( $options['exclude_integrations'] ) ) {
			$integrations = array_diff_key( $integrations, array_flip( (array) $options['exclude_integrations'] ) );
		}
		$errors  = [];
		$skipped = [];
		$pushed  = 0;
		foreach ( $integrations as $integration_id => $integration ) {
			// The real push path skips integrations without an (enabled) push, so
			// report the skip rather than a payload the run would never send —
			// a preview that disagrees with the run defeats the point of --dry-run.
			if ( ! $integration->is_push_enabled() ) {
				static::log(
					sprintf(
						'[dry-run] SKIPPED integration "%s": %s.',
						$integration_id,
						$integration->supports_push() ? 'outbound sync is paused' : 'integration does not support outbound sync'
					)
				);
				continue;
			}

			$prepared = self::prepare_contact_for_integration( $integration, $contact, $options );
			$email    = $prepared['email'] ?? 'unknown';

			if ( $existing_only ) {
				if ( ! $integration->supports_contact_lookup() ) {
					$errors[] = sprintf( '[%s] %s', $integration_id, __( 'cannot check whether the contact exists, so the update-only run withheld the push.', 'newspack-plugin' ) );
					static::log( sprintf( '[dry-run] WITHHELD integration "%s" for %s: it cannot check for an existing contact (update-only run).', $integration_id, $email ) );
					continue;
				}
				$exists = self::check_existing_contact( $integration, $prepared['email'] ?? '' );
				if ( false === $exists ) {
					$skipped[] = $integration_id;
					static::log( sprintf( '[dry-run] SKIPPED integration "%s" for %s: no existing contact (update-only run).', $integration_id, $email ) );
					continue;
				}
				if ( \is_wp_error( $exists ) ) {
					$errors[] = sprintf( '[%s] %s', $integration_id, $exists->get_error_message() );
					static::log( sprintf( '[dry-run] ERROR checking for an existing contact at integration "%s" for %s: %s', $integration_id, $email, $exists->get_error_message() ) );
					continue;
				}
			}

			$pushed++;
			// Sync-control keys ride along with the push but are not fields.
			$metadata = array_diff_key( $prepared['metadata'] ?? [], array_flip( Metadata::SYNC_CONTROL_KEYS ) );
			static::log(
				sprintf(
					'[dry-run] %s → integration "%s": lists %s, %d field(s): %s',
					$email,
					$integration_id,
					$skip_lists ? 'skipped' : 'master list',
					count( $metadata ),
					implode( ', ', array_keys( $metadata ) )
				)
			);
			if ( ! empty( $options['fields'] ) && empty( $metadata ) ) {
				static::log(
					sprintf(
						'[dry-run] WARNING: no metadata to sync for integration "%s" — this reader likely has no values for the requested fields (the CLI pre-flight already confirmed they are enabled as outgoing fields).',
						$integration_id
					)
				);
			}
		}

		return self::resolve_push_result( $contact['email'] ?? 'unknown', $errors, $skipped, $pushed );
	}

	/**
	 * Run queued syncs.
	 *
	 * @return void
	 */
	public static function run_queued_syncs() {
		if ( empty( self::$queued_syncs ) ) {
			return;
		}

		// Restore the AS action ID so push_to_integrations() can log against it.
		$saved_action_id = self::$current_as_action_id;

		foreach ( self::$queued_syncs as $email => $queued_sync ) {
			// A deletion for this email ran earlier in the request. Never re-push it,
			// or a later event in the same batch would resurrect a deleted contact.
			if ( isset( self::$deleted_emails[ $email ] ) ) {
				continue;
			}
			self::$current_as_action_id = $queued_sync['as_action_id'] ?? null;

			$user = get_user_by( 'email', $email );
			$contact = null;
			if ( $user ) {
				// For existing users, get fresh contact data.
				$contact = self::get_contact_data( $user->ID );
			} else {
				// For deleted users, try to use the queued contact data directly; $user will return nothing.
				$contact = $queued_sync['contact'];
			}
			if ( ! $contact ) {
				continue;
			}
			$contexts = $queued_sync['contexts'];
			self::sync( $contact, implode( '; ', $contexts ) );
		}

		self::$current_as_action_id = $saved_action_id;
		self::$queued_syncs   = [];
		self::$deleted_emails = [];
	}
}
Contact_Sync::init_hooks();
