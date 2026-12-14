<?php
/**
 * In-memory ESP for tests that need a provider with subscription management.
 *
 * @package Newspack_Newsletters
 */

/**
 * Stores contacts in an option, so the database rollback between tests resets them.
 */
class Newspack_Newsletters_Test_ESP extends Newspack_Newsletters_Service_Provider {
	const CONTACTS_OPTION = 'newspack_newsletters_test_esp_contacts';

	/**
	 * Whether the provider supports local lists.
	 *
	 * @var bool
	 */
	public static $support_local_lists = false;

	/**
	 * Calls made to update_contact_lists(), for assertions.
	 *
	 * @var array[]
	 */
	public static $update_calls = [];

	/**
	 * Called once, right after the next contact-lists read, to stand in for another
	 * request writing to the ESP at that moment.
	 *
	 * @var callable|null
	 */
	public static $after_next_read = null;

	/**
	 * When set, the next update removes only this many lists and then fails, as a
	 * provider does when an API call fails partway through a batch.
	 *
	 * @var int|null
	 */
	public static $fail_after_removals = null;

	/**
	 * When true, the read after a failed update returns no lists, as providers do
	 * when the read itself fails.
	 *
	 * @var bool
	 */
	public static $empty_read_after_failure = false;

	/**
	 * Whether the next read should come back empty.
	 *
	 * @var bool
	 */
	private static $next_read_empty = false;

