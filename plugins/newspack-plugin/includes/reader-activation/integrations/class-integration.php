<?php
/**
 * Base integration class for contact data syncing.
 *
 * @package Newspack
 */

namespace Newspack\Reader_Activation;

use Newspack\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Base Integration Class.
 *
 * This class should be extended by specific integration implementations.
 */
abstract class Integration {
	/**
	 * Map of ESP setting keys to their legacy option names.
	 *
	 * The account-deletion settings (`sync_account_deletion`, `account_deletion_handling`)
	 * are intentionally absent: they derive from the single legacy `sync_esp_delete`
	 * boolean with per-field logic rather than a straight value copy, so they are
	 * migrated by migrate_account_deletion_setting() instead.
	 *
	 * @var array<string, string>
	 */
	private static $legacy_option_map = [
		'mailchimp_audience_id'           => 'newspack_reader_activation_mailchimp_audience_id',
		'mailchimp_reader_default_status' => 'newspack_reader_activation_mailchimp_reader_default_status',
		'active_campaign_master_list'     => 'newspack_reader_activation_active_campaign_master_list',
		'constant_contact_list_id'        => 'newspack_reader_activation_constant_contact_list_id',
	];

	/**
	 * Legacy global option that the account-deletion settings migrate from.
	 *
	 * @var string
	 */
	const LEGACY_SYNC_DELETE_OPTION = 'newspack_reader_activation_sync_esp_delete';

	/**
	 * Option name prefix for storing enabled incoming metadata fields per integration.
	 *
	 * @var string
	 */
	const INCOMING_FIELDS_OPTION_PREFIX = 'newspack_integration_incoming_fields_';

	/**
	 * Option name prefix for storing enabled outgoing metadata fields per integration.
	 *
	 * @var string
	 */
	const OUTGOING_FIELDS_OPTION_PREFIX = 'newspack_integration_outgoing_fields_';

	/**
	 * Option name prefix for storing all integration settings.
	 *
	 * @var string
	 */
	const SETTINGS_OPTION_PREFIX = 'newspack_integration_settings_';

	/**
	 * Option name prefix for storing metadata prefix per integration.
	 *
	 * @var string
	 */
	const METADATA_PREFIX_OPTION_PREFIX = 'newspack_integration_metadata_prefix_';

	/**
	 * WP_Error code pull_contact_data() should return when the provider has no
	 * contact for the reader. Not a failure: no re-run can make an absent
	 * contact appear, so batch drivers count these readers as skipped rather
	 * than errored. The sync framework returns the same code for an update-only
	 * push that every integration declined, for the same reason.
	 *
	 * @var string
	 */
	const CONTACT_NOT_FOUND_ERROR_CODE = 'ras_contact_not_found';

	/**
	 * The unique identifier for this integration.
	 *
	 * @var string
	 */
	protected $id;

	/**
	 * The display name for this integration.
	 *
	 * @var string
	 */
	protected $name;

	/**
	 * A short description for this integration.
	 *
	 * @var string
	 */
	protected $description = '';

	/**
	 * Settings fields for this integration.
	 *
	 * @var array
	 */
	protected $settings_fields = [];

	/**
	 * Memoized return value of get_settings_fields().
	 *
	 * The declarations are stable for the life of the instance — the subclass
	 * half is already frozen in $settings_fields, and the base-class groups are
	 * built from per-instance capability flags — but rebuilding them costs a
	 * __() call per label and description. The direction toggles resolve through
	 * this array on every is_push_enabled()/is_pull_enabled() call, which run
	 * once per contact in sync loops, so the array is built once and reused.
	 * Reset by init(), the only place $settings_fields can change, and by
	 * register_webhook(), since an integration with endpoints gets more fields.
	 *
	 * @var array|null
	 */
	private $settings_fields_cache = null;

	/**
	 * The webhook endpoints this integration declared, by slug.
	 *
	 * @var array[]
	 */
	private $webhooks = [];

	/**
	 * Constructor.
	 *
	 * @param string $id          The unique identifier for this integration.
	 * @param string $name        The display name for this integration.
	 * @param string $description Optional. A short description for this integration.
	 */
	public function __construct( $id, $name, $description = '' ) {
		$this->id          = $id;
		$this->name        = $name;
		$this->description = $description;

		$this->settings_fields = $this->register_settings_fields();
	}

	/**
	 * Get the integration ID.
	 *
	 * @return string The integration ID.
	 */
	public function get_id() {
		return $this->id;
	}

	/**
	 * Get the integration name.
	 *
	 * @return string The integration name.
	 */
	public function get_name() {
		return $this->name;
	}

	/**
	 * Get the integration description.
	 *
	 * @return string The integration description.
	 */
	public function get_description() {
		return $this->description;
	}

	/**
	 * Whether this integration's external prerequisites are configured.
	 *
	 * Child classes should override this to check whether the third-party
	 * service or plugin the integration depends on is set up (e.g., API
	 * key entered, provider selected). Returns true by default.
	 *
	 * @return bool True if set up, false otherwise.
	 */
	public function is_set_up() {
		return true;
	}

	/**
	 * Whether the external service this integration depends on is connected.
	 *
	 * Distinct from is_set_up(): "connected" covers only the third-party
	 * prerequisite configured at its source (provider chosen, API key
	 * entered), while is_set_up() additionally requires the integration's
	 * own settings to be complete. The Integrations UI routes the card's
	 * primary action on this: not connected sends the user to get_setup_url(),
	 * connected-but-not-set-up sends them to the integration's settings view.
	 * Like is_set_up(), this is a stored-state check by contract — no live
	 * API calls. Returns true by default.
	 *
	 * @return bool True if connected, false otherwise.
	 */
	public function is_connected() {
		return true;
	}

	/**
	 * Why this integration cannot operate with the site's current configuration.
	 *
	 * A non-null string marks the integration as unsupported: the Integrations
	 * UI shows the string verbatim as the card's error badge and routes the
	 * primary action to get_setup_url(), and the REST layer refuses to enable
	 * the integration. Distinct from is_connected(): connected-but-unsupported
	 * means the external prerequisite exists but is incompatible with this
	 * integration (e.g. the newsletters provider is "manual", which has no API
	 * to sync contacts against). Returns null by default.
	 *
	 * @return string|null Reason the integration is unsupported, or null.
	 */
	public function get_unsupported_reason() {
		return null;
	}

	/**
	 * The primary action label to offer when get_unsupported_reason() returns a reason.
	 *
	 * Child classes that report an unsupported reason should override this to name
	 * the remedy, so the integrations UI does not have to carry per-integration copy.
	 * Only read when get_unsupported_reason() is non-null.
	 *
	 * @return string The action label.
	 */
	public function get_unsupported_action_label() {
		return __( 'Open settings', 'newspack-plugin' );
	}

	/**
	 * Get the URL where the user can set up this integration.
	 *
	 * Child classes should override this to return the admin page where
	 * the integration's prerequisites can be configured.
	 *
	 * @return string The setup URL, or empty string if not applicable.
	 */
	public function get_setup_url() {
		return '';
	}

	/**
	 * Get the slug identifying which brand icon the integration card should show.
	 *
	 * Child classes override this to name the connected vendor (e.g. the active
	 * ESP provider). The integrations UI maps the slug to a brand mark; a null
	 * return keeps the integration's generic icon.
	 *
	 * @return string|null The icon slug, or null for the generic icon.
	 */
	public function get_provider_slug() {
		return null;
	}

	/**
	 * Get the plugins this integration depends on, with their active status.
	 *
	 * Child classes should override this to declare any plugins that must be
	 * active for the integration to function. The integrations UI uses this
	 * to surface a "requirements" affordance on the integration card.
	 *
	 * Each entry must include all of `slug`, `name`, `is_active`, and `is_installed` —
	 * the integrations UI treats a missing `is_installed` as uninstalled and renders
	 * a disabled "Requires …" card instead of the Activate action.
	 *
	 * @return array List of associative arrays with keys `slug`, `name`, `is_active`, `is_installed`.
	 */
	public function get_required_plugins() {
		return [];
	}

	/**
	 * How-to steps the Integrations UI shows as a guide, one step per page,
	 * from the How it works item in the integration card's menu.
	 *
	 * Child classes override this when the way in is a workflow elsewhere in
	 * the admin, such as a setting on a block, so the admin has to say where
	 * to look. Each step carries a `title` and a `description`, and can carry
	 * a `link` to documentation, with a `label` and a `url`. The default is no
	 * guide.
	 *
	 * @return array List of associative arrays with keys `title`, `description`, and an optional `link`.
	 */
	public function get_guide(): array {
		return [];
	}

	/**
	 * Whether this integration supports frontend reader registration.
	 *
	 * Integrations that return true will have their key output to the page
	 * and will be accepted by the frontend registration endpoint.
	 *
	 * @return bool
	 */
	public function supports_frontend_registration(): bool {
		return false;
	}

	/**
	 * User meta keys a frontend registration request may set through its
	 * `metadata` param when it names this integration.
	 *
	 * The endpoint stores no other key from the request. It takes requests from
	 * visitors with no account, and whoever sends the request chooses the value.
	 * Declare a key only when nothing reads its value as verified, or when
	 * validate_registration_request() rejects a request whose value it cannot
	 * confirm.
	 *
	 * @return string[] User meta keys.
	 */
	public function get_registration_meta_keys(): array {
		return [];
	}

	/**
	 * Option prefix for the per-integration registration key seed.
	 */
	const REGISTRATION_SEED_OPTION_PREFIX = 'newspack_integration_registration_seed_';

	/**
	 * Generate the registration key for this integration.
	 *
	 * The default implementation uses HMAC-SHA256 of the integration ID and a
	 * stored per-integration random seed with the site's auth salt. The seed
	 * makes the key revocable on its own: if a scripted client starts hammering
	 * the key, rotate_registration_key() invalidates it without rotating
	 * AUTH_SALT (which would log out every user on the site). Subclasses can
	 * override this to implement custom key schemes (e.g., asymmetric key
	 * pairs, time-bounded tokens).
	 *
	 * @return string The registration key.
	 */
	public function get_registration_key(): string {
		return $this->get_default_registration_key();
	}

	/**
	 * Create the registration key seed if it doesn't exist yet.
	 *
	 * Called when an integration is enabled, so the seed is in place before any
	 * page can emit the key — which keeps the write off the render path and out
	 * of concurrent first requests.
	 *
	 * @return void
	 */
	final public function ensure_registration_key_seed(): void {
		// Autoloaded on purpose, unlike this class's other options: the key is
		// read on nearly every frontend render, so a non-autoloaded seed would
		// add a query to each one.
		\add_option( self::REGISTRATION_SEED_OPTION_PREFIX . $this->id, \wp_generate_password( 32, false ), '', true );
	}

