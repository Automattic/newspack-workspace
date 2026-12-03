<?php // phpcs:disable WordPress.Files.FileName.InvalidClassFileName, Squiz.Commenting.FunctionComment.Missing, Squiz.Commenting.ClassComment.Missing, Squiz.Commenting.VariableComment.Missing, Squiz.Commenting.FileComment.Missing, Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed

if ( ! class_exists( 'Newspack_Newsletters_Contacts' ) ) {
	class Newspack_Newsletters_Contacts {
		/**
		 * All calls made to add_and_remove_lists() during this test run.
		 * Reset this in each test's set_up() via reset_calls().
		 *
		 * @var array[] Each entry: [ 'email', 'lists_to_add', 'lists_to_remove', 'context' ]
		 */
		public static $add_and_remove_lists_calls = [];

		/**
		 * Calls to delete(). Each entry: [ 'email', 'context' ].
		 *
		 * @var array[]
		 */
		public static $delete_calls = [];

		/**
		 * Calls to upsert(). Each entry: [ 'contact', 'master_list_id', 'context', 'existing_contact' ].
		 *
		 * @var array[]
		 */
		public static $upsert_calls = [];

		/**
		 * Fixture returned by get_fields(). Set in tests that exercise code paths
		 * calling Newspack_Newsletters_Contacts::get_fields(). An array returns as-is;
		 * a WP_Error is returned to simulate provider failure.
		 *
		 * @var array|\WP_Error
		 */
		public static $fields_fixture = [];

		/**
		 * If set, add_and_remove_lists() returns this value instead of true.
		 * Use a WP_Error to simulate provider failure.
		 *
		 * @var mixed
		 */
		public static $next_return = null;

		/**
		 * If set, the next add_and_remove_lists() call will throw this Throwable.
		 * Single-shot: the property is reset to null after firing.
		 *
		 * @var \Throwable|null
		 */
		public static $next_throw = null;

		public static function reset_calls() {
			self::$add_and_remove_lists_calls = [];
			self::$delete_calls               = [];
			self::$upsert_calls               = [];
			self::$fields_fixture             = [];
			self::$next_return                = null;
			self::$next_throw                 = null;
		}

		public static function add_and_remove_lists( $email, $lists_to_add, $lists_to_remove, $context = '' ) {
			self::$add_and_remove_lists_calls[] = [
				'email'           => $email,
				'lists_to_add'    => $lists_to_add,
				'lists_to_remove' => $lists_to_remove,
				'context'         => $context,
			];
			if ( null !== self::$next_throw ) {
				$exception        = self::$next_throw;
				self::$next_throw = null;
				throw $exception;
			}
			return null === self::$next_return ? true : self::$next_return;
		}

		public static function delete( $email, $context = '' ) {
			self::$delete_calls[] = [
				'email'   => $email,
				'context' => $context,
			];
			if ( null !== self::$next_throw ) {
				$exception        = self::$next_throw;
				self::$next_throw = null;
				throw $exception;
			}
			return null === self::$next_return ? true : self::$next_return;
		}

		public static function upsert( $contact, $master_list_id, $context = '', $existing_contact = null ) {
			self::$upsert_calls[] = [
				'contact'          => $contact,
				'master_list_id'   => $master_list_id,
				'context'          => $context,
				'existing_contact' => $existing_contact,
			];
			if ( null !== self::$next_throw ) {
				$exception        = self::$next_throw;
				self::$next_throw = null;
				throw $exception;
			}
			return null === self::$next_return ? true : self::$next_return;
		}

		public static function update_lists( $email, $lists, $context = '' ) {
			self::$add_and_remove_lists_calls[] = [
				'email'           => $email,
				'lists_to_add'    => [],
				'lists_to_remove' => [],
				'lists'           => $lists,
				'context'         => $context,
			];
			// Honors $next_return like its siblings, so tests can drive the
			// provider-error branches (e.g. the 'not supported' answer a
			// provider without list management returns).
			return null === self::$next_return ? true : self::$next_return;
		}

		public static function get_fields( $list_id = null ) {
			return self::$fields_fixture;
		}
	}
}