	/**
	 * When set, contact-list reads fail with this error.
	 *
	 * @var WP_Error|null
	 */
	public static $read_error = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->service    = 'test_esp';
		$this->controller = null;
		parent::__construct();
	}

	/**
	 * Register the provider.
	 *
	 * @param array $providers Registered providers.
	 * @return array
	 */
	public static function register( $providers ) {
		$providers['test_esp'] = [
			'name'  => 'Test ESP',
			'class' => __CLASS__,
		];
		return $providers;
	}

	/**
	 * Set a contact's lists directly.
	 *
	 * @param string   $email Email address.
	 * @param string[] $lists List IDs.
	 */
	public static function set_contact( $email, $lists ) {
		$contacts           = get_option( self::CONTACTS_OPTION, [] );
		$contacts[ $email ] = array_values( $lists );
		update_option( self::CONTACTS_OPTION, $contacts );
	}

	/**
	 * All stored contacts.
	 *
	 * @return array
	 */
	private function contacts() {
		$contacts = get_option( self::CONTACTS_OPTION, [] );
		return is_array( $contacts ) ? $contacts : [];
	}

	/**
	 * API credentials.
	 *
	 * @return array
	 */
	public function api_credentials() {
		return [ 'api_key' => 'test' ];
	}

	/**
	 * Set API credentials.
	 *
	 * @param array $credentials Credentials.
	 * @return bool
	 */
	public function set_api_credentials( $credentials ) {
		return true;
	}

	/**
	 * Whether the provider has credentials.
	 *
	 * @return bool
	 */
	public function has_api_credentials() {
		return true;
	}

	/**
	 * Conditional tag support.
	 *
	 * @return array
	 */
	public static function get_conditional_tag_support() {
		return [];
	}

	/**
	 * Set list for a campaign.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $list_id List ID.
	 * @return array
	 */
	public function list( $post_id, $list_id ) {
		return [];
	}

	/**
	 * Retrieve a campaign.
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	public function retrieve( $post_id ) {
		return [];
	}

	/**
	 * Send a test.
	 *
	 * @param int      $post_id Post ID.
	 * @param string[] $emails  Emails.
	 * @return array
	 */
	public function test( $post_id, $emails ) {
		return [];
	}

	/**
	 * Sync a campaign.
	 *
	 * @param WP_Post $post Post.
	 * @return array
	 */
	public function sync( $post ) {
		return [];
	}

	/**
	 * Send a newsletter.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public function send_newsletter( $post ) {
		return true;
	}

	/**
	 * Remote lists.
	 *
	 * @return array
	 */
	public function get_lists() {
		return [];
	}

	/**
	 * Send lists.
	 *
	 * @param array $args     Args.
	 * @param bool  $to_array Whether to return arrays.
	 * @return array
	 */
	public function get_send_lists( $args, $to_array = false ) {
		return [];
	}

	/**
	 * Add a contact to a list.
	 *
	 * @param array        $contact Contact data.
	 * @param string|false $list_id List ID.
	 * @return array
	 */
	public function add_contact( $contact, $list_id = false ) {
		$contacts = $this->contacts();
		$email    = $contact['email'];
		$lists    = isset( $contacts[ $email ] ) ? $contacts[ $email ] : [];
		if ( $list_id && ! in_array( $list_id, $lists, true ) ) {
			$lists[] = $list_id;
		}
		self::set_contact( $email, $lists );
		return [ 'email' => $email ];
	}

	/**
	 * Get contact data.
	 *
	 * @param string $email          Email address.
	 * @param bool   $return_details Whether to return details.
	 * @return array|WP_Error
	 */
	public function get_contact_data( $email, $return_details = false ) {
		$contacts = $this->contacts();
		if ( ! isset( $contacts[ $email ] ) ) {
			return new WP_Error( 'test_esp_not_found', 'Contact not found.' );
		}
		return [
			'id'    => md5( $email ),
			'email' => $email,
		];
	}

	/**
	 * Get a contact's lists.
	 *
	 * @param string $email Email address.
	 * @return string[]
	 */
	public function get_contact_lists( $email ) {
		if ( self::$read_error ) {
			return self::$read_error;
		}
		$contacts = $this->contacts();
		$lists    = isset( $contacts[ $email ] ) ? $contacts[ $email ] : [];
		if ( self::$next_read_empty ) {
			self::$next_read_empty = false;
			return [];
		}
		if ( self::$after_next_read ) {
			$callback              = self::$after_next_read;
			self::$after_next_read = null;
			$callback();
		}
		return $lists;
	}

	/**
	 * Add and remove a contact's lists.
	 *
	 * @param string   $email           Email address.
	 * @param string[] $lists_to_add    Lists to add.
	 * @param string[] $lists_to_remove Lists to remove.
	 * @return bool
	 */
	public function update_contact_lists( $email, $lists_to_add = [], $lists_to_remove = [] ) {
		self::$update_calls[] = [
			'email'  => $email,
			'add'    => array_values( (array) $lists_to_add ),
			'remove' => array_values( (array) $lists_to_remove ),
		];
		$lists_to_remove = array_values( (array) $lists_to_remove );
		$failure         = null;
		if ( null !== self::$fail_after_removals ) {
			$lists_to_remove           = array_slice( $lists_to_remove, 0, self::$fail_after_removals );
			self::$fail_after_removals = null;
			$failure                   = new WP_Error( 'test_esp_partial_failure', 'The ESP stopped partway.' );
		}
		$lists = array_diff( array_unique( array_merge( $this->get_contact_lists( $email ), (array) $lists_to_add ) ), $lists_to_remove );
		self::set_contact( $email, $lists );
		if ( $failure ) {
			self::$next_read_empty = self::$empty_read_after_failure;
		}
		return $failure ? $failure : true;
	}

	/**
	 * Get a tag ID.
	 *
	 * @param string      $tag_name            Tag name.
	 * @param bool        $create_if_not_found Whether to create it.
	 * @param string|null $list_id             List ID.
	 * @return null
	 */
	public function get_tag_id( $tag_name, $create_if_not_found = true, $list_id = null ) {
		return null;
	}

	/**
	 * Get a tag.
	 *
	 * @param string      $tag_id  Tag ID.
	 * @param string|null $list_id List ID.
	 * @return null
	 */
	public function get_tag_by_id( $tag_id, $list_id = null ) {
		return null;
	}

	/**
	 * Create a tag.
	 *
	 * @param string      $tag     Tag.
	 * @param string|null $list_id List ID.
	 * @return null
	 */
	public function create_tag( $tag, $list_id = null ) {
		return null;
	}

	/**
	 * Update a tag.
	 *
	 * @param string      $tag_id  Tag ID.
	 * @param string      $tag     Tag.
	 * @param string|null $list_id List ID.
	 * @return null
	 */
	public function update_tag( $tag_id, $tag, $list_id = null ) {
		return null;
	}

	/**
	 * Tag a contact.
	 *
	 * @param string      $email   Email address.
	 * @param string      $tag     Tag.
	 * @param string|null $list_id List ID.
	 * @return bool
	 */
	public function add_tag_to_contact( $email, $tag, $list_id = null ) {
		return true;
	}

	/**
	 * Untag a contact.
	 *
	 * @param string      $email   Email address.
	 * @param string      $tag     Tag.
	 * @param string|null $list_id List ID.
	 * @return bool
	 */
	public function remove_tag_from_contact( $email, $tag, $list_id = null ) {
		return true;
	}

	/**
	 * A contact's tag IDs.
	 *
	 * @param string $email Email address.
	 * @return array
	 */
	public function get_contact_tags_ids( $email ) {
		return [];
	}

	/**
	 * Save hook.
	 *
	 * @param int    $meta_id  Meta ID.
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 * @return bool
	 */
	public function save( $meta_id, $post_id, $meta_key ) {
		return true;
	}

	/**
	 * Send hook.
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public function send( $post ) {
		return true;
	}

	/**
	 * Trash hook.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function trash( $post_id ) {
		return true;
	}

	/**
	 * Usage report.
	 *
	 * @return null
	 */
	public function get_usage_report() {
		return null;
	}
}
