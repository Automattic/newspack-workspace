<?php
/**
 * What an integration's webhook handler asks the framework to do.
 *
 * @package Newspack
 */

namespace Newspack\Reader_Activation\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Webhook Result Class.
 *
 * A handler reads the request and returns one of these. It does not write:
 * the framework carries the result out, answers the platform and logs the
 * request, so every handler gets the same response codes and the same log.
 *
 * - store():      the payload carries the values. Stored without a call back
 *                 to the platform.
 * - pull():       the payload only names the contact. The values are fetched
 *                 from the sending integration.
 * - queue_pull(): the payload names several contacts. They are staged for the
 *                 pull queue; nothing is fetched or written in the request.
 * - ignored():    nothing to do: a test ping, an event the integration does
 *                 not handle.
 * - error():      the handler could not make sense of the request.
 */
final class Webhook_Result {
	const TYPE_STORE      = 'store';
	const TYPE_PULL       = 'pull';
	const TYPE_QUEUE_PULL = 'queue_pull';
	const TYPE_IGNORED    = 'ignored';
	const TYPE_ERROR      = 'error';

	/**
	 * One of the TYPE_* constants.
	 *
	 * @var string
	 */
	private $type;

	/**
	 * The reader a single-reader result is about: an email address or a user ID.
	 *
	 * @var int|string|null
	 */
	private $reader = null;

	/**
	 * The readers a batch names.
	 *
	 * @var array
	 */
	private $readers = [];

	/**
	 * Field key => value pairs to store.
	 *
	 * @var array
	 */
	private $data = [];

	/**
	 * Store options.
	 *
	 * @var array
	 */
	private $options = [];

	/**
	 * A code for an ignored request or an error.
	 *
	 * @var string
	 */
	private $code = '';

	/**
	 * An error's message.
	 *
	 * @var string
	 */
	private $message = '';

	/**
	 * The status code to answer with.
	 *
	 * @var int
	 */
	private $http_status = 200;

	/**
	 * Use the factories.
	 *
	 * @param string $type One of the TYPE_* constants.
	 */
	private function __construct( string $type ) {
		$this->type = $type;
	}

	/**
	 * Store values the payload carries.
	 *
	 * @param int|string $reader  The reader's email address or user ID.
	 * @param array      $data    Field key => value pairs, as pull_contact_data() returns them.
	 * @param array      $options {
	 *     Optional.
	 *
	 *     @type bool   $create_if_missing       Create the reader when the email has no account. Default false.
	 *     @type string $display_name            Display name for a created reader. Default empty.
	 *     @type bool   $send_verification_email Send a created reader the verification email. Default true.
	 * }
	 * @return self
	 */
	public static function store( $reader, array $data, array $options = [] ): self {
		$result          = new self( self::TYPE_STORE );
		$result->reader  = $reader;
		$result->data    = $data;
		$result->options = [
			'create_if_missing'       => ! empty( $options['create_if_missing'] ),
			'display_name'            => isset( $options['display_name'] ) && is_scalar( $options['display_name'] ) ? (string) $options['display_name'] : '',
			'send_verification_email' => ! isset( $options['send_verification_email'] ) || $options['send_verification_email'],
		];
		return $result;
	}

	/**
	 * Fetch the reader's values from the sending integration and store them.
	 *
	 * @param int|string $reader The reader's email address or user ID.
	 * @return self
	 */
	public static function pull( $reader ): self {
		$result         = new self( self::TYPE_PULL );
		$result->reader = $reader;
		return $result;
	}

	/**
	 * Stage several readers for the pull queue.
	 *
	 * A list of exactly one reader is a pull().
	 *
	 * @param array $readers Email addresses or user IDs.
	 * @return self
	 */
	public static function queue_pull( array $readers ): self {
		$readers = array_values( $readers );
		if ( 1 === count( $readers ) ) {
			return self::pull( $readers[0] );
		}
		$result          = new self( self::TYPE_QUEUE_PULL );
		$result->readers = $readers;
		return $result;
	}

	/**
	 * There is nothing to do for this request. Answered with a 200, so the
	 * platform does not send it again.
	 *
	 * @param string $code Why, as a short code for the log.
	 * @return self
	 */
	public static function ignored( string $code ): self {
		$result       = new self( self::TYPE_IGNORED );
		$result->code = $code;
		return $result;
	}

	/**
	 * The handler could not act on the request.
	 *
	 * @param string $code        A short code for the log and the response.
	 * @param string $message     A message for the log. Must carry no reader data.
	 * @param int    $http_status The status to answer with, 400 to 599. Default 500.
	 * @return self
	 */
	public static function error( string $code, string $message, int $http_status = 500 ): self {
		$result              = new self( self::TYPE_ERROR );
		$result->code        = $code;
		$result->message     = $message;
		$result->http_status = $http_status >= 400 && $http_status <= 599 ? $http_status : 500;
		return $result;
	}

	/**
	 * The result's type.
	 *
	 * @return string One of the TYPE_* constants.
	 */
	public function get_type(): string {
		return $this->type;
	}

	/**
	 * The reader a single-reader result is about.
	 *
	 * @return int|string|null
	 */
	public function get_reader() {
		return $this->reader;
	}

	/**
	 * The readers a batch names.
	 *
	 * @return array
	 */
	public function get_readers(): array {
		return $this->readers;
	}

	/**
	 * The values to store.
	 *
	 * @return array
	 */
	public function get_data(): array {
		return $this->data;
	}

	/**
	 * The store options.
	 *
	 * @return array
	 */
	public function get_options(): array {
		return $this->options;
	}

	/**
	 * The code of an ignored request or an error.
	 *
	 * @return string
	 */
	public function get_code(): string {
		return $this->code;
	}

	/**
	 * An error's message.
	 *
	 * @return string
	 */
	public function get_message(): string {
		return $this->message;
	}

	/**
	 * The status code to answer with.
	 *
	 * @return int
	 */
	public function get_http_status(): int {
		return $this->http_status;
	}
}