if ( ! class_exists( 'Newspack_Newsletters' ) ) {
	class Newspack_Newsletters {
		const EMAIL_HTML_META                   = 'newspack_email_html';
		const NEWSPACK_NEWSLETTERS_PALETTE_META = 'newspack_newsletters_color_palette';

		public static function update_color_palette( $palette ) {
			return update_option(
				self::NEWSPACK_NEWSLETTERS_PALETTE_META,
				wp_json_encode(
					array_merge(
						json_decode( (string) get_option( self::NEWSPACK_NEWSLETTERS_PALETTE_META, '{}' ), true ) ?? [],
						$palette
					)
				)
			);
		}

		/**
		 * Default return value of is_service_provider_configured(). Tests that
		 * exercise the "provider not selected" branch can flip this to false
		 * via reset_calls() / direct assignment, then restore it.
		 *
		 * @var bool
		 */
		public static $is_service_provider_configured = true;

		public static function reset_calls() {
			self::$is_service_provider_configured = true;
		}

		/**
		 * How many times get_esp_lists() has been called. In production each call
		 * asks the ESP, so tests can assert a code path makes none.
		 *
		 * @var int
		 */
		public static $esp_lists_calls = 0;

		/**
		 * What get_esp_lists() returns. Set a WP_Error to simulate the ESP failing.
		 *
		 * @var array|\WP_Error
		 */
		public static $esp_lists_fixture = [];

		/**
		 * The configured ESP's lists. Empty unless a test sets $esp_lists_fixture.
		 *
		 * @return array|\WP_Error
		 */
		public static function get_esp_lists() {
			++self::$esp_lists_calls;
			return self::$esp_lists_fixture;
		}

		public static function service_provider() {
			return get_option( 'newspack_newsletters_service_provider', false );
		}

		public static function get_service_provider() {
			return new Newspack_Newsletters_Service_Provider();
		}

		public static function is_service_provider_configured() {
			return self::$is_service_provider_configured;
		}
	}
}

if ( ! class_exists( 'Newspack_Newsletters_Settings' ) ) {
	class Newspack_Newsletters_Settings {}
}

if ( ! class_exists( 'Newspack_Newsletters_Subscription' ) ) {
	class Newspack_Newsletters_Subscription {
		/**
		 * Configurable per-email contact list state. Keys are email addresses.
		 * Set this in tests to simulate a contact already subscribed to certain lists.
		 * Example: self::$contact_lists['user@example.com'] = ['list-123'];
		 *
		 * @var array[]
		 */
		public static $contact_lists = [];

		/**
		 * Configurable per-email contact data returned by get_contact_data().
		 * Keys are email addresses; values are the provider payload (or WP_Error).
		 *
		 * @var array
		 */
		public static $contact_data = [];

		/**
		 * Configurable lists config returned by get_lists(). Null keeps the
		 * default single list; a WP_Error is returned as-is.
		 *
		 * @var array|\WP_Error|null
		 */
		public static $lists = null;

		/**
		 * Number of get_lists() calls since the last reset.
		 *
		 * @var int
		 */
		public static $get_lists_calls = 0;

		/**
		 * Number of get_contact_lists() calls since the last reset.
		 *
		 * @var int
		 */
		public static $get_contact_lists_calls = 0;

		/**
		 * Return value of has_subscription_management(). Tests of a provider
		 * without list management flip this to false.
		 *
		 * @var bool
		 */
		public static $has_subscription_management = true;

		public static function reset_calls() {
			self::$contact_lists               = [];
			self::$contact_data                = [];
			self::$lists                       = null;
			self::$get_lists_calls             = 0;
			self::$get_contact_lists_calls     = 0;
			self::$has_subscription_management = true;
		}

		public static function has_subscription_management() {
			return self::$has_subscription_management;
		}

		public static function get_contact_lists( $email ) {
			self::$get_contact_lists_calls++;
			return self::$contact_lists[ $email ] ?? [];
		}

		public static function get_contact_data( $email, $return_details = false ) {
			if ( ! isset( self::$contact_data[ $email ] ) ) {
				return new \WP_Error( 'newspack_newsletters_contact_not_found', 'Contact not found' );
			}
			return self::$contact_data[ $email ];
		}

		public static function get_lists() {
			self::$get_lists_calls++;
			if ( null !== self::$lists ) {
				return self::$lists;
			}
			return [
				[
					'active' => true,
					'name'   => 'test',
					'id'     => '123',
				],
			];
		}
	}
}

if ( ! class_exists( 'Newspack_Newsletters_Service_Provider' ) ) {
	class Newspack_Newsletters_Service_Provider {
		public $service = 'mailchimp';

		/**
		 * Emails passed to clear_contact_data(), in call order. Static because
		 * Newspack_Newsletters::get_service_provider() returns a fresh instance
		 * per call; reset directly in tests that assert on it.
		 *
		 * @var string[]
		 */
		public static $cleared_emails = [];

		public static function get_lists() {
			return [
				[
					'active' => true,
					'name'   => 'test',
					'id'     => '123',
				],
			];
		}

		public function clear_contact_data( $email ) {
			self::$cleared_emails[] = $email;
		}
	}
}