	/**
	 * Get the stored registration key seed, generating it on first use.
	 *
	 * Normally seeded by ensure_registration_key_seed() at enable time; this
	 * lazy path covers integrations enabled before the seed existed. The
	 * pre-check isn't atomic with the write, so two uncached first requests can
	 * both generate: the loser's page carries a key that stops validating once
	 * its cache expires. Narrow, self-healing, and avoided entirely for
	 * integrations enabled through Integrations::enable().
	 *
	 * @param bool $create Whether to create the seed when none is stored.
	 *                     Pass false on read-only paths; returns '' instead.
	 *
	 * @return string The seed, or '' when none is stored and $create is false.
	 */
	private function get_registration_key_seed( bool $create = true ): string {
		$option_name = self::REGISTRATION_SEED_OPTION_PREFIX . $this->id;
		$seed        = \get_option( $option_name );
		if ( ! is_string( $seed ) || '' === $seed ) {
			if ( ! $create ) {
				return '';
			}
			$this->ensure_registration_key_seed();
			$seed = (string) \get_option( $option_name );
		}
		return $seed;
	}

	/**
	 * Rotate the registration key by regenerating its stored seed.
	 *
	 * Invalidates the key on every page emitted so far — cached pages keep
	 * submitting the old key until their cache expires, and those requests are
	 * rejected. That is the point: this is the incident-response lever for a
	 * key being abused by scripted clients.
	 *
	 * PHP-only for now: there is no CLI command or admin surface, so operators
	 * reach it through `wp eval`. Anything that wires it to a request — an admin
	 * button, a REST route — must gate it on a capability check and a nonce
	 * first; this method performs neither.
	 *
	 * @return string The new registration key.
	 */
	final public function rotate_registration_key(): string {
		\update_option( self::REGISTRATION_SEED_OPTION_PREFIX . $this->id, \wp_generate_password( 32, false ), true );
		return $this->get_registration_key();
	}

	/**
	 * Validate a submitted registration key for this integration.
	 *
	 * The default implementation uses timing-safe comparison against
	 * the HMAC key. Subclasses can override this to implement custom
	 * validation (e.g., signature verification, token decryption).
	 *
	 * Note: The built-in JS client (newspackReaderActivation.register())
	 * always sends the value from get_registration_key(). Integrations
	 * that override this method to accept a different value must provide
	 * their own client-side code to compute and submit the correct key.
	 *
	 * The default implementation validates the HMAC key. Subclasses can override
	 * this method to perform additional checks on the request (e.g. verifying
	 * custom headers, validating metadata, or enforcing integration-specific rules).
	 *
	 * Runs for every request that reaches the key gate, including one from an
	 * already-authenticated caller: the endpoint's logged-in branch sits behind
	 * this check, so rejecting here also suppresses
	 * handle_logged_in_user_registration(). Fields like `npe` are
	 * caller-supplied on that path too — validating them is not a session check.
	 *
	 * @param string           $key     The submitted key to validate.
	 * @param \WP_REST_Request $request The full registration request.
	 * @return bool Whether the registration request is valid.
	 */
	public function validate_registration_request( string $key, $request ): bool {
		$current = $this->get_registration_key();
		if ( hash_equals( $current, $key ) ) {
			return true;
		}
		// Only integrations still on the framework's own key scheme get the
		// transition allowance. A subclass with a custom scheme (a time-bounded
		// token, an asymmetric pair) that inherits or calls this validator would
		// otherwise accept the framework's static HMAC alongside its own, which
		// is a permanent bypass of whatever bound it was enforcing.
		//
		// Read-only: this runs on an unauthenticated path, and a custom-scheme
		// integration should not have a seed written for a key it never emits.
		// A default-scheme one always has one by now — get_registration_key()
		// above created it if needed — so a missing seed is itself the answer.
		$default = $this->get_default_registration_key( false );
		if ( '' === $default || ! hash_equals( $default, $current ) ) {
			return false;
		}
		return hash_equals( $this->get_legacy_registration_key(), $key );
	}

	/**
	 * The framework's own registration key derivation, as get_registration_key()
	 * computes it before any subclass override.
	 *
	 * @param bool $create_seed Whether to create the seed when none is stored.
	 *                          Pass false on read-only paths; returns '' instead.
	 *
	 * @return string The default-scheme registration key, or '' when no seed
	 *                exists and $create_seed is false.
	 */
	private function get_default_registration_key( bool $create_seed = true ): string {
		$seed = $this->get_registration_key_seed( $create_seed );
		if ( '' === $seed ) {
			return '';
		}
		return hash_hmac( 'sha256', $this->id . '|' . $seed, \wp_salt( 'auth' ) );
	}

	/**
	 * The pre-seed registration key, still accepted during the transition.
	 *
	 * Adding the seed to the HMAC input changes every integration's key once on
	 * upgrade. Pages already in a CDN or page cache carry the old key until
	 * their TTL expires, and the capture client treats an invalid key as
	 * permanent for the pageview — so without this the submission is lost
	 * rather than retried. This matters in production today: the ESP
	 * integration emits the legacy key on released sites and validates through
	 * this method. (newspack-manager's Fundraise Up handler emits it too.
	 * Handler versions that call this method before their own supporter check
	 * get the allowance; older ones replace the method and never reach this
	 * branch.)
	 *
	 * @todo Remove this method and its branch in validate_registration_request()
	 *       once the seeded key has been in production for a release cycle
	 *       (target: the first stable release after 2026-09-01). Until then
	 *       rotation narrows a key rather than fully revoking it.
	 *
	 * @return string The legacy registration key.
	 */
	private function get_legacy_registration_key(): string {
		return hash_hmac( 'sha256', $this->id, \wp_salt( 'auth' ) );
	}

	/**
	 * Initialize the integration, performing any necessary setup or validation.
	 *
	 * Currently only initializes settings fields, but can be extended by child classes for additional setup.
	 */
	public function init() {
		$this->settings_fields       = $this->register_settings_fields();
		$this->settings_fields_cache = null;
	}

	/**
	 * Register settings fields for this integration.
	 *
	 * Child classes should override this method to return static field
	 * declarations (key, type, default at minimum). No API calls, no conditional
	 * logic based on external state. Called directly in the constructor.
	 *
	 * @return array Array of settings field declarations.
	 */
	abstract public function register_settings_fields();

	/**
	 * Whether contacts can be synced to the ESP.
	 *
	 * @param bool $return_errors Optional. Whether to return a WP_Error object. Default false.
	 *
	 * @return bool|\WP_Error True if contacts can be synced, false otherwise. WP_Error if return_errors is true.
	 */
	abstract public function can_sync( $return_errors = false );

	/**
	 * Whether this integration can push (outbound) contact data to its external
	 * destination.
	 *
	 * Push-capable integrations get the Outbound settings section, the
	 * account-deletion sync fields and the metadata field prefix, and count
	 * toward Sync::has_one_syncable_integration(). Inbound-only integrations
	 * (those whose push_contact_data() is a deliberate no-op) should override
	 * this to return false so the settings UI shows no dead outbound controls
	 * and the sync framework skips the push path entirely.
	 *
	 * @return bool True if the integration can push contact data.
	 */
	public function supports_push(): bool {
		return true;
	}

	/**
	 * Whether this integration can pull (inbound) contact data from its
	 * external source.
	 *
	 * Pull-capable integrations get the Inbound settings section and are
	 * included in the Contact_Pull dispatch. Integrations that don't implement
	 * pull_contact_data()/get_available_incoming_fields() should override this
	 * to return false.
	 *
	 * @return bool True if the integration can pull contact data.
	 */
	public function supports_pull(): bool {
		return true;
	}

	/**
	 * Whether outbound (push) sync should currently run for this integration.
	 *
	 * Combines the push capability with the `outgoing_sync_enabled` toggle,
	 * which pauses the direction while preserving the configured outgoing
	 * field selection. Every push dispatch site must consult this — including
	 * account-deletion propagation, which travels the push pipeline.
	 *
	 * An undeclared toggle field (e.g. a subclass overriding
	 * get_settings_fields() without the base metadata group) reads as null and
	 * counts as enabled: the toggle can only ever pause sync explicitly,
	 * mirroring the frontend's missing-toggle-means-enabled rendering. A
	 * declared field never resolves to null — get_settings_field_value() falls
	 * back to the field default.
	 *
	 * The stored value is coerced with wp_validate_boolean() rather than a cast
	 * so this agrees with the wizard's toBool(): both read the strings `'false'`
	 * and `'0'` as off. The sanctioned write path can't produce `'false'` (the
	 * checkbox sanitizes to a real bool), but a hand-set option or external
	 * writer otherwise diverges in the worst direction — UI paused, dispatch
	 * still pushing.
	 *
	 * @return bool True if pushes should run.
	 */
	final public function is_push_enabled(): bool {
		if ( ! $this->supports_push() ) {
			return false;
		}
		$enabled = $this->get_settings_field_value( 'outgoing_sync_enabled' );
		return null === $enabled || \wp_validate_boolean( $enabled );
	}

	/**
	 * Whether inbound (pull) sync should currently run for this integration.
	 *
	 * Combines the pull capability with the `incoming_sync_enabled` toggle,
	 * which pauses the direction while preserving the configured incoming
	 * field selection. Every pull dispatch site must consult this.
	 *
	 * As with is_push_enabled(), an undeclared toggle field reads as null and
	 * counts as enabled — only an explicit stored value can pause the
	 * direction — and the stored value is coerced with wp_validate_boolean() so
	 * PHP and the wizard agree on the falsy string forms.
	 *
	 * @return bool True if pulls should run.
	 */
	final public function is_pull_enabled(): bool {
		if ( ! $this->supports_pull() ) {
			return false;
		}
		$enabled = $this->get_settings_field_value( 'incoming_sync_enabled' );
		return null === $enabled || \wp_validate_boolean( $enabled );
	}

