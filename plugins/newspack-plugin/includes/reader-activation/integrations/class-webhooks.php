<?php
/**
 * Integrations webhooks: routes and request lifecycle.
 *
 * @package Newspack
 */

namespace Newspack\Reader_Activation\Integrations;

use Newspack\Reader_Activation\Integration;
use Newspack\Reader_Activation\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Webhooks Class.
 *
 * Gives every endpoint an integration declares a REST route, and wraps each
 * request the same way: the integration must be active, the integration
 * authenticates the request, its handler says what it wants done, the
 * framework does it. Whatever happens on the way, the platform gets an answer
 * and the request gets exactly one row in the webhook log.
 *
 * Handlers return a Webhook_Result and write nothing. One reader is stored or
 * pulled in the request; several are staged for the pull queue, so a request
 * never does per-reader work for a batch.
 */
final class Webhooks {
	/**
	 * The most readers one request may stage. A larger batch is refused whole.
	 */
	const MAX_QUEUED_READERS = 500;

	/**
	 * Whether a webhook request is being handled.
	 *
	 * @var bool
	 */
	private static $handling_request = false;

	/**
	 * Whether the integration's handler is running.
	 *
	 * @var bool
	 */
	private static $in_handler = false;

	/**
	 * Whether the request being handled passed authentication.
	 *
	 * @var bool
	 */
	private static $authenticated = false;

