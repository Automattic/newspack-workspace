<?php
/**
 * REST API for a reader's own saved stories.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Lets the signed-in reader list, save and remove their stories. There is no way
 * to name another reader: every route acts on the current user.
 */
final class Saved_Stories_API {
	/**
	 * Route base.
	 */
	const ROUTE = '/saved-stories';

	/**
	 * The most stories one request can list.
	 */
	const MAX_PER_PAGE = 100;

	/**
	 * Initialize hooks.
	 *
	 * @codeCoverageIgnore
	 */
	public static function init(): void {
		\add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
	}

	/**
	 * Register the routes. They follow the feature rather than the publisher's
	 * button, so a reader can still tidy their list once the button is off.
	 */
	public static function register_routes(): void {
		if ( ! Saved_Stories::is_available() ) {
			return;
		}
		\register_rest_route(
			NEWSPACK_API_NAMESPACE,
			self::ROUTE,
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'get_stories' ],
				'permission_callback' => 'is_user_logged_in',
				'args'                => [
					'order'    => [
						'type'    => 'string',
						'enum'    => [ Saved_Stories::ORDER_NEWEST, Saved_Stories::ORDER_OLDEST, Saved_Stories::ORDER_TITLE ],
						'default' => Saved_Stories::ORDER_NEWEST,
					],
					'offset'   => [
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					],
					'per_page' => [
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => self::MAX_PER_PAGE,
						'default' => Saved_Stories::PER_PAGE,
					],
				],
			]
		);
		$id_arg = [
			'type'     => 'integer',
			'minimum'  => 1,
			'required' => true,
		];
		\register_rest_route(
			NEWSPACK_API_NAMESPACE,
			self::ROUTE . '/(?P<id>\d+)',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ __CLASS__, 'get_story' ],
					'permission_callback' => 'is_user_logged_in',
					'args'                => [ 'id' => $id_arg ],
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ __CLASS__, 'save_story' ],
					'permission_callback' => [ Reader_Data::class, 'permission_callback' ],
					'args'                => [
						'id'        => $id_arg,
						'saved_at'  => [
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						],
						'tried_ago' => [
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						],
					],
				],
				[
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => [ __CLASS__, 'remove_story' ],
					'permission_callback' => [ Reader_Data::class, 'permission_callback' ],
					'args'                => [ 'id' => $id_arg ],
				],
			]
		);
	}

	/**
	 * List the reader's stories. Each carries its row for the My Account page, so
	 * the row's markup lives in one template.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function get_stories( \WP_REST_Request $request ): \WP_REST_Response {
		$result = Saved_Stories::get_stories( \get_current_user_id(), $request['order'], (int) $request['offset'], (int) $request['per_page'], My_Account_Saved_Stories::get_story_parts() );
		foreach ( $result['stories'] as $index => $story ) {
			$result['stories'][ $index ]['html'] = My_Account_Saved_Stories::get_row_html( $story );
		}
		return new \WP_REST_Response( $result );
	}

	/**
	 * Whether the reader saved a story, for a page the browser kept from before they
	 * signed in.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function get_story( \WP_REST_Request $request ): \WP_REST_Response {
		$saved_at = Saved_Stories::get_saved( \get_current_user_id() )[ (int) $request['id'] ] ?? 0;
		return self::get_state_response( (int) $request['id'], $saved_at > 0, $saved_at );
	}

	/**
	 * Save a story. A story being put back sends when it was first saved, as
	 * 'saved_at', to return to its place in the list.
	 *
	 * The response's 'created' says whether the save added the story, so the page offers
	 * Undo only then. Signing in can reload the page before a save is answered. The page
	 * then sends it again with 'tried_ago', the seconds since the first time, and a story
	 * added since then counts as added by this save.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function save_story( \WP_REST_Request $request ) {
		$post_id      = (int) $request['id'];
		$tried_ago    = (int) $request['tried_ago'];
		$saved_before = Saved_Stories::get_saved( \get_current_user_id() )[ $post_id ] ?? 0;
		$saved_at     = Saved_Stories::save( \get_current_user_id(), $post_id, (int) $request['saved_at'] );
		if ( \is_wp_error( $saved_at ) ) {
			return $saved_at;
		}
		$response = self::get_state_response( $post_id, true, $saved_at );
		$created  = ! $saved_before || ( $tried_ago && $saved_before >= time() - $tried_ago );
		$response->set_data( $response->get_data() + [ 'created' => $created ] );
		return $response;
	}

	/**
	 * Remove a story.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function remove_story( \WP_REST_Request $request ): \WP_REST_Response {
		return self::get_state_response( (int) $request['id'], false, Saved_Stories::remove( \get_current_user_id(), (int) $request['id'] ) );
	}

	/**
	 * The response to a save or a removal.
	 *
	 * @param int  $post_id  Post ID.
	 * @param bool $saved    Whether the story is saved now.
	 * @param int  $saved_at When it was saved, or had been before the removal.
	 * @return \WP_REST_Response
	 */
	private static function get_state_response( int $post_id, bool $saved, int $saved_at ): \WP_REST_Response {
		return new \WP_REST_Response(
			[
				'id'       => $post_id,
				'saved'    => $saved,
				'saved_at' => $saved_at,
			]
		);
	}
}
Saved_Stories_API::init();