	/**
	 * Push a contact through this integration and record the outcome.
	 *
	 * The framework's only push entry point: Contact_Sync calls this, never
	 * push_contact_data() directly, so every integration's pushes reach the
	 * manager log as `newspack_sync_push_contact` entries. Until now the only
	 * per-sync record came from Newspack Newsletters' upsert, which only the
	 * `esp` integration goes through, so an integration with its own client
	 * synced without leaving any trace outside the local error log.
	 *
	 * The entry carries the contact as handed to the integration — after
	 * prepare_contact() and any per-push scoping — which is as close to the
	 * wire as the framework can see. Only address values are hidden: the manager
	 * log is kept outside the publisher's site, while the push log on the site
	 * has them. An implementation may still reshape
	 * the payload internally (drop unmapped fields, rename keys), and a
	 * non-error result only means the integration reported success.
	 *
	 * Final so an override cannot skip the record.
	 *
	 * @param array      $contact          The prepared contact data.
	 * @param string     $context          Optional. The context of the sync.
	 * @param array|null $existing_contact Optional. Existing contact data if available.
	 * @param array      $options          Optional. Sync options, passed through to push_contact_data().
	 *
	 * @return true|array|\WP_Error The push_contact_data() result, unchanged.
	 */
	final public function push_contact( $contact, $context = '', $existing_contact = null, $options = [] ) {
		$loggable_contact = Sync\Contact_Metadata\Address::redact_for_log( $contact, $this->get_metadata_prefix() );

		Logger::log( 'Invoking push_contact_data for' . $this->get_id() . ' with context: ' . $context );
		Logger::log( $loggable_contact );

		$result = $this->push_contact_data( $contact, $context, $existing_contact, $options );
		$failed = \is_wp_error( $result );
		$email  = (string) ( $contact['email'] ?? '' );

		Logger::newspack_log(
			'newspack_sync_push_contact',
			$failed
				? sprintf( 'Failed to push %s to the "%s" integration (%s): %s', $email, $this->get_id(), $context, implode( '; ', $result->get_error_messages() ) )
				: sprintf( 'Pushed %s to the "%s" integration (%s).', $email, $this->get_id(), $context ),
			[
				'integration_id' => $this->get_id(),
				'provider'       => $this->get_provider_slug(),
				'context'        => $context,
				'contact'        => $loggable_contact,
				'existing_email' => (string) ( $existing_contact['email'] ?? '' ),
				'options'        => $options,
				'errors'         => $failed ? $result->get_error_messages() : [],
				'status'         => $failed ? $result->get_error_codes() : [],
				'user_email'     => $email,
				'file'           => 'newspack_sync',
			],
			$failed ? 'error' : 'debug'
		);

		return $result;
	}

	/**
	 * Push contact data to the integration destination.
	 *
	 * This method should be implemented by child classes to send
	 * contact data to their specific integration destination. The framework
	 * never calls it directly: push_contact() wraps it and logs the outcome.
	 *
	 * @param array      $contact The contact data to push.
	 * @param string     $context Optional. The context of the sync.
	 * @param array|null $existing_contact Optional. Existing contact data if available.
	 *
	 * @return true|array|\WP_Error True on success or WP_Error on failure. A success that left
	 *                              fields out can return an array listing their names under
	 *                              `unsynced_fields`, so the push log records the push as incomplete.
	 */
	abstract public function push_contact_data( $contact, $context = '', $existing_contact = null );

	/**
	 * Whether pushing this contact would update a live record the integration holds.
	 *
	 * Consulted by the sync framework only on an update-only push (the
	 * `existing_only` sync option, which the backfill CLI sets unless
	 * `--create-missing` is passed), before `push_contact_data()`: `false` makes the
	 * framework skip this integration for the reader (tallied as skipped, not
	 * failed), a `WP_Error` is treated as a failed push, and `true` lets the
	 * push proceed. Answer by what the push would do: `true` only when it would
	 * update a live record, `false` when it would create one or restore an
	 * archived or deleted one. Any answer other than a boolean or a `WP_Error`
	 * is treated as a failed check. Override it where the external system can be
	 * asked; the override is what makes `supports_contact_lookup()` true. An
	 * integration that cannot ask is refused on an update-only push rather than
	 * pushed, because a push there is an upsert that would create the contact.
	 *
	 * @param string $email The contact's email address.
	 *
	 * @return bool|\WP_Error True if the push would update a live record, false if it would create or restore one, WP_Error if the lookup failed or is unsupported.
	 */
	public function contact_exists( string $email ) {
		return new \WP_Error(
			'newspack_integration_contact_lookup_unsupported',
			sprintf(
				// Translators: %s is the integration id.
				__( 'Integration "%s" cannot check whether a contact exists.', 'newspack-plugin' ),
				$this->get_id()
			)
		);
	}

	/**
	 * Whether the integration can answer `contact_exists()`.
	 *
	 * Implementing `contact_exists()` is the opt-in: this is true as soon as a
	 * subclass overrides it, so an integration written before the lookup
	 * existed reports false rather than "yes". On an update-only push the sync
	 * withholds the push from an integration that reports false: an unknown
	 * must resolve to "do not create", or update-only guarantees nothing.
	 *
	 * @return bool
	 */
	public function supports_contact_lookup(): bool {
		return ( new \ReflectionMethod( $this, 'contact_exists' ) )->getDeclaringClass()->getName() !== self::class;
	}

	/**
	 * Whether this integration can hard-delete a contact from its external system.
	 *
	 * When false, the account-deletion settings UI hides the "delete immediately"
	 * option and falls back to `flag` mode by default — so third-party integrations
	 * that only implement `push_contact_data()` aren't exposed as a delete-mode
	 * option that would just return `not_implemented` on every deletion.
	 *
	 * Override and return true alongside a `delete_contact()` implementation.
	 *
	 * @return bool True if the integration implements delete_contact().
	 */
	public function supports_hard_delete(): bool {
		return false;
	}

	/**
	 * Delete a contact from the integration's external system.
	 *
	 * Integrations that support hard deletion should override this AND
	 * `supports_hard_delete()`. The default returns a "not implemented" WP_Error
	 * so the dispatcher can log and skip. When the system holds no contact for
	 * the email, answer with a WP_Error whose only code is
	 * CONTACT_NOT_FOUND_ERROR_CODE: the deletion then ends without a retry.
	 *
	 * @param string $email Email address of the contact to delete.
	 * @return true|\WP_Error True on success, WP_Error otherwise.
	 */
	public function delete_contact( string $email ) {
		return new \WP_Error( 'not_implemented', __( 'This integration does not support hard deletion.', 'newspack-plugin' ) );
	}

	/**
	 * Perform integration-specific cleanup when a deleted reader is flagged
	 * (account_deletion_handling = 'flag') instead of hard-deleted.
	 *
	 * Default is a no-op. Integrations that maintain list/audience
	 * subscriptions should override to stop outreach to the deleted reader
	 * while keeping the flagged contact record.
	 *
	 * @param string $email Email address of the deleted reader.
	 *
	 * @return bool|\WP_Error WP_Error on failure; any other value is treated
	 *                        as success by the caller, so an override may
	 *                        return false for "nothing to do" (the ESP
	 *                        integration does).
	 */
	public function flag_deletion_cleanup( $email ) {
		return true;
	}

	/**
	 * Handle a logged-in user attempting to register again via the frontend registration flow.
	 *
	 * Integrations can override this method to update user data or perform other actions when an existing user attempts to register again via the frontend registration flow. For example, an integration might want to link the existing user account to the integration, record a new donation for a returning donor, or log this event for analytics purposes.
	 *
	 * The default implementation is a no-op.
	 *
	 * Runs only for requests that passed the gates ahead of the logged-in
	 * branch in \Newspack\Reader_Registration::api_frontend_register_reader(),
	 * this integration's own validate_registration_request() included when
	 * supports_frontend_registration() returns true. None of those gates ties
	 * `$request` to `$user`: `npe` and `metadata` are whatever the caller sent,
	 * so check that anything stored on `$user` belongs to that account.
	 *
	 * @param \WP_User         $user    The currently logged-in user attempting to register again.
	 * @param \WP_REST_Request $request The original registration request.
	 */
	public function handle_logged_in_user_registration( $user, $request ) {
		// By default, do nothing. Integrations can override this to handle cases where a logged-in user attempts to register again via the frontend registration flow.
	}

	/**
	 * Register data event handlers for this integration.
	 *
	 * Called by Integrations after all integrations have been registered.
	 * Concrete classes should override this and call $this->register_handler()
	 * for each data event they need to handle.
	 */
	public function register_handlers() {}

	/**
	 * Register a data event handler for this integration.
	 *
	 * Delegates to Integrations which owns the handler map and
	 * registers a serializable static callable with Data Events.
	 *
	 * The referenced method must have the following signature:
	 *   public function $method( int $timestamp, array $data, string $client_id ): void
	 *
	 * @param string $action_name The data event action name.
	 * @param string $method      The instance method to call on this integration.
	 */
	final protected function register_handler( $action_name, $method ) {
		Integrations::register_data_event_handler( $this, static::class, $action_name, $method );
	}

	/**
	 * Declare this integration's webhook endpoints.
	 *
	 * Called by Integrations for every registered integration, enabled or not.
	 * Concrete classes override this and call $this->register_webhook() for
	 * each endpoint, and must override authenticate_webhook() too.
	 */
	public function register_webhooks() {}

	/**
	 * Declare a webhook endpoint the platform can call.
	 *
	 * The framework registers the route, checks that the integration is
	 * active, authenticates the request, runs the handler, carries out what it
	 * returns and logs the request. The handler only reads the request:
	 *   public function $method( \WP_REST_Request $request ): Integrations\Webhook_Result
	 *
	 * @param string $endpoint Slug of the endpoint, unique within the integration: lowercase
	 *                         letters, digits and hyphens.
	 * @param string $method   The instance method to call on this integration.
	 * @param array  $args     {
	 *     Optional.
	 *
	 *     @type string       $methods     HTTP methods the endpoint accepts, as WP_REST_Server takes
	 *                                     them. Default 'POST'.
	 *     @type string       $description What the endpoint is for and when the platform should call
	 *                                     it, in plain text. Shown to the publisher with the URL on
	 *                                     the integration's settings page.
	 *     @type array|string $example     An example of the request body the endpoint expects, shown
	 *                                     with the description. An array is displayed as JSON; a
	 *                                     string is displayed as given, for a body that is not JSON
	 *                                     or for a schema. Use made-up values.
	 * }
	 */
	final protected function register_webhook( string $endpoint, string $method, array $args = [] ): void {
		if ( ! preg_match( '/^[a-z0-9-]+$/', $endpoint ) ) {
			\_doing_it_wrong( __METHOD__, \esc_html( sprintf( 'Webhook endpoint "%s" must contain only lowercase letters, digits and hyphens.', $endpoint ) ), '6.60.0' );
			return;
		}
		if ( ! method_exists( $this, $method ) ) {
			\_doing_it_wrong( __METHOD__, \esc_html( sprintf( 'Webhook handler "%s" does not exist on %s.', $method, static::class ) ), '6.60.0' );
			return;
		}
		$example                     = $args['example'] ?? '';
		$this->settings_fields_cache = null;
		$this->webhooks[ $endpoint ] = [
			'method'      => $method,
			'methods'     => isset( $args['methods'] ) && is_string( $args['methods'] ) && '' !== $args['methods'] ? $args['methods'] : 'POST',
			'description' => isset( $args['description'] ) && is_string( $args['description'] ) ? $args['description'] : '',
			'example'     => is_array( $example ) || is_string( $example ) ? $example : '',
		];
	}

