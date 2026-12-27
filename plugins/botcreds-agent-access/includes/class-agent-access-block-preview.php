<?php
/**
 * Read-only block selection and synced-reference preview.
 *
 * @package BotCreds Agent Access
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read-only block map and pattern replacement preview routes.
 */
class Agent_Access_Block_Preview {
	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Register the preview routes.
	 */
	public static function register() {
		foreach ( array( 'block-map', 'replace-with-pattern/preview' ) as $operation ) {
			register_rest_route(
				'agent-access/v1',
				'/(?P<collection>pages|blocks)/(?P<id>[1-9][0-9]*)/' . $operation,
				array(
					'methods'             => 'GET',
					'permission_callback' => array( __CLASS__, 'permission' ),
					'callback'            => array( __CLASS__, 'run' ),
				) 
			);
		}
	}

	/**
	 * Build a REST error.
	 *
	 * @param string $code    Error code.
	 * @param int    $status  HTTP status.
	 * @param string $message Error message.
	 * @return WP_Error
	 */
	private static function error( $code, $status, $message ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * Check that the credential may preview edits to the object.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return true|WP_Error
	 */
	public static function permission( $request ) {
		$identity = Agent_Access_Connection::permissions();
		if ( is_wp_error( $identity ) ) {
			return $identity;
		}
		$url = $request->get_url_params();
		$id = (int) $url['id'];
		$type = 'pages' === $url['collection'] ? 'page' : 'wp_block';
		$user = get_current_user_id();
		$uuid = Agent_Access_Activity_Log::get_authenticated_botcreds_uuid();
		$scope = Agent_Access_Scope::get( $user, $uuid );
		$post = get_post( $id );
		if ( ! $post || $type !== $post->post_type || ! current_user_can( 'edit_post', $id ) ||
			Agent_Access_Approval_Queue::STATUS_APPROVED !== Agent_Access_Approval_Queue::get_status( $user, $uuid ) ||
			in_array( '__read_only__', $scope, true ) || Agent_Access_Yoast_SEO::has_scope( $scope ) ||
			( ! in_array( $type, $scope, true ) && ! in_array( '*', $scope, true ) ) ) {
			return self::error( 'agent_block_preview_forbidden', 403, __( 'This credential cannot preview edits to this object.', 'botcreds-agent-access' ) );
		}
		return true;
	}

	/**
	 * Return exact byte spans, rejecting ambiguous input.
	 *
	 * @param string $raw Raw post content.
	 * @return array|WP_Error
	 */
	public static function spans( $raw ) {
		if ( strlen( $raw ) > 1048576 ) {
			return self::error( 'agent_block_preview_size', 409, __( 'Content exceeds the preview size limit.', 'botcreds-agent-access' ) );
		}
		preg_match_all( '/<!--.*?-->/s', $raw, $comments, PREG_OFFSET_CAPTURE );
		$map = array();
		$stack = array();
		$children = array();
		foreach ( $comments[0] as list( $comment, $offset ) ) {
			if ( ! preg_match( '/^<!--\s+(\/?wp:)/', $comment ) ) {
				continue;
			}
			if ( ! preg_match( '~^<!--\s+(/?)wp:([a-z][a-z0-9_-]*(?:/[a-z][a-z0-9_-]*)?)(?:\s+(.*?))?\s*-->$~sD', $comment, $m ) ) {
				return self::boundary_error();
			}
			$name = false === strpos( $m[2], '/' ) ? 'core/' . $m[2] : $m[2];
			$tail = trim( $m[3] ?? '' );
			if ( '/' === $m[1] ) {
				$path = array_pop( $stack );
				if ( null === $path || '' !== $tail || $map[ $path ]['name'] !== $name ) {
					return self::boundary_error();
				}
				$map[ $path ]['end'] = $offset + strlen( $comment );
				continue;
			}
			$self_closing = '/' === substr( $tail, -1 );
			$attrs = $self_closing ? rtrim( substr( $tail, 0, -1 ) ) : $tail;
			$decoded = '' === $attrs ? array() : json_decode( $attrs, true );
			if ( ! is_array( $decoded ) || ( '' !== $attrs && '{' !== $attrs[0] ) || count( $stack ) >= 64 ) {
				return self::boundary_error();
			}
			$parent = $stack ? end( $stack ) . '.' : '';
			$path = $parent . ( $children[ $parent ] ?? 0 );
			$children[ $parent ] = ( $children[ $parent ] ?? 0 ) + 1;
			$map[ $path ] = array(
				'name'  => $name,
				'start' => $offset,
				'end'   => $offset + strlen( $comment ),
				'ref'   => 'core/block' === $name && is_int( $decoded['ref'] ?? null ) ? $decoded['ref'] : null,
				'attrs' => $decoded,
			);
			if ( ! $self_closing ) {
				$stack[] = $path;
			}
		}
		if ( $stack || ! $map ) {
			return self::boundary_error();
		}
		$core = array();
		self::flatten( parse_blocks( $raw ), '', $core );
		$actual = array_map(
			static function ( $block ) {
				return array( $block['name'], $block['attrs'] );
			},
			$map 
		);
		if ( $actual !== $core ) {
			return self::boundary_error();
		}
		return $map;
	}

	/**
	 * Flatten parsed blocks into a path-keyed list.
	 *
	 * @param array  $blocks Parsed blocks.
	 * @param string $parent Parent path prefix.
	 * @param array  $out    Collected blocks, by reference.
	 */
	private static function flatten( $blocks, $parent, &$out ) {
		$i = 0;
		foreach ( $blocks as $block ) {
			if ( null === $block['blockName'] ) {
				continue;
			}
			$path = $parent . $i;
			++$i;
			$out[ $path ] = array( $block['blockName'], $block['attrs'] ?? array() );
			self::flatten( $block['innerBlocks'], $path . '.', $out );
		}
	}

	/**
	 * Error for ambiguous block boundaries.
	 *
	 * @return WP_Error
	 */
	private static function boundary_error() {
		return self::error( 'agent_block_boundaries', 409, __( 'No unambiguous Gutenberg block boundaries were found.', 'botcreds-agent-access' ) );
	}

	/**
	 * Return the block map or a replacement preview.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function run( $request ) {
		$url = $request->get_url_params();
		$post = get_post( (int) $url['id'] );
		$raw = $post->post_content;
		$digest = hash( 'sha256', $raw );
		$map = self::spans( $raw );
		if ( is_wp_error( $map ) ) {
			return $map;
		}
		foreach ( $map as &$block ) {
			$block['sha256'] = hash( 'sha256', substr( $raw, $block['start'], $block['end'] - $block['start'] ) );
			$block['has_reference_settings'] = 'core/block' === $block['name'] && (bool) array_diff( array_keys( $block['attrs'] ), array( 'ref' ) );
			unset( $block['attrs'] );
		}
		unset( $block );
		$data = array(
			'id'            => $post->ID,
			'target_sha256' => $digest,
			'can_apply'     => false,
		);
		if ( substr( $request->get_route(), -10 ) === '/block-map' ) {
			foreach ( $map as $path => $block ) {
				$data['blocks'][] = array_merge( array( 'path' => (string) $path ), $block );
			}
		} else {
			$q = $request->get_query_params();
			$fields = array( 'path', 'target_sha256', 'block_sha256', 'source_id', 'source_sha256' );
			unset( $q['rest_route'] );
			if ( array_diff( array_keys( $q ), $fields ) || array_diff( $fields, array_keys( $q ) ) ||
				count( array_filter( $q, 'is_string' ) ) !== count( $q ) || ! preg_match( '/^[1-9][0-9]*$/D', $q['source_id'] ) ) {
				return self::error( 'agent_block_preview_args', 400, __( 'Supply path, source ID, and the three required digests.', 'botcreds-agent-access' ) );
			}
			$block = $map[ $q['path'] ] ?? null;
			if ( ! $block || $digest !== $q['target_sha256'] || $block['sha256'] !== $q['block_sha256'] ) {
				return self::error( 'agent_block_preview_stale', 409, __( 'The target or block does not match the supplied digest.', 'botcreds-agent-access' ) );
			}
			$source = get_post( (int) $q['source_id'] );
			if ( ! $source || 'wp_block' !== $source->post_type || 'publish' !== $source->post_status || '' !== $source->post_password ||
				'unsynced' === get_post_meta( $source->ID, 'wp_pattern_sync_status', true ) || ! current_user_can( 'read_post', $source->ID ) ) {
				return self::error( 'agent_block_source_unavailable', 409, __( 'The source must be a readable, published synced pattern without a password.', 'botcreds-agent-access' ) );
			}
			if ( hash( 'sha256', $source->post_content ) !== $q['source_sha256'] ) {
				return self::error( 'agent_block_preview_stale', 409, __( 'The source has changed.', 'botcreds-agent-access' ) );
			}
			// This milestone declines dependency graphs and overrides, rather than guessing.
			$source_map = self::spans( $source->post_content );
			if ( $source->ID === $post->ID || is_wp_error( $source_map ) || array_filter( array_column( $source_map, 'ref' ) ) || $block['has_reference_settings'] ) {
				return self::error( 'agent_block_preview_dependencies', 409, __( 'Nested source references, self-references, and instance settings require a later preview mode.', 'botcreds-agent-access' ) );
			}
			$prefix = substr( $raw, 0, $block['start'] );
			$suffix = substr( $raw, $block['end'] );
			$proposed = $prefix . sprintf( '<!-- wp:block {"ref":%d} /-->', $source->ID ) . $suffix;
			if ( is_wp_error( self::spans( $proposed ) ) ) {
				return self::boundary_error();
			}
			$data += array(
				'path'            => $q['path'],
				'source_id'       => $source->ID,
				'selected'        => $block,
				'proposed_sha256' => hash( 'sha256', $proposed ),
				'preserved_bytes' => strlen( $prefix ) + strlen( $suffix ),
				'usage'           => 'wp_block' === $post->post_type ? 'unknown' : 'local_occurrence',
				'apply_blocker'   => 'preview_only',
			);
		}
		$response = rest_ensure_response( $data );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}