	/**
	 * How many times the handler called the store step itself.
	 *
	 * @var int
	 */
	private static $direct_stores = 0;

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
		add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'let_malformed_json_through' ], 10, 3 );
	}

	/**
	 * Let a webhook request with a malformed JSON body reach its callback.
	 *
	 * The REST server refuses such a body before any callback runs, which for
	 * a webhook means a request that was answered and never logged. Clearing
	 * that one error puts the request through the lifecycle instead: it is
	 * authenticated, and the handler, which finds no parsed body, decides what
	 * to answer. Requests to any other route are left alone.
	 *
	 * @param mixed            $response The response so far: a WP_Error when the request was refused.
	 * @param array            $handler  The route handler matched to the request.
	 * @param \WP_REST_Request $request  The request.
	 * @return mixed
	 */
	public static function let_malformed_json_through( $response, $handler, $request ) {
		if (
			\is_wp_error( $response )
			&& 'rest_invalid_json' === $response->get_error_code()
			&& [ __CLASS__, 'handle_request' ] === ( $handler['callback'] ?? null )
		) {
			return null;
		}
		return $response;
	}

	/**
	 * Register one route per declared endpoint, for every registered
	 * integration: a request to a disabled integration is answered and logged
	 * here rather than falling through to a generic 404.
	 *
	 * The permission callback lets every request in. Authentication is the
	 * integration's and runs inside the callback, so a refusal is logged.
	 */
	public static function register_routes(): void {
		foreach ( Integrations::get_available_integrations() as $integration ) {
			foreach ( $integration->get_webhooks() as $endpoint => $webhook ) {
				register_rest_route(
					NEWSPACK_API_NAMESPACE,
					sprintf(
						'/integrations/(?P<integration_id>%s)/webhooks/(?P<endpoint>%s)',
						// WP_REST_Server matches routes between `@` delimiters.
						preg_quote( $integration->get_id(), '@' ),
						preg_quote( $endpoint, '@' )
					),
					[
						'methods'             => $webhook['methods'],
						'callback'            => [ __CLASS__, 'handle_request' ],
						'permission_callback' => '__return_true',
						// Which integrations take webhooks is the publisher's to share.
						'show_in_index'       => false,
					]
				);
			}
		}
	}

	/**
	 * Whether a webhook request is being handled.
	 *
	 * @return bool
	 */
	public static function is_handling_request(): bool {
		return self::$handling_request;
	}

	/**
	 * Note a call to the store step. Called by Contact_Pull::store_contact_data().
	 *
	 * Only calls made while a handler runs are counted: those are the handler
	 * writing readers itself instead of returning what it wants done.
	 */
	public static function note_direct_store(): void {
		if ( self::$in_handler ) {
			++self::$direct_stores;
		}
	}

	/**
	 * Handle a request to a webhook endpoint.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return \WP_REST_Response `{ status }`, plus `code` when there is one. Never reader data.
	 */
	public static function handle_request( \WP_REST_Request $request ): \WP_REST_Response {
		$started = microtime( true );
		// A row that says "failed" until something better is known, so an exit
		// nobody planned for is still logged as what it is.
		// From the URL only. $request['endpoint'] would let a query argument or
		// a body key of that name, which a platform's payload may well have,
		// choose the integration and the handler.
		$route = $request->get_url_params();
		$row   = [
			'integration_id' => (string) ( $route['integration_id'] ?? '' ),
			'endpoint'       => (string) ( $route['endpoint'] ?? '' ),
			'method'         => $request->get_method(),
			'status'         => Webhook_Log::STATUS_FAILED,
			'http_status'    => 500,
		];

		self::$handling_request = true;
		self::$in_handler       = false;
		self::$authenticated    = false;
		self::$direct_stores    = 0;

		try {
			$row = array_merge( $row, self::process( $request, $row['integration_id'], $row['endpoint'] ) );
		} catch ( \Throwable $e ) {
			$thrown = self::describe_throwable( $e );
			// Before authentication passed, nothing vouches for the sender: an
			// authenticator that throws on a request it did not expect, such as
			// one missing its signature header, has refused it. Logged as a
			// rejection so that repeats collapse, like any other refusal.
			$row = array_merge(
				$row,
				self::$authenticated
					? self::outcome( Webhook_Log::STATUS_FAILED, 500, 'handler_exception', $thrown )
					: self::outcome( Webhook_Log::STATUS_REJECTED, 401, 'authentication_error', $thrown )
			);
		} finally {
			$direct_stores          = self::$direct_stores;
			self::$handling_request = false;
			self::$in_handler       = false;
			self::$authenticated    = false;
			self::$direct_stores    = 0;
		}

		if ( $direct_stores > 1 ) {
			$row = self::flag_direct_stores( $row, $direct_stores );
		}

		$row['duration_ms'] = (int) round( ( microtime( true ) - $started ) * 1000 );
		Webhook_Log::record( $row );

		$body = [ 'status' => $row['status'] ];
		if ( ! empty( $row['error_code'] ) ) {
			$body['code'] = $row['error_code'];
		}
		return new \WP_REST_Response( $body, $row['http_status'] );
	}

	/**
	 * Run a request through the lifecycle and return what to log for it.
	 *
	 * @param \WP_REST_Request $request        The request.
	 * @param string           $integration_id The integration the route belongs to.
	 * @param string           $endpoint       The endpoint slug.
	 * @return array Webhook_Log::record() arguments describing the outcome.
	 */
	private static function process( \WP_REST_Request $request, string $integration_id, string $endpoint ): array {
		$integration = Integrations::get_integration( $integration_id );
		$webhook     = $integration ? ( $integration->get_webhooks()[ $endpoint ] ?? null ) : null;
		if ( ! $webhook ) {
			return self::outcome( Webhook_Log::STATUS_REJECTED, 404, 'endpoint_not_found' );
		}
		if ( ! Integrations::is_enabled( $integration_id ) || ! $integration->is_set_up() ) {
			return self::outcome( Webhook_Log::STATUS_REJECTED, 404, 'integration_inactive' );
		}

		$authenticated = $integration->authenticate_webhook( $request, $endpoint );
		if ( true !== $authenticated ) {
			return \is_wp_error( $authenticated )
				? self::outcome( Webhook_Log::STATUS_REJECTED, 401, (string) $authenticated->get_error_code(), $authenticated->get_error_message() )
				: self::outcome( Webhook_Log::STATUS_REJECTED, 401, 'authentication_failed' );
		}

		self::$authenticated = true;
		self::$in_handler    = true;
		try {
			$result = $integration->{$webhook['method']}( $request );
		} finally {
			self::$in_handler = false;
		}
		if ( ! $result instanceof Webhook_Result ) {
			return self::outcome( Webhook_Log::STATUS_FAILED, 500, 'invalid_handler_result', 'The handler did not return a Webhook_Result.' );
		}

		switch ( $result->get_type() ) {
			case Webhook_Result::TYPE_STORE:
				return [ 'action' => Webhook_Result::TYPE_STORE ] + self::carry_out_store( $integration, $result );
			case Webhook_Result::TYPE_PULL:
				return [ 'action' => Webhook_Result::TYPE_PULL ] + self::carry_out_pull( $integration, $result );
			case Webhook_Result::TYPE_QUEUE_PULL:
				return [ 'action' => Webhook_Result::TYPE_QUEUE_PULL ] + self::carry_out_queue_pull( $integration, $result );
			case Webhook_Result::TYPE_ERROR:
				return self::outcome( Webhook_Log::STATUS_FAILED, $result->get_http_status(), $result->get_code(), $result->get_message() );
			default:
				return self::outcome( Webhook_Log::STATUS_IGNORED, 200, $result->get_code() );
		}
	}

	/**
	 * Store the values a handler read from the payload.
	 *
	 * @param Integration    $integration The integration that received the request.
	 * @param Webhook_Result $result      The handler's result.
	 * @return array Webhook_Log::record() arguments describing the outcome.
	 */
	private static function carry_out_store( Integration $integration, Webhook_Result $result ): array {
		if ( ! self::can_store( $integration ) ) {
			return self::outcome( Webhook_Log::STATUS_IGNORED, 200, 'pull_disabled' );
		}

		$stored = Contact_Pull::store_contact_data_for_reader( $result->get_reader(), $integration, $result->get_data(), $result->get_options() );
		if ( \is_wp_error( $stored ) ) {
			if ( self::is_unusable_reader( $stored ) ) {
				return self::outcome( Webhook_Log::STATUS_IGNORED, 200, (string) $stored->get_error_code() );
			}
			// A store that failed on one field may have written others first.
			$reader = (array) $stored->get_error_data();
			return self::outcome( Webhook_Log::STATUS_FAILED, 500, (string) $stored->get_error_code(), $stored->get_error_message() )
				+ self::reader_columns( (int) ( $reader['user_id'] ?? 0 ) )
				+ [
					'reader_created' => ! empty( $reader['created'] ),
					'fields'         => (array) ( $reader['changed_keys'] ?? [] ),
				];
		}

		return self::outcome( Webhook_Log::STATUS_SUCCESS, 200 )
			+ self::reader_columns( $stored['user_id'] )
			+ [
				'reader_created' => $stored['created'],
				'fields'         => $stored['changed_keys'],
			];
	}

	/**
	 * Fetch a reader's values from the integration that sent the request,
	 * and from no other, and store them.
	 *
	 * @param Integration    $integration The integration that received the request.
	 * @param Webhook_Result $result      The handler's result.
	 * @return array Webhook_Log::record() arguments describing the outcome.
	 */
	private static function carry_out_pull( Integration $integration, Webhook_Result $result ): array {
		if ( ! self::can_store( $integration ) ) {
			return self::outcome( Webhook_Log::STATUS_IGNORED, 200, 'pull_disabled' );
		}

		$user_id = Contact_Pull::resolve_reader( $result->get_reader() );
		if ( \is_wp_error( $user_id ) ) {
			return self::outcome( Webhook_Log::STATUS_IGNORED, 200, (string) $user_id->get_error_code() );
		}
		$reader = self::reader_columns( $user_id );

		// The pull reports success, not which values changed; the store step
		// announces those.
		$changed_keys = [];
		$note_changes = function ( $changed_user_id, $changed_integration, $keys ) use ( &$changed_keys, $user_id, $integration ) {
			if ( (int) $changed_user_id === $user_id && $changed_integration === $integration ) {
				$changed_keys = array_merge( $changed_keys, (array) $keys );
			}
		};
		add_action( 'newspack_integration_contact_data_changed', $note_changes, 10, 3 );
		try {
			$pulled = Contact_Pull::pull_single_integration( $user_id, $integration );
		} finally {
			remove_action( 'newspack_integration_contact_data_changed', $note_changes, 10 );
		}

		// On every outcome: a pull that failed on one field may have written
		// others first.
		$reader['fields'] = array_values( array_unique( $changed_keys ) );

		if ( true === $pulled ) {
			return self::outcome( Webhook_Log::STATUS_SUCCESS, 200 ) + $reader;
		}
		if ( Contact_Pull::is_contact_not_found( $pulled ) ) {
			return self::outcome( Webhook_Log::STATUS_IGNORED, 200, 'contact_not_found' ) + $reader;
		}

		$code    = \is_wp_error( $pulled ) ? (string) $pulled->get_error_code() : 'pull_failed';
		$message = \is_wp_error( $pulled ) ? self::pull_error_message( $pulled ) : '';
		if ( Contact_Pull::is_permanent_pull_error( $pulled ) ) {
			return self::outcome( Webhook_Log::STATUS_FAILED, 500, $code, $message ) + $reader;
		}

		// The platform could not be read just now. The request is taken: the
		// pull queue fetches the reader's values on a later run.
		Contact_Cron::enqueue_for_pull( $user_id );
		return self::outcome( Webhook_Log::STATUS_QUEUED, 200, $code, $message ) + $reader;
	}

	/**
	 * Stage the readers a batch names for the pull queue.
	 *
	 * Nothing is fetched or written here, whatever the size of the batch, and
	 * no reader is created. A batch over the limit is refused whole, so the
	 * platform can split it, rather than partly staged.
	 *
	 * @param Integration    $integration The integration that received the request.
	 * @param Webhook_Result $result      The handler's result.
	 * @return array Webhook_Log::record() arguments describing the outcome.
	 */
	private static function carry_out_queue_pull( Integration $integration, Webhook_Result $result ): array {
		// The queue pulls a staged reader from every integration that has
		// incoming sync on. With the sender's off, staging would only spend
		// requests on the other platforms, for data the sender did not report.
		if ( ! self::can_store( $integration ) ) {
			return self::outcome( Webhook_Log::STATUS_IGNORED, 200, 'pull_disabled' );
		}

		$readers = $result->get_readers();
		if ( empty( $readers ) ) {
			return self::outcome( Webhook_Log::STATUS_IGNORED, 200, 'no_readers' );
		}

		/**
		 * Filters the most readers one webhook request may stage for the pull queue.
		 *
		 * @param int $max_readers The limit. Default 500.
		 */
		$max_readers = max( 1, (int) apply_filters( 'newspack_integrations_webhook_max_queued_readers', self::MAX_QUEUED_READERS ) );
		if ( count( $readers ) > $max_readers ) {
			return self::outcome(
				Webhook_Log::STATUS_REJECTED,
				413,
				'too_many_readers',
				sprintf( 'The request names %1$d readers; the limit is %2$d.', count( $readers ), $max_readers )
			);
		}

		$user_ids = [];
		$unknown  = [];
		foreach ( $readers as $reader ) {
			$user_id = Contact_Pull::resolve_reader( $reader );
			if ( \is_wp_error( $user_id ) ) {
				// Counted once per distinct entry, like the readers found.
				$unknown[ is_scalar( $reader ) ? strtolower( trim( (string) $reader ) ) : wp_json_encode( $reader ) ] = true;
				continue;
			}
			$user_ids[ $user_id ] = true;
		}
		foreach ( array_keys( $user_ids ) as $user_id ) {
			Contact_Cron::enqueue_for_pull( $user_id );
		}

		return self::outcome( Webhook_Log::STATUS_QUEUED, 200 ) + [
			'readers_count'   => count( $user_ids ),
			'readers_unknown' => count( $unknown ),
		];
	}

	/**
	 * Whether data from this integration is being stored at all: incoming
	 * sync is on and at least one incoming field is enabled. The pull applies
	 * the same check.
	 *
	 * @param Integration $integration The integration.
	 * @return bool
	 */
	private static function can_store( Integration $integration ): bool {
		return $integration->is_pull_enabled() && ! empty( $integration->get_enabled_incoming_fields() );
	}

	/**
	 * Whether an error says the reference names no reader Newspack can use.
	 * That is the platform knowing a contact Newspack does not, which a retry
	 * will not change.
	 *
	 * @param \WP_Error $error The error.
	 * @return bool
	 */
	private static function is_unusable_reader( \WP_Error $error ): bool {
		return in_array( $error->get_error_code(), [ 'reader_not_found', 'invalid_email', 'not_a_reader' ], true );
	}

	/**
	 * The log columns naming one reader.
	 *
	 * The address is the account's, not the one the platform sent: an address
	 * that matched nobody is never kept.
	 *
	 * @param int $user_id The reader's user ID.
	 * @return array
	 */
	private static function reader_columns( int $user_id ): array {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		return [
			'user_id' => $user ? $user_id : 0,
			'email'   => $user ? $user->user_email : '',
		];
	}

	/**
	 * The log columns for an outcome.
	 *
	 * @param string $status      A Webhook_Log status.
	 * @param int    $http_status The status code to answer with.
	 * @param string $code        Optional. A code for the log and the response.
	 * @param string $message     Optional. A message for the log.
	 * @return array
	 */
	private static function outcome( string $status, int $http_status, string $code = '', string $message = '' ): array {
		return [
			'status'        => $status,
			'http_status'   => $http_status,
			'error_code'    => $code,
			'error_message' => self::without_addresses( $message ),
		];
	}

	/**
	 * Describe an exception for the log: its class and where it was thrown.
	 *
	 * The message is left out because it can quote the payload or a reader's
	 * stored values.
	 *
	 * @param \Throwable $e The exception.
	 * @return string
	 */
	private static function describe_throwable( \Throwable $e ): string {
		return sprintf( '%s thrown at %s:%d.', get_class( $e ), basename( $e->getFile() ), $e->getLine() );
	}

	/**
	 * The message to log for a failed pull.
	 *
	 * An integration's own error is logged as given. An exception caught
	 * during the pull is described like one thrown in a handler.
	 *
	 * @param \WP_Error $error The pull's error.
	 * @return string
	 */
	private static function pull_error_message( \WP_Error $error ): string {
		if ( 'pull_exception' !== $error->get_error_code() ) {
			return $error->get_error_message();
		}
		$data = $error->get_error_data();
		return is_array( $data ) && ( $data['exception'] ?? null ) instanceof \Throwable
			? self::describe_throwable( $data['exception'] )
			: 'An exception was thrown during the pull.';
	}

	/**
	 * Mask email addresses in a message before it is logged. Messages come
	 * from integrations and platforms, which like to name the contact.
	 *
	 * @param string $message A message.
	 * @return string
	 */
	private static function without_addresses( string $message ): string {
		// Also as they appear in a URL, where the @ is percent-encoded.
		return (string) preg_replace( '/[^\s@<>"\'(),:;=&?%]+(?:@|%40)[^\s@<>"\'(),:;=&?%]+\.[a-z0-9-]+/i', '[email]', $message );
	}

	/**
	 * Put the soft guard's warning on a request's row.
	 *
	 * The contract cannot stop a handler from writing readers itself, in a
	 * loop, which is what staging batches exists to avoid. The request is not
	 * blocked: the data is already written. The warning takes the row's code,
	 * and the code it replaces is kept in the message.
	 *
	 * @param array $row           The row about to be logged.
	 * @param int   $direct_stores How many times the handler called the store step.
	 * @return array
	 */
	private static function flag_direct_stores( array $row, int $direct_stores ): array {
		$message = sprintf(
			'The handler stored reader data itself %d times. A handler should return a Webhook_Result; for several readers, Webhook_Result::queue_pull().',
			$direct_stores
		);
		_doing_it_wrong( __CLASS__ . '::handle_request', esc_html( $message ), '6.60.0' );

		$previous = array_filter( [ $row['error_code'] ?? '', $row['error_message'] ?? '' ] );
		if ( $previous ) {
			$message .= ' Result: ' . implode( ': ', $previous );
		}
		$row['error_code']    = 'direct_store_in_handler';
		$row['error_message'] = $message;
		return $row;
	}
}