	/**
	 * Get the declared webhook endpoints.
	 *
	 * @return array[] Endpoint slug => [ 'method' => string, 'methods' => string,
	 *                 'description' => string, 'example' => array|string ].
	 */
	final public function get_webhooks(): array {
		return $this->webhooks;
	}

	/**
	 * Decide whether a webhook request really comes from the platform.
	 *
	 * The endpoints are public, so this is the only thing between the internet
	 * and the handler. The default refuses every request: an integration that
	 * declares endpoints must override it, with a signature check or a shared
	 * secret compared in constant time (hash_equals()).
	 *
	 * @param \WP_REST_Request $request  The request.
	 * @param string           $endpoint The endpoint slug.
	 * @return true|\WP_Error True to let the request through. Anything else refuses it.
	 */
	public function authenticate_webhook( \WP_REST_Request $request, string $endpoint ) {
		return new \WP_Error( 'webhook_authentication_not_implemented', 'This integration does not authenticate webhook requests.' );
	}

	/**
	 * Get the URL of a webhook endpoint, to give to the platform.
	 *
	 * @param string $endpoint The endpoint slug.
	 * @return string
	 */
	final public function get_webhook_url( string $endpoint ): string {
		return \rest_url( sprintf( '%s/integrations/%s/webhooks/%s', NEWSPACK_API_NAMESPACE, $this->get_id(), $endpoint ) );
	}

	/**
	 * Whether this integration gets its own email for the readers its
	 * webhooks create.
	 *
	 * Return true and the framework registers an email for this integration.
	 * It starts as a copy of the Verification email, the publisher edits it
	 * with the other reader emails, and it becomes the default choice in the
	 * integration's webhook settings. Without one, a reader this integration
	 * creates is sent the Verification email itself.
	 *
	 * @return bool
	 */
	public function has_reader_created_email(): bool {
		return false;
	}

	/**
	 * The type of this integration's own email for readers its webhooks
	 * create. Saved emails are stored under it, so it never changes.
	 *
	 * @return string The email type, or an empty string when the integration has no email of its own.
	 */
	final public function get_reader_created_email_type(): string {
		if ( empty( $this->webhooks ) || ! $this->has_reader_created_email() ) {
			return '';
		}
		return 'reader-activation-integration-reader-created-' . $this->get_id();
	}

	/**
	 * The emails the publisher can choose from for a reader one of this
	 * integration's webhooks created. The first is the default.
	 *
	 * Every one of them takes the verification link, so any can stand in for
	 * another.
	 *
	 * @return array[] Each [ 'value' => email type, 'label' => string ].
	 */
	final public function get_created_reader_email_options(): array {
		$options  = [];
		$own_type = $this->get_reader_created_email_type();
		if ( '' !== $own_type ) {
			$options[] = [
				'value' => $own_type,
				/* translators: %s: integration name. */
				'label' => sprintf( __( 'Account created by %s', 'newspack-plugin' ), $this->get_name() ),
			];
		}
		$options[] = [
			'value' => \Newspack\Reader_Activation_Emails::EMAIL_TYPES['VERIFICATION'],
			'label' => __( 'Verification', 'newspack-plugin' ),
		];
		return $options;
	}

	/**
	 * The email to send a reader one of this integration's webhooks created,
	 * as the publisher set it.
	 *
	 * @return string An email type, or an empty string when no email is to be sent.
	 */
	final public function get_created_reader_email(): string {
		// Null is an integration without the setting, which sends by default.
		$enabled = $this->get_settings_field_value( 'webhook_reader_email_enabled' );
		if ( null !== $enabled && ! \wp_validate_boolean( $enabled ) ) {
			return '';
		}
		$types = array_column( $this->get_created_reader_email_options(), 'value' );
		$type  = $this->get_settings_field_value( 'webhook_reader_email_template' );
		return in_array( $type, $types, true ) ? $type : $types[0];
	}

	/**
	 * Get the settings fields for an integration that declared webhook
	 * endpoints: whether a reader a webhook creates is emailed, and which
	 * email they get.
	 *
	 * @return array Array of settings field declarations.
	 */
	public function get_webhook_fields() {
		if ( empty( $this->webhooks ) ) {
			return [];
		}
		$options = $this->get_created_reader_email_options();
		return [
			[
				'key'         => 'webhook_reader_email_enabled',
				'type'        => 'checkbox',
				'label'       => __( 'Email readers created by webhooks', 'newspack-plugin' ),
				'description' => __( 'When a webhook from this integration creates a reader account, send the reader an email with a link that verifies their address and signs them in.', 'newspack-plugin' ),
				'default'     => true,
			],
			[
				'key'         => 'webhook_reader_email_template',
				'type'        => 'select',
				'label'       => __( 'Email to send', 'newspack-plugin' ),
				'description' => __( 'Edit these emails in Audience → Configuration → Emails.', 'newspack-plugin' ),
				'default'     => $options[0]['value'],
				'options'     => $options,
				'condition'   => [
					'field'  => 'webhook_reader_email_enabled',
					'equals' => true,
				],
			],
		];
	}

	/**
	 * Static dispatcher called by Data Events.
	 *
	 * Thin trampoline that delegates to Integrations::dispatch_data_event_handler().
	 * This method must live on Integration so that late static binding
	 * (static::class) produces a unique serializable callable per concrete
	 * subclass, which Data Events needs for independent handler retries.
	 *
	 * @param int    $timestamp Timestamp of the event.
	 * @param array  $data      Data associated with the event.
	 * @param string $client_id Client ID.
	 *
	 * @throws \RuntimeException When the handler cannot be dispatched.
	 */
	final public static function dispatch_data_event_handler( $timestamp, $data, $client_id ) {
		Integrations::dispatch_data_event_handler( static::class, $timestamp, $data, $client_id );
	}

	/**
	 * Whether an integration error carries a 401, 402 or 403 status, which
	 * only the provider account can cause. Contact sync and the health check
	 * both decide by it, and must agree: while the check runs, contact sync
	 * leaves paging about the account to it. An integration that knows the
	 * HTTP status should keep it as `status` in the error data, since its
	 * message may be translated.
	 *
	 * Read where providers put it: opening a message ("401: …"), inside one
	 * ("status 401"), as the error code, or as `status` in the error data. A
	 * number anywhere else is not a status, such as the connect duration in
	 * cURL's "Failed to connect … after 402 ms".
	 *
	 * @param \WP_Error $error The integration's error.
	 * @return bool
	 */
	final public static function has_account_status( \WP_Error $error ): bool {
		foreach ( $error->get_error_messages() as $message ) {
			if ( preg_match( '/^40[123]:|\bstatus 40[123]\b/i', trim( (string) $message ) ) ) {
				return true;
			}
		}
		foreach ( $error->get_error_codes() as $code ) {
			$data   = $error->get_error_data( $code );
			$status = is_numeric( $code ) ? $code : ( is_array( $data ) ? ( $data['status'] ?? null ) : null );
			if ( is_numeric( $status ) && in_array( (int) $status, [ 401, 402, 403 ], true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Pull contact data from the integration for a given user.
	 *
	 * Integrations that support pulling contact data should implement this method.
	 *
	 * @param int $user_id WordPress user ID.
	 *
	 * @return array|\WP_Error Associative array of field_key => value pairs on success, WP_Error on failure.
	 */
	public function pull_contact_data( $user_id ) {
		return [];
	}

	/**
	 * Declare a My Account menu item for this integration.
	 *
	 * Return null (default) to opt out. Otherwise return:
	 *   [
	 *     'slug'     => 'rewards',              // endpoint slug, unique across integrations.
	 *     'label'    => __( 'Rewards', 'newspack-plugin' ),
	 *     'position' => 2,                      // optional, zero-based index into WooCommerce's menu.
	 *     'section'  => 'donations',            // optional, the Newspack My Account section this page hosts.
	 *   ]
	 *
	 * The index applies to WooCommerce's menu as it stands before Newspack's
	 * own My Account filters drop and reorder tabs. Without a position, the item
	 * is appended before Log out. A position at or past the end lands after Log
	 * out on WooCommerce's own account page; Newspack's default account UI moves
	 * Log out to its footer, so there the item is last. Newspack's My Account
	 * page without WooCommerce ignores the position and appends the item.
	 *
	 * A `section` makes this page the home of a section Newspack would otherwise
	 * show on its own page. `donations` is the only section: Newspack then adds
	 * no Donations tab of its own, lists the reader's WooCommerce donations after
	 * this page's content, sends links to its Donations page here, and in its
	 * default account UI places this tab directly before Subscriptions, whatever
	 * its position. The first active integration to declare a section hosts it.
	 * An unknown section, or one declared under a WooCommerce account endpoint's
	 * slug or `donations`, is ignored with a `_doing_it_wrong()` notice.
	 *
	 * The host's render_my_account_page( $value ) also receives the page number
	 * Newspack uses to paginate the donations it appends, such as `2` on
	 * `/partner-donations/2/`. A host that doesn't paginate can ignore it.
	 *
	 * The host's content comes first, so it reads as one list of donations with
	 * what Newspack appends. Before printing an empty state, a host checks
	 * `\Newspack\My_Account_Donations::appends_donations_to( $slug, $user_id )`,
	 * which is true when Newspack will list that reader's donations below it.
	 *
	 * A host that wants to hold those donations back, such as while its page asks
	 * the reader to confirm their email, returns `false` from the
	 * `newspack_my_account_append_donations` filter (`$append`, `$endpoint`,
	 * `$user_id`). Add the filter before Newspack renders them, at priority 20
	 * on the endpoint's action, and before any `appends_donations_to()` call:
	 * hooking it on `init` covers both.
	 *
	 * The slug must not collide with a core My Account endpoint or one owned by
	 * another plugin's My Account bridge — `newsletters` is reserved by
	 * newspack-newsletters, and `donations` by Newspack's Donations page. A
	 * duplicate slug would render two tab bodies.
	 *
	 * @return array|null
	 */
	public function get_my_account_menu_item() {
		return null;
	}

	/**
	 * Render the My Account page body for this integration.
	 *
	 * Called inside the WooCommerce account template when the endpoint
	 * declared by get_my_account_menu_item() is the current view. Echo
	 * markup directly. Default is a no-op.
	 *
	 * @param mixed $value The endpoint query var value (usually empty).
	 */
	public function render_my_account_page( $value ) {}

	/**
	 * Get incoming available contact fields from the integration.
	 *
	 * This method should be implemented by child classes to return
	 * an array of available contact fields from their integration.
	 *
	 * Integrations that support pulling contact data should implement this method.
	 *
	 * @return Integrations\Incoming_Field[]|\WP_Error Array of incoming contact field objects or WP_Error on failure.
	 */
	public function get_available_incoming_fields() {
		return [];
	}

	/**
	 * Get filtered incoming contact fields from the integration.
	 *
	 * Filters out fields whose human-readable name matches one of the
	 * outgoing-sync prefixed keys, so admins don't re-select fields they
	 * are already pushing to the ESP. Comparison is against `name` (not
	 * `key`) because outgoing custom fields are created on the ESP under
	 * their prefixed *label*, which the ESP returns as the incoming
	 * field's `name` — while `key` is the ESP-assigned machine identifier
	 * (e.g. Mailchimp `tag`, ActiveCampaign `perstag`).
	 *
	 * @return Integrations\Incoming_Field[] Array of incoming contact field objects.
	 */
	public function get_filtered_incoming_fields() {
		$fields = $this->get_available_incoming_fields();
		if ( is_wp_error( $fields ) ) {
			return [];
		}
		$names_to_filter = Sync\Metadata::get_all_prefixed_keys();
		return array_values(
			array_filter(
				$fields,
				function( $field ) use ( $names_to_filter ) {
					foreach ( $names_to_filter as $name_to_filter ) {
						if ( strpos( $field->get_name(), $name_to_filter ) === 0 ) {
							return false;
						}
					}
					return true;
				}
			)
		);
	}

	/**
	 * Test the live connection to the integration service.
	 *
	 * Subclasses should override this to perform a lightweight API call
	 * verifying credentials and reachability.
	 *
	 * @return true|\WP_Error True on success, WP_Error on failure.
	 */
	public function test_connection() {
		return true;
	}

	/**
	 * Run a full health check: settings validation + live connection test.
	 *
	 * @return true|\WP_Error True if healthy, WP_Error on failure.
	 */
	final public function health_check() {
		$errors = $this->can_sync( true );
		if ( is_wp_error( $errors ) && $errors->has_errors() ) {
			return $errors;
		}
		try {
			$connection = $this->test_connection();
		} catch ( \Throwable $e ) {
			return new \WP_Error( 'newspack_integration_connection_error', $e->getMessage() );
		}
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}
		return true;
	}

	/**
	 * Get the ActionScheduler group name for this integration.
	 *
	 * @return string The group name (e.g., 'newspack-integration-esp').
	 */
	final public function get_action_group() {
		return Integrations::get_action_group( $this->id );
	}

	/**
	 * Get ActionScheduler actions for this integration.
	 *
	 * @param array $args Optional. Query arguments (status, per_page, offset, orderby, order).
	 *
	 * @return array Array of action row objects.
	 */
	final public function get_scheduled_actions( $args = [] ) {
		$args['integration_id'] = $this->id;
		return Integrations::get_scheduled_actions( $args );
	}

	/**
	 * Schema keys that indicate a stored raw_data entry was saved with the
	 * post-rename integration schema. Entries missing every one of these are
	 * considered "legacy" and rebuilt from the live provider list on read.
	 *
	 * @var string[]
	 */
	private const SCHEMA_KEYS = [
		'name',
		'value_type',
		'matching_function',
		'options',
		'description',
		'is_access_rule',
		'is_segment_criteria',
	];

	/**
	 * Allowed matching functions (operators) for an incoming field's segment
	 * criterion. Enforced on every write path — REST sanitize and the storage
	 * setter — and re-applied on read; the single source of truth so those
	 * paths can't drift.
	 *
	 * @var string[]
	 */
	private const ALLOWED_INCOMING_MATCHING_FUNCTIONS = [ 'default', 'range', 'list__in', 'list__not_in', 'date_range' ];

	/**
	 * Matching functions a legacy-shaped entry may adopt from the live schema
	 * overlay. A legacy entry predates stored snapshots, so its effective
	 * operator has always been whatever the provider mapper emitted at read
	 * time — but only for these long-standing defaults. A default introduced
	 * later (date_range) changes matching semantics and makes the pull rewrite
	 * stored reader values, so a legacy entry must keep exact matching until the
	 * publisher deliberately opts in on the Integrations screen.
	 *
	 * @var string[]
	 */
	private const LEGACY_OVERLAY_MATCHING_FUNCTIONS = [ 'default', 'range', 'list__in', 'list__not_in' ];

	/**
	 * Whether a stored entry is set to date range matching but carries no source
	 * date format, and so needs one overlaid from the live provider schema.
	 *
	 * `date_format` is not in SCHEMA_KEYS, so an entry saved between the schema
	 * expansion and the arrival of source formats looks current and is never
	 * refreshed — yet the pull needs the format to normalize the value. Without it
	 * a non-ISO value is stored raw, the matcher rejects it, and the criterion
	 * silently matches nobody. Absent means "never stored"; a provider that sends
	 * ISO stores `''` explicitly. When the live schema declares a format, the read
	 * path resolves it once and persists it back — a one-time repair per entry.
	 * When it declares none, the entry resolves to ISO in memory only and is
	 * re-examined on each read: the declaration may still arrive (a provider
	 * update that starts emitting formats, a provider cache that was empty), and
	 * persisting `''` would latch "provider sends ISO" over "format unknown" with
	 * no way to tell them apart again.
	 *
	 * @param array $raw_data Stored raw field data.
	 * @return bool
	 */
	private static function needs_source_date_format( $raw_data ) {
		return is_array( $raw_data )
			&& isset( $raw_data['matching_function'] )
			&& 'date_range' === $raw_data['matching_function']
			&& ! array_key_exists( 'date_format', $raw_data );
	}

	/**
	 * Get the enabled incoming fields for this integration.
	 *
	 * Reads stored field data (key => raw_data map saved by
	 * update_enabled_incoming_fields()) and constructs Incoming_Field objects
	 * for each entry. Each field is passed through configure_incoming_field()
	 * so the integration can enrich it with promotion configuration.
	 *
	 * Legacy entries (saved before the schema expansion) carry raw_data that
	 * predates the new keys. For those, fetch the live provider list once and
	 * merge in the enrichment so the field renders correctly without forcing
	 * the admin to re-save the integrations page after upgrade.
	 *
	 * @return Integrations\Incoming_Field[] Array of field objects.
	 */
	public function get_enabled_incoming_fields() {
		$stored = \get_option( self::INCOMING_FIELDS_OPTION_PREFIX . $this->id, [] );
		if ( ! is_array( $stored ) ) {
			return [];
		}

		$needs_live_schema = false;
		foreach ( $stored as $key => $raw_data ) {
			if ( ! is_string( $key ) || '' === $key ) {
				continue;
			}
			if ( ! is_array( $raw_data ) || empty( array_intersect( self::SCHEMA_KEYS, array_keys( $raw_data ) ) ) || self::needs_source_date_format( $raw_data ) ) {
				$needs_live_schema = true;
				break;
			}
		}

		// Resolve the live provider list once, only when at least one entry needs it.
		// On API failure, fall back to the stored raw_data unchanged.
		$live_by_key          = [];
		$live_schema_resolved = false;
		if ( $needs_live_schema ) {
			$available = $this->get_available_incoming_fields();
			if ( ! is_wp_error( $available ) && is_array( $available ) ) {
				$live_schema_resolved = true;
				foreach ( $available as $available_field ) {
					if ( $available_field instanceof Integrations\Incoming_Field ) {
						$live_by_key[ $available_field->get_key() ] = $available_field->get_raw_data();
					}
				}
			}
		}

		$fields           = [];
		$repaired_formats = [];
		foreach ( $stored as $key => $raw_data ) {
			if ( ! is_string( $key ) || '' === $key ) {
				continue;
			}
			$raw_data = is_array( $raw_data ) ? $raw_data : [];
			if ( empty( array_intersect( self::SCHEMA_KEYS, array_keys( $raw_data ) ) ) ) {
				if ( isset( $live_by_key[ $key ] ) ) {
					// Stored entry is in the legacy shape — overlay the live schema while
					// preserving any non-schema keys the publisher may have stored. A
					// newer live default (date_range) is pinned back to exact matching:
					// it would silently change how the entry matches and how the pull
					// stores the value, for a field enabled long before it existed.
					$live_data = $live_by_key[ $key ];
					if (
						isset( $live_data['matching_function'] )
						&& ! in_array( $live_data['matching_function'], self::LEGACY_OVERLAY_MATCHING_FUNCTIONS, true )
					) {
						$live_data['matching_function'] = 'default';
					}
					$raw_data = array_merge( $raw_data, $live_data );
				}
			} elseif ( self::needs_source_date_format( $raw_data ) && $live_schema_resolved ) {
				// Fill in just the source format — the publisher's stored operator and
				// the rest of the snapshot stay authoritative. Only a declared format
				// is queued for persistence (see needs_source_date_format() for why an
				// undeclared one resolves to ISO for this read alone); an API failure
				// resolves nothing, so the next read retries.
				$live_entry = isset( $live_by_key[ $key ] ) && is_array( $live_by_key[ $key ] ) ? $live_by_key[ $key ] : null;
				if ( null !== $live_entry && array_key_exists( 'date_format', $live_entry ) ) {
					$raw_data['date_format']  = $live_entry['date_format'];
					$repaired_formats[ $key ] = $live_entry['date_format'];
				} else {
					$raw_data['date_format'] = '';
				}
			}
			$field = new Integrations\Incoming_Field( $key, $raw_data );
			$field = $this->configure_incoming_field( $field );
			if ( $field instanceof Integrations\Incoming_Field ) {
				// The publisher's stored operator choice is authoritative. Re-apply it after
				// configure_incoming_field(), which may (re)derive matching_function from the
				// provider schema and clobber the choice for non-ESP integrations.
				if (
					isset( $raw_data['matching_function'] )
					&& is_string( $raw_data['matching_function'] )
					&& in_array( $raw_data['matching_function'], self::ALLOWED_INCOMING_MATCHING_FUNCTIONS, true )
				) {
					$field->set_matching_function( $raw_data['matching_function'] );
				}
				// Same for the source date format: the ESP integration maps it in its
				// configure_incoming_field(), but nothing else does — without this, a
				// non-ESP integration declaring a real format in its raw schema would
				// present '' to the pull and the access-rule evaluator, so values
				// would be stored un-normalized and the pull log would misreport the
				// source format as undeclared. Fills the gap only: a format set by
				// configure_incoming_field() is fresher than the stored snapshot.
				if (
					'' === $field->get_date_format()
					&& isset( $raw_data['date_format'] )
					&& is_scalar( $raw_data['date_format'] )
					&& '' !== (string) $raw_data['date_format']
				) {
					$field->set_date_format( (string) $raw_data['date_format'] );
				}
				$fields[] = $field;
			}
		}

		if ( ! empty( $repaired_formats ) ) {
			// Self-heal: persist the resolved source formats so the live resolution
			// doesn't repeat on every read. The provider fetch above takes real time,
			// and a publisher saving the Integrations screen inside that window must
			// not have their write reverted by a stale full-array write-back — so
			// re-read the option and set only the resolved formats, and only on
			// entries that still need them. update_option() no-ops on an unchanged
			// value, so two racing repairs are harmless.
			$option_name = self::INCOMING_FIELDS_OPTION_PREFIX . $this->id;
			\wp_cache_delete( $option_name, 'options' );
			$fresh       = \get_option( $option_name, [] );
			$fresh       = is_array( $fresh ) ? $fresh : [];
			$fresh_dirty = false;
			foreach ( $repaired_formats as $key => $format ) {
				if ( isset( $fresh[ $key ] ) && self::needs_source_date_format( $fresh[ $key ] ) ) {
					$fresh[ $key ]['date_format'] = $format;
					$fresh_dirty                  = true;
				}
			}
			if ( $fresh_dirty ) {
				\update_option( $option_name, $fresh, false );
			}
		}

		return $fields;
	}

	/**
	 * Configure an Incoming_Field after construction.
	 *
	 * Override this method to enrich incoming fields with promotion configuration
	 * so they can be registered as content gate access rules and/or popups
	 * segmentation criteria. The field's raw data (from the integration API) is
	 * available via $field->get_raw_data() and can inform the configuration.
	 *
	 * Example:
	 *
	 *     protected function configure_incoming_field( $field ) {
	 *         $raw = $field->get_raw_data();
	 *         if ( 'membership_level' === $field->get_key() ) {
	 *             $field->set_name( 'Membership Level' )
	 *                 ->set_is_access_rule( true )
	 *                 ->set_is_segment_criteria( true )
	 *                 ->set_matching_function( 'list__in' )
	 *                 ->set_options( $raw['options'] ?? [] );
	 *         }
	 *         if ( 'is_vip' === $field->get_key() ) {
	 *             $field->set_name( 'VIP' )
	 *                 ->set_is_access_rule( true )
	 *                 ->set_value_type( 'boolean' );
	 *         }
	 *         return $field;
	 *     }
	 *
	 * @param Integrations\Incoming_Field $field The field to configure.
	 *
	 * @return Integrations\Incoming_Field The configured field.
	 */
	protected function configure_incoming_field( $field ) {
		return $field;
	}

	/**
	 * Get the enabled outgoing metadata fields for this integration.
	 *
	 * An integration with no saved selection of its own inherits the ESP
	 * integration's effective selection, so a site that predates
	 * per-integration selection keeps syncing what it always did and the
	 * Outbound UI reflects what is actually pushed. An explicitly saved
	 * selection (even an empty one) always wins (NPPD-2107); once saved, only
	 * deleting the integration's option restores inheritance.
	 *
	 * What gets inherited is overridable — see get_inherited_outgoing_fields().
	 *
	 * @return string[] List of enabled field names.
	 */
	public function get_enabled_outgoing_fields() {
		$stored = \get_option( self::OUTGOING_FIELDS_OPTION_PREFIX . $this->id, null );
		if ( null !== $stored && is_array( $stored ) ) {
			return array_values( $stored );
		}
		if ( 'esp' !== $this->get_id() ) {
			return array_values( $this->get_inherited_outgoing_fields() );
		}
		return Sync\Metadata::get_default_enabled_fields();
	}

	/**
	 * The selection this integration inherits when it has never saved one of
	 * its own.
	 *
	 * Defaults to the ESP integration's effective selection, so an un-migrated
	 * site keeps its existing payloads. Sync\Metadata::get_fields() is the
	 * single definition of that set, including its registry-miss fallbacks.
	 *
	 * Override to inherit something else, or return an empty array to opt out of
	 * inheritance entirely (an integration that does so pushes no metadata until
	 * an Outbound selection is saved).
	 *
	 * @return string[] List of inherited field names.
	 */
	protected function get_inherited_outgoing_fields() {
		return Sync\Metadata::get_fields();
	}

	/**
	 * Update the enabled incoming fields for this integration.
	 *
	 * Accepts an array of field keys (as sent by the UI), fetches the full
	 * field data from the integration, and stores the matching raw field arrays.
	 *
	 * @param array $fields Array of field keys, or a map of key => matching_function.
	 *
	 * @return bool True if updated, false otherwise.
	 */
	public function update_enabled_incoming_fields( $fields ) {
		if ( ! is_array( $fields ) ) {
			$fields = [];
		}

		$available = $this->get_available_incoming_fields();
		if ( is_wp_error( $available ) ) {
			$available = [];
		}

		// Build a lookup of available fields by key.
		$available_by_key = [];
		foreach ( $available as $field ) {
			if ( $field instanceof Integrations\Incoming_Field ) {
				$available_by_key[ $field->get_key() ] = $field;
			}
		}

		// Normalize input to a map of key => chosen matching function. Accept both a
		// sequential list of keys (legacy callers) and an associative map (typed UI).
		$key_operator_map = [];
		// PHP 8.0-safe array_is_list(): the array is a list iff re-indexing is a no-op.
		if ( $fields === array_values( $fields ) ) {
			foreach ( $fields as $key ) {
				$key = (string) $key;
				if ( '' === $key ) {
					continue;
				}
				$key_operator_map[ $key ] = null;
			}
		} else {
			foreach ( $fields as $key => $matching_function ) {
				$key = (string) $key;
				if ( '' === $key ) {
					continue;
				}
				$key_operator_map[ $key ] = is_string( $matching_function ) ? $matching_function : null;
			}
		}

		// Store as key => raw_data map, overriding matching_function when chosen.
		$fields_to_store = [];
		foreach ( $key_operator_map as $key => $matching_function ) {
			$raw_data = [];
			if ( isset( $available_by_key[ $key ] ) ) {
				$raw_data = $available_by_key[ $key ]->get_raw_data();
			}
			if ( null !== $matching_function && in_array( $matching_function, self::ALLOWED_INCOMING_MATCHING_FUNCTIONS, true ) ) {
				$raw_data['matching_function'] = $matching_function;
			}
			$fields_to_store[ $key ] = $raw_data;
		}

		$updated = \update_option( self::INCOMING_FIELDS_OPTION_PREFIX . $this->id, $fields_to_store, false );
		\Newspack\Reader_Data_Trust::reset_cache();

		$collisions = array_values( array_intersect( array_keys( $fields_to_store ), \Newspack\Reader_Data_Trust::BROWSER_KEYS ) );
		if ( ! empty( $collisions ) ) {
			Logger::newspack_log(
				'newspack_reader_data_incoming_key_collision',
				sprintf(
					'Incoming fields of %s share a name with reader data the browser writes, so they stay writable and reader-data rules will not match them: %s',
					$this->get_id(),
					implode( ', ', $collisions )
				),
				[
					'integration' => $this->get_id(),
					'keys'        => $collisions,
				],
				'warning'
			);
		}

		return $updated;
	}

	/**
	 * Update the enabled outgoing metadata fields for this integration.
	 *
	 * @param array $fields List of field names to enable.
	 * @return bool True if updated, false otherwise.
	 */
	public function update_enabled_outgoing_fields( $fields ) {
		// Only allow fields that are in the metadata keys map.
		$fields = array_intersect( Sync\Metadata::get_default_fields(), $fields );
		return \update_option( self::OUTGOING_FIELDS_OPTION_PREFIX . $this->id, array_values( $fields ), false );
	}

	/**
	 * Filter metadata keys to only those whose field name is enabled for outgoing sync.
	 *
	 * @param string[] $keys Array of raw metadata keys to filter.
	 * @return array Filtered key-value pairs from Metadata::get_keys().
	 */
	public function filter_enabled_outgoing_fields( $keys ) {
		$enabled_fields = $this->get_enabled_outgoing_fields();
		return array_filter(
			Sync\Metadata::get_keys(),
			function ( $val, $key ) use ( $keys, $enabled_fields ) {
				return in_array( $key, $keys, true ) && in_array( $val, $enabled_fields, true );
			},
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * Get the metadata keys enabled for outgoing sync.
	 *
	 * @param bool $prefixed Optional. Whether to return prefixed keys instead of raw keys. Default false.
	 *
	 * @return string[] List of raw metadata keys.
	 */
	public function get_enabled_outgoing_fields_keys( $prefixed = false ) {
		$enabled_fields = $this->get_enabled_outgoing_fields();
		$keys           = [];

		foreach ( Sync\Metadata::get_keys() as $raw_key => $field_name ) {
			if ( in_array( $field_name, $enabled_fields, true ) ) {
				$keys[] = $prefixed ? $this->get_metadata_prefix() . $field_name : $raw_key;
			}
		}

		return array_unique( $keys );
	}

	/**
	 * Get the account-deletion fields declared by this integration.
	 *
	 * Auto-appended to push-capable integrations' settings (see
	 * get_settings_fields()): deletion propagates through the push pipeline, so
	 * for a push-less integration these would be dead controls. The first field
	 * is a top-level toggle; the second field is gated by the first via the
	 * `condition` predicate honored by the frontend renderer.
	 *
	 * @return array Array of settings field declarations.
	 */
	public function get_account_deletion_fields() {
		$supports_hard_delete = $this->supports_hard_delete();

		// When the integration supports hard delete, expose both options and default
		// to `delete` (matches the historical sync_esp_delete=true default for ESP).
		// Otherwise expose only `flag` and default to it — no point letting publishers
		// pick a mode that will just return `not_implemented` on every deletion.
		$handling_options = [
			[
				'value' => 'flag',
				'label' => __( 'Sync deletion metadata', 'newspack-plugin' ),
			],
		];
		if ( $supports_hard_delete ) {
			array_unshift(
				$handling_options,
				[
					'value' => 'delete',
					'label' => __( 'Delete contact immediately', 'newspack-plugin' ),
				]
			);
		}

		return [
			[
				'key'         => 'sync_account_deletion',
				'type'        => 'checkbox',
				'label'       => __( 'Sync user account deletion', 'newspack-plugin' ),
				'description' => __( 'When a reader account is deleted, propagate the deletion to this integration.', 'newspack-plugin' ),
				'default'     => true,
			],
			[
				'key'         => 'account_deletion_handling',
				'type'        => 'select',
				'label'       => __( 'How to sync deletion', 'newspack-plugin' ),
				'description' => __( 'Choose whether to delete the contact from the integration immediately, or sync reader data with deletion metadata to be handled at the integration level.', 'newspack-plugin' ),
				'default'     => $supports_hard_delete ? 'delete' : 'flag',
				'options'     => $handling_options,
				'condition'   => [
					'field'  => 'sync_account_deletion',
					'equals' => true,
				],
			],
		];
	}

	/**
	 * Get the metadata fields declared by this integration.
	 *
	 * Capability-aware: the outbound group (metadata prefix, outbound sync
	 * toggle, outgoing fields) is declared only for push-capable integrations —
	 * the prefix is only ever read on push paths (prepare_contact()) — and the
	 * inbound group (inbound sync toggle, incoming fields) only for
	 * pull-capable ones, so an integration lacking a direction gets no dead
	 * controls for it.
	 *
	 * @return array Array of settings field declarations.
	 */
	public function get_metadata_fields() {
		$fields = [];
		if ( $this->supports_push() ) {
			$fields[] = [
				'key'         => 'metadata_prefix',
				'type'        => 'text',
				'label'       => __( 'Metadata field prefix', 'newspack-plugin' ),
				'description' => __( 'A string to prefix metadata fields synced to the integration. Required to ensure that metadata field names are unique. Default: NP_', 'newspack-plugin' ),
				'default'     => 'NP_',
			];
			$fields[] = [
				'key'         => 'outgoing_sync_enabled',
				'type'        => 'checkbox',
				'label'       => __( 'Enable outbound sync', 'newspack-plugin' ),
				'description' => __( 'Sync reader data to this integration. Disabling pauses outbound sync, including account-deletion sync, and preserves the outgoing field selection. Changes and deletions that occur while paused are not sent retroactively on re-enable.', 'newspack-plugin' ),
				'default'     => true,
			];
			$fields[] = [
				'key'     => 'outgoing_metadata_fields',
				'type'    => 'metadata',
				'label'   => __( 'Outgoing metadata fields', 'newspack-plugin' ),
				'default' => [],
			];
		}
		if ( $this->supports_pull() ) {
			$fields[] = [
				'key'         => 'incoming_sync_enabled',
				'type'        => 'checkbox',
				'label'       => __( 'Enable inbound sync', 'newspack-plugin' ),
				'description' => __( 'Pull contact data from this integration. Disabling pauses inbound sync and preserves the incoming field selection.', 'newspack-plugin' ),
				'default'     => true,
			];
			$fields[] = [
				'key'     => 'incoming_metadata_fields',
				'type'    => 'metadata',
				'label'   => __( 'Incoming metadata fields', 'newspack-plugin' ),
				'default' => [],
			];
		}
		return $fields;
	}

	/**
	 * Get the metadata prefix for this integration.
	 *
	 * @return string The metadata prefix.
	 */
	public function get_metadata_prefix() {
		$value = \get_option( self::METADATA_PREFIX_OPTION_PREFIX . $this->id, null );
		if ( null !== $value && ! empty( $value ) ) {
			return $value;
		}
		// Lazy migrate from legacy global option.
		$legacy_value = \get_option( Sync\Metadata::PREFIX_OPTION, null );
		if ( null !== $legacy_value && ! empty( $legacy_value ) ) {
			// update option directly to avoid infinite loop.
			\update_option( self::METADATA_PREFIX_OPTION_PREFIX . $this->id, $legacy_value, false );
			return $legacy_value;
		}
		return 'NP_';
	}

	/**
	 * Prepare contact data for this integration by filtering to enabled
	 * outgoing fields and adding the metadata prefix.
	 *
	 * One path for every schema and every integration. Raw keys resolve
	 * through the merged raw_key => name catalog, so both members of a
	 * value-equivalent pair (legacy `account`, new `Account`) land on the
	 * same ESP key whichever spelling a caller hand-built. Sync-control
	 * keys pass through unprefixed. Already-prefixed input passes through
	 * when enabled or when the catalog doesn't know the name at all (custom
	 * fields injected by site snippets must keep working); it is dropped
	 * only when registered but not enabled here — including stale names
	 * from a feature-flag-on period. Filtering is unconditional, including
	 * for `esp`: a saved empty Outbound selection means no metadata fields
	 * for anyone (NPPD-2107).
	 *
	 * @param array $contact Contact data with raw metadata keys.
	 * @return array Contact data with filtered, prefixed metadata.
	 */
	public function prepare_contact( $contact ) {
		if ( ! isset( $contact['metadata'] ) ) {
			return $contact;
		}

		$enabled_fields = $this->get_enabled_outgoing_fields();
		$prefix         = $this->get_metadata_prefix();
		$keys_map       = Sync\Metadata::get_keys();

		// Enabled dynamic-suffix (UTM) families: matched only with a suffix,
		// never as their bare key.
		$utm_raw_keys = [];
		$utm_names    = [];
		foreach ( Sync\Metadata::UTM_RAW_KEYS as $utm_raw_key ) {
			if ( isset( $keys_map[ $utm_raw_key ] ) && in_array( $keys_map[ $utm_raw_key ], $enabled_fields, true ) ) {
				$utm_raw_keys[] = $utm_raw_key;
				$utm_names[]    = $keys_map[ $utm_raw_key ];
			}
		}
		$all_names = array_values( Sync\Metadata::get_all_fields() );

		$prepared = [];
		$explicit = [];
		foreach ( $contact['metadata'] as $key => $value ) {
			if ( in_array( $key, Sync\Metadata::SYNC_CONTROL_KEYS, true ) ) {
				$prepared[ $key ] = $value;
				continue;
			}

			// Already-prefixed input (e.g. added by third-party filters).
			if ( 0 === strpos( $key, $prefix ) ) {
				$name = substr( $key, strlen( $prefix ) );
				// A dynamic-suffix family is never matched as its bare name,
				// so it is kept out of the exact-name match.
				$matched = in_array( $name, $enabled_fields, true ) && ! in_array( $name, $utm_names, true );
				if ( ! $matched ) {
					foreach ( $utm_names as $utm_name ) {
						if ( 0 === strpos( $name, $utm_name ) && $name !== $utm_name ) {
							$matched = true;
							break;
						}
					}
				}
				if ( ! $matched && ! $this->is_catalog_field_name( $name, $all_names ) ) {
					$matched = true;
				}
				if ( $matched ) {
					$prepared[ $key ] = $value;
					$explicit[ $key ] = true;
				}
				continue;
			}

			// Raw key, exact match. UTM families are excluded — a bare UTM
			// raw key carries no value of its own. Raw-vs-raw keeps
			// last-write-wins (legacy parity for same-name siblings like
			// registration_page / current_page_url); only explicitly-supplied
			// prefixed values are protected from being overwritten.
			if ( isset( $keys_map[ $key ] ) && ! in_array( $key, Sync\Metadata::UTM_RAW_KEYS, true ) ) {
				if ( in_array( $keys_map[ $key ], $enabled_fields, true ) ) {
					$out = $prefix . $keys_map[ $key ];
					if ( ! isset( $explicit[ $out ] ) ) {
						$prepared[ $out ] = $value;
					}
				}
				continue;
			}

			// Raw dynamic-suffix keys (e.g. signup_page_utm_source).
			foreach ( $utm_raw_keys as $utm_raw_key ) {
				$raw_prefix = $utm_raw_key . '_';
				if ( 0 === strpos( $key, $raw_prefix ) ) {
					$suffix = substr( $key, strlen( $raw_prefix ) );
					if ( '' !== trim( $suffix ) ) {
						$out = $prefix . $keys_map[ $utm_raw_key ] . $suffix;
						if ( ! isset( $explicit[ $out ] ) ) {
							$prepared[ $out ] = $value;
						}
					}
					break;
				}
			}
		}

		$contact['metadata'] = $prepared;
		return $contact;
	}

	/**
	 * Whether an unprefixed ESP field name belongs to the merged catalog,
	 * including dynamic-suffix matches ("Signup UTM: source" matches the
	 * "Signup UTM: " family). Distinguishes an unregistered custom key
	 * (passes through prepare_contact()) from a registered-but-disabled
	 * field (dropped). Checked against ALL fields, not just available ones,
	 * so a name whose class lost its feature flag still filters.
	 *
	 * @param string   $name      ESP field name (unprefixed).
	 * @param string[] $all_names All catalog names.
	 * @return bool
	 */
	private function is_catalog_field_name( $name, $all_names ) {
		if ( in_array( $name, $all_names, true ) ) {
			return true;
		}
		foreach ( $all_names as $catalog_name ) {
			if ( ': ' === substr( $catalog_name, -2 ) && 0 === strpos( $name, $catalog_name ) && $name !== $catalog_name ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Update the metadata prefix for this integration.
	 *
	 * @param string $prefix The new prefix value.
	 * @return bool True if updated, false otherwise.
	 */
	public function update_metadata_prefix( $prefix ) {
		if ( empty( $prefix ) ) {
			$prefix = 'NP_';
		}
		return \update_option( self::METADATA_PREFIX_OPTION_PREFIX . $this->id, \sanitize_text_field( $prefix ), false );
	}

	/**
	 * Get the settings fields declared by this integration.
	 *
	 * The account-deletion group follows the push capability: deletion sync
	 * routes through push_contact_data()/delete_contact(), so a push-less
	 * integration gets neither field (and its `sync_account_deletion` value
	 * reads as null/falsy, which the deletion dispatcher treats as disabled).
	 * The metadata groups are capability-gated in get_metadata_fields(), and
	 * the webhook group is there only for an integration that declared
	 * endpoints (get_webhook_fields()).
	 *
	 * Memoized per instance — see $settings_fields_cache for why.
	 *
	 * @return array Array of settings field declarations.
	 */
	public function get_settings_fields() {
		if ( null !== $this->settings_fields_cache ) {
			return $this->settings_fields_cache;
		}
		$fields = $this->settings_fields;
		if ( $this->supports_push() ) {
			$fields = array_merge( $fields, $this->get_account_deletion_fields() );
		}
		$this->settings_fields_cache = array_merge( $fields, $this->get_metadata_fields(), $this->get_webhook_fields() );
		return $this->settings_fields_cache;
	}

	/**
	 * Settings field types that are managed by server-side code (e.g., OAuth
	 * callbacks) and must not be writable from the admin settings REST endpoint.
	 *
	 * @var string[]
	 */
	const MANAGED_FIELD_TYPES = [ 'oauth', 'hidden' ];

	/**
	 * Whether a settings field is managed by server-side code and therefore
	 * read-only on the REST settings save path.
	 *
	 * @param string $key The field key.
	 * @return bool True if the field is a managed type, false otherwise.
	 */
	public function is_managed_settings_field( $key ) {
		$field = $this->get_settings_field_by_key( $key );
		if ( ! $field ) {
			return false;
		}
		return in_array( $field['type'] ?? 'text', self::MANAGED_FIELD_TYPES, true );
	}

	/**
	 * Get the value of a settings field.
	 *
	 * @param string $key The field key.
	 * @return mixed The field value, or the default if not set.
	 */
	public function get_settings_field_value( $key ) {
		// Route metadata fields to their dedicated getters.
		if ( 'metadata_prefix' === $key ) {
			return $this->get_metadata_prefix();
		}
		if ( 'outgoing_metadata_fields' === $key ) {
			return $this->get_enabled_outgoing_fields();
		}
		if ( 'incoming_metadata_fields' === $key ) {
			$map = [];
			// Read the operator from stored raw_data: the Incoming_Field constructor does not
			// apply it to the typed property, and some integrations' configure_incoming_field()
			// is a no-op, so get_matching_function() alone would return the default.
			foreach ( $this->get_enabled_incoming_fields() as $field ) {
				$raw                      = $field->get_raw_data();
				$map[ $field->get_key() ] = $raw['matching_function'] ?? $field->get_matching_function();
			}
			return $map;
		}

		$field = $this->get_settings_field_by_key( $key );
		if ( ! $field ) {
			return null;
		}
		$option_name = self::SETTINGS_OPTION_PREFIX . $this->id . '_' . $key;
		$value       = \get_option( $option_name, null );

		if ( null !== $value ) {
			return $value;
		}

		// Account-deletion settings derive from the single legacy `sync_esp_delete`
		// boolean with per-field logic, so they can't use the straight value-copy map.
		if ( 'sync_account_deletion' === $key || 'account_deletion_handling' === $key ) {
			$migrated = $this->migrate_account_deletion_setting( $key, $option_name );
			return null !== $migrated ? $migrated : ( $field['default'] ?? '' );
		}

		// Attempt to migrate old setting if the field is found in the key map.
		if ( isset( self::$legacy_option_map[ $key ] ) ) {
			// Lazy migrate from legacy option.
			$legacy_value = \get_option( self::$legacy_option_map[ $key ], null );
			if ( null !== $legacy_value ) {
				// update option directly to avoid infinite loop.
				\update_option( $option_name, $legacy_value, false );
				return $legacy_value;
			}
		}
		return $field['default'] ?? '';
	}

	/**
	 * Lazily migrate an account-deletion setting from the legacy `sync_esp_delete` option.
	 *
	 * The legacy flag was effectively three-way in behavior:
	 *   - `true`  → hard-delete the contact from the ESP.
	 *   - `false` → keep the contact but remove it from every list (still a deletion signal).
	 * Because *both* states propagated a deletion, a migrated site keeps deletion sync
	 * enabled (`sync_account_deletion = true`) regardless of the legacy value; the legacy
	 * boolean only selects the handling mode: `true → delete`, `false → flag`. Mapping
	 * legacy `false` to `flag` (rather than disabling sync) preserves the old
	 * "don't hard-delete, but still signal the deletion" posture for opted-out sites.
	 *
	 * The `delete` target is additionally gated on `supports_hard_delete()` — mirroring
	 * the field default in get_account_deletion_fields() — so a legacy `true` value never
	 * migrates an integration that can't hard-delete into a mode that would just return
	 * `not_implemented` on every deletion. Such integrations fall through to `flag`.
	 *
	 * Returns null when the legacy option was never set, so the caller falls back to the
	 * field default. The derived value is persisted so this runs once, not on every read.
	 *
	 * @param string $key         The account-deletion field key.
	 * @param string $option_name The option name to persist the migrated value to.
	 * @return mixed|null The migrated value, or null if there is no legacy option to migrate.
	 */
	private function migrate_account_deletion_setting( $key, $option_name ) {
		$legacy_value = \get_option( self::LEGACY_SYNC_DELETE_OPTION, null );
		if ( null === $legacy_value ) {
			return null;
		}
		$migrated = 'sync_account_deletion' === $key
			? true
			: ( \wp_validate_boolean( $legacy_value ) && $this->supports_hard_delete() ? 'delete' : 'flag' );
		// Persist directly to avoid re-running the migration on every read.
		\update_option( $option_name, $migrated );
		return $migrated;
	}

	/**
	 * Update the value of a settings field.
	 *
	 * @param string $key   The field key.
	 * @param mixed  $value The new value.
	 * @return bool True if updated, false otherwise.
	 */
	public function update_settings_field_value( $key, $value ) {
		$field = $this->get_settings_field_by_key( $key );
		if ( ! $field ) {
			return false;
		}
		$sanitized = $this->sanitize_settings_field_value( $field, $value );

		// Route metadata fields to their dedicated setters.
		if ( 'metadata_prefix' === $key ) {
			return $this->update_metadata_prefix( $sanitized );
		}
		if ( 'outgoing_metadata_fields' === $key ) {
			return $this->update_enabled_outgoing_fields( $sanitized );
		}
		if ( 'incoming_metadata_fields' === $key ) {
			return $this->update_enabled_incoming_fields( $sanitized );
		}

		$option_name = self::SETTINGS_OPTION_PREFIX . $this->id . '_' . $key;
		// WP's update_option() short-circuits when the new value equals the implicit
		// missing-option default of false. For a checkbox like sync_account_deletion
		// (default `true`), that means unchecking it on a fresh site never persists —
		// the option is never created, and the next read falls through to the
		// declared `true` default. Detect a missing option via a null sentinel and
		// create it with add_option in that case. Either way, keep these
		// per-integration settings out of the autoload cache (they aren't needed on
		// every request).
		if ( null === \get_option( $option_name, null ) ) {
			return \add_option( $option_name, $sanitized, '', false );
		}
		return \update_option( $option_name, $sanitized, false );
	}

	/**
	 * Get settings config with current values populated, for API responses.
	 *
	 * Child classes can override this method to return filtered or enriched settings.
	 *
	 * @return array Array of field declarations with current values.
	 */
	public function get_settings_config() {
		$fields = $this->get_settings_fields();
		$config = [];
		foreach ( $fields as $field ) {
			$field['value'] = $this->get_settings_field_value( $field['key'] );
			// Inject metadata options for metadata fields.
			if ( 'incoming_metadata_fields' === $field['key'] ) {
				$incoming_fields  = $this->get_filtered_incoming_fields();
				$field['options'] = array_map(
					function ( $incoming_field ) {
						$key     = $incoming_field->get_key();
						$name    = $incoming_field->get_name();
						$options = $incoming_field->get_options();
						return [
							'value'             => $key,
							'label'             => '' !== $name ? $name : $key,
							'value_type'        => $incoming_field->get_value_type(),
							'matching_function' => $incoming_field->get_matching_function(),
							'has_options'       => ! empty( $options ),
							'is_access_rule'    => $incoming_field->is_access_rule(),
						];
					},
					is_wp_error( $incoming_fields ) ? [] : $incoming_fields
				);
			}
			if ( 'outgoing_metadata_fields' === $field['key'] ) {
				// TODO: Drop $field['options'] for outgoing_metadata_fields once consumers have migrated to grouped_options.
				$field['options']         = Sync\Metadata::get_default_fields();
				$field['grouped_options'] = Sync\Metadata::get_grouped_default_fields();
			}
			$config[] = $field;
		}
		return $config;
	}

	/**
	 * Get a settings field declaration by key.
	 *
	 * @param string $key The field key.
	 * @return array|null The field declaration or null if not found.
	 */
	private function get_settings_field_by_key( $key ) {
		foreach ( $this->get_settings_fields() as $field ) {
			if ( $field['key'] === $key ) {
				return $field;
			}
		}
		return null;
	}

	/**
	 * Sanitize a settings field value based on its type.
	 *
	 * @param array $field The field declaration.
	 * @param mixed $value The value to sanitize.
	 * @return mixed The sanitized value.
	 */
	protected function sanitize_settings_field_value( $field, $value ) {
		$type = $field['type'] ?? 'text';
		switch ( $type ) {
			case 'hidden':
			case 'oauth':
				// Server-managed types. Admin POSTs to the settings REST endpoint
				// are filtered out upstream in Integrations::update_integration_settings(),
				// so values land here only via trusted PHP writers (e.g., an OAuth
				// callback). Assumes a single-line, tag-free scalar — sanitize_text_field
				// will strip tags and collapse whitespace, which is fine for opaque
				// tokens but would silently corrupt a multiline secret. Non-scalar
				// payloads fall back to the declared default.
				if ( ! is_scalar( $value ) ) {
					return $field['default'] ?? '';
				}
				return \sanitize_text_field( (string) $value );
			case 'checkbox':
				return (bool) $value;
			case 'number':
				return is_numeric( $value ) ? $value + 0 : ( $field['default'] ?? 0 );
			case 'select':
				$valid_values = array_column( $field['options'] ?? [], 'value' );
				if ( empty( $valid_values ) ) {
					return \sanitize_text_field( $value );
				}
				return in_array( $value, $valid_values, true ) ? $value : ( $field['default'] ?? '' );
			case 'metadata':
				if ( ! is_array( $value ) ) {
					return $field['default'] ?? [];
				}
				// Incoming metadata fields carry a per-field operator: key => matching_function.
				if ( 'incoming_metadata_fields' === ( $field['key'] ?? '' ) ) {
					$sanitized = [];
					// PHP 8.0-safe array_is_list(): the array is a list iff re-indexing is a no-op.
					if ( $value === array_values( $value ) ) {
						// Legacy plain list of enabled keys: keep it a list so
						// update_enabled_incoming_fields() preserves each field's provider-default
						// matching_function (no forced 'default' override).
						foreach ( $value as $key ) {
							$key = \sanitize_text_field( (string) $key );
							if ( '' === $key ) {
								continue;
							}
							$sanitized[] = $key;
						}
					} else {
						foreach ( $value as $key => $operator ) {
							$key = \sanitize_text_field( (string) $key );
							if ( '' === $key ) {
								continue;
							}
							// An operator outside the allowlist maps to null (no override) rather than
							// 'default', which is itself a valid operator: coercing would silently
							// downgrade a typed field's provider default (e.g. list__in for a
							// multiselect) to exact match, which never matches such a field.
							$sanitized[ $key ] = ( is_string( $operator ) && in_array( $operator, self::ALLOWED_INCOMING_MATCHING_FUNCTIONS, true ) ) ? $operator : null;
						}
					}
					return $sanitized;
				}
				return array_values( array_map( 'sanitize_text_field', $value ) );
			case 'textarea':
				return \sanitize_textarea_field( $value );
			case 'text':
			case 'password':
			default:
				return \sanitize_text_field( $value );
		}
	}
}
