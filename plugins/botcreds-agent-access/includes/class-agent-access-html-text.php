<?php
/**
 * No-write HTML text selection and preview.
 *
 * @package BotCreds Agent Access
 */

defined( 'ABSPATH' ) || exit;

/**
 * Maps and previews text changes inside Custom HTML blocks.
 */
class Agent_Access_HTML_Text {
	const ROUTE = '/(?P<collection>pages|blocks)/(?P<id>[1-9][0-9]*)/html-text/';
	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
	}
	/**
	 * Register the map and preview routes.
	 */
	public static function register() {
		foreach ( array(
			'map'     => 'GET',
			'preview' => 'POST',
		) as $op => $method ) {
			register_rest_route(
				'agent-access/v1',
				self::ROUTE . $op,
				array(
					'methods'             => $method,
					'permission_callback' => array( 'Agent_Access_Block_Preview', 'permission' ),
					'callback'            => array( __CLASS__, 'run' ),
				) 
			);
		}
	}
	/**
	 * Abort with a reason unless the condition holds.
	 *
	 * @param mixed  $ok     Condition that must be truthy.
	 * @param string $reason Failure message.
	 * @throws RuntimeException When the condition is not met.
	 */
	private static function demand( $ok, $reason ) {
		if ( ! $ok ) {
			throw new RuntimeException( $reason ); }
	}
	/**
	 * SHA-256 of a string.
	 *
	 * @param string $raw Input.
	 * @return string
	 */
	private static function sha( $raw ) {
		return hash( 'sha256', $raw );
	}
	/**
	 * Handle a map or preview request.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function run( $request ) {
		if ( ! class_exists( 'WP_HTML_Processor' ) || ! method_exists( 'WP_HTML_Processor', 'set_modifiable_text' ) ||
			! is_callable( array( 'WP_HTML_Decoder', 'read_character_reference' ) ) ) {
			return new WP_Error( 'agent_html_text_unsupported', 'The required WordPress HTML parser is unavailable.', array( 'status' => 409 ) );
		}
		$post = get_post( (int) $request->get_url_params()['id'] );
		$raw = $post->post_content;
		$is_map = 'GET' === $request->get_method() || 'HEAD' === $request->get_method();
		$q = $request->get_query_params();
		unset( $q['rest_route'] );
		$args = $is_map ? $q : $request->get_json_params();
		if ( ! is_array( $args ) || ( ! $is_map && $q ) || ! is_string( $args['path'] ?? null ) ||
			! preg_match( '/^(?:0|[1-9][0-9]*)(?:\.(?:0|[1-9][0-9]*))*$/D', $args['path'] ) ||
			( $is_map && array_keys( $args ) !== array( 'path' ) ) ) {
			return new WP_Error( 'agent_html_text_args', 'Invalid text preview parameters.', array( 'status' => 400 ) );
		}
		try {
			$map = Agent_Access_Block_Preview::spans( $raw );
			$path = $args['path'];
			$span = is_array( $map ) ? ( $map[ $path ] ?? null ) : null;
			self::demand( $span && 'core/html' === $span['name'], 'Select a valid Custom HTML block.' );
			foreach ( $map as $key => $unused ) {
				self::demand( 0 !== strpos( (string) $key, $path . '.' ), 'Select a leaf Custom HTML block.' );
			}
			$block = substr( $raw, $span['start'], $span['end'] - $span['start'] );
			$result = array(
				'id'            => $post->ID,
				'path'          => $path,
				'target_sha256' => self::sha( $raw ),
				'block_sha256'  => self::sha( $block ),
				'can_apply'     => false,
				'apply_blocker' => 'preview_only',
			);
			if ( $is_map ) {
				list( $nodes ) = self::scan_text( $block );
				$result['nodes'] = array_values(
					array_map(
						static function ( $row ) {
							unset( $row['text'] );
							return $row;
						},
						$nodes 
					) 
				);
			} else {
				$candidate = self::preview( $raw, $args );
				$result['proposed_sha256'] = self::sha( $candidate );
				$result['byte_delta'] = strlen( $candidate ) - strlen( $raw );
			}
		} catch ( RuntimeException $e ) {
			return new WP_Error( 'agent_html_text_conflict', $e->getMessage(), array( 'status' => 409 ) );
		}
		$response = rest_ensure_response( $result );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
	/**
	 * List editable text nodes, optionally replacing one with a marker.
	 *
	 * @param string  $block  Block markup.
	 * @param ?int    $select Node to mark.
	 * @param ?string $marker Replacement marker.
	 * @return array
	 */
	private static function scan_text( string $block, ?int $select = null, ?string $marker = null ): array {
		$p = WP_HTML_Processor::create_fragment( $block );
		self::demand( $p !== null, 'Unsupported fragment.' );
		$rows = [];
		$denied = [];
		$ordinal = 0;
		while ( $p->next_token() ) {
			$crumbs = $p->get_breadcrumbs();
			$level = count( $crumbs );
			$type = $p->get_token_type();
			if ( $type === '#tag' && ! $p->is_tag_closer() ) {
				foreach ( array_keys( $denied ) as $d ) {
					if ( $d >= $level ) {
						unset( $denied[ $d ] ); }
				}
				$attrs = $p->get_attribute_names_with_prefix( '' ) ?? [];
				foreach ( $attrs as $attr ) {
					if ( preg_match( '/^(?:on|data-wp-|hidden$|inert$|contenteditable$)/i', $attr ) ||
					( $attr === 'aria-hidden' && strtolower( (string) $p->get_attribute( $attr ) ) === 'true' ) ) {
						$denied[ $level ] = true;
					}
				}
				continue;
			}
			if ( $type !== '#text' ) {
				continue; }
			$text = $p->get_modifiable_text();
			if ( trim( $text ) === '' ) {
				continue; }
			$i = $ordinal++;
			$context = array_slice( $crumbs, 0, -1 );
			if ( $p->get_namespace() !== 'html' ||
			array_intersect(
				$context, 
				[
					'SCRIPT',
					'STYLE',
					'TITLE',
					'TEXTAREA',
					'IFRAME',
					'NOSCRIPT',
					'NOEMBED',
					'NOFRAMES',
					'XMP',
					'PLAINTEXT',
					'TEMPLATE',

					'SVG',

					'MATH',

					'OBJECT',

					'EMBED',

					'CANVAS',

					'SELECT',

					'OPTION',

					'CODE',

					'PRE',

					'SAMP',

					'KBD',
				]
			) ||
			array_filter( $context, fn( $name )=>strpos( $name, '-' ) !== false ) ||
			array_filter( array_keys( $denied ), fn( $d )=>$d < $level ) ||
			preg_match( '/\[|\]|\{\{|\}\}/u', $text ) ) {
				continue; }
			$rows[ $i ] = [
				'node'        => $i,
				'context'     => implode( '/', $context ),
				'text_sha256' => self::sha( $text ),
				'text'        => $text,
			];
			if ( $i === $select && $marker !== null ) {
				self::demand( $p->set_modifiable_text( $marker ), 'Could not locate text span.' );
			}
		}
		self::demand( $p->get_last_error() === null && ! $p->paused_at_incomplete_token(), 'Incomplete or unsupported HTML.' );
		return [ $rows, $p->get_updated_html() ];
	}

	/**
	 * Map the two decoded boundaries to source bytes. Never split a character
	 * reference even if it expands into more than one Unicode code point.
	 *
	 * @param string $raw     Encoded source text.
	 * @param string $decoded Decoded text.
	 * @param int    $lo      Start offset in the decoded text.
	 * @param int    $hi      End offset in the decoded text.
	 * @return array
	 */
	private static function encoded_range( string $raw, string $decoded, int $lo, int $hi ): array {
		$n = strlen( $raw );
		$plain = '';
		$start = null;
		$end   = null;
		for ( $i = 0; ; ) {
			$at = strlen( $plain );
			if ( $at === $lo ) {
				$start = $i; }
			if ( $at === $hi ) {
				$end = $i; }
			if ( $i >= $n ) {
				break; }
			if ( $raw[ $i ] === '&' ) {
				$size = 0;
				$entity = WP_HTML_Decoder::read_character_reference( 'data', $raw, $i, $size );
				if ( $entity !== null ) {
					self::demand( $size > 0, 'Unknown character reference.' );
					$i += $size;
					$plain .= $entity;
					continue;
				}
			}
			if ( $raw[ $i ] === "\r" ) {
				$i += ( $raw[ $i + 1 ] ?? '' ) === "\n" ? 2 : 1;
				$plain .= "\n";
				continue;
			}
			$plain .= $raw[ $i++ ];
		}
		self::demand( $decoded === $plain && $start !== null && $end !== null, 'Ambiguous character boundary.' );
		return [ $start, $end ];
	}
	/**
	 * Build the proposed content without writing it.
	 *
	 * @param string $raw  Raw post content.
	 * @param array  $args Request arguments.
	 * @return string
	 */
	private static function preview( string $raw, array $args ): string {
		$required = [ 'path', 'node', 'target_sha256', 'block_sha256', 'text_sha256', 'find', 'replace' ];
		self::demand( ! array_diff( array_keys( $args ), $required ) && ! array_diff( $required, array_keys( $args ) ), 'Unexpected or missing field.' );
		$path = $args['path'];
		$node = $args['node'];
		self::demand( is_string( $path ) && is_int( $node ) && $node >= 0, 'Invalid selector.' );
		self::demand( self::sha( $raw ) === $args['target_sha256'], 'Stale target.' );
		$map = Agent_Access_Block_Preview::spans( $raw );
		self::demand( is_array( $map ), 'Unsupported block boundaries.' );
		$span = $map[ $path ] ?? null;
		self::demand( $span && $span['name'] === 'core/html', 'Select a Custom HTML block.' );
		$block = substr( $raw, $span['start'], $span['end'] - $span['start'] );
		self::demand( self::sha( $block ) === $args['block_sha256'], 'Stale block.' );
		foreach ( $map as $key => $_ ) {
			self::demand( 0 !== strpos( (string) $key, $path . '.' ), 'Not a leaf HTML block.' ); }
		$marker = 'TextLocation' . bin2hex( random_bytes( 18 ) );
		self::demand( ! strpos( $block, $marker ) !== false, 'Marker collision.' );
		[$rows, $marked] = self::scan_text( $block, $node, $marker );
		self::demand( isset( $rows[ $node ] ) && substr_count( $marked, $marker ) === 1, 'Missing or protected text node.' );
		$text = $rows[ $node ]['text'];
		self::demand( self::sha( $text ) === $args['text_sha256'], 'Stale text node.' );
		$find = $args['find'];
		$replace = $args['replace'];
		self::demand( is_string( $find ) && $find !== '' && is_string( $replace ) && $replace !== $find && strlen( $replace ) <= 4096, 'Invalid text change.' );
		self::demand( preg_match( '//u', $replace ) && ! preg_match( '/[\x00-\x08\x0B-\x0D\x0E-\x1F\x7F]/', $replace ), 'Invalid text encoding or control.' );
		$at = strpos( $text, $find );
		self::demand( $at !== false && strpos( $text, $find, $at + 1 ) === false, 'Find must match once within this node.' );
		$desired = substr_replace( $text, $replace, $at, strlen( $find ) );
		self::demand( trim( $desired ) !== '' && ! preg_match( '/\[|\]|\{\{|\}\}/u', $desired ), 'Empty text or dynamic syntax.' );
		[$prefix, $suffix] = explode( $marker, $marked, 2 );
		self::demand( substr( $block, 0, strlen( $prefix ) ) === $prefix && ( '' === $suffix || substr( $block, -strlen( $suffix ) ) === $suffix ) && strlen( $block ) > strlen( $prefix ) + strlen( $suffix ), 'Unexpected lexical change.' );
		$old = substr( $block, strlen( $prefix ), strlen( $block ) - strlen( $prefix ) - strlen( $suffix ) );
		[$lo, $hi] = self::encoded_range( $old, $text, $at, $at + strlen( $find ) );
		$first = $span['start'] + strlen( $prefix ) + $lo;
		$insert = htmlspecialchars( $replace, ENT_QUOTES | ENT_HTML5, 'UTF-8', true );
		$candidate = substr_replace( $raw, $insert, $first, $hi - $lo );
		$again = Agent_Access_Block_Preview::spans( $candidate );
		self::demand( is_array( $again ) && array_keys( $again ) === array_keys( $map ), 'Gutenberg structure changed.' );
		foreach ( $map as $key => $item ) {
			self::demand( $item['name'] === $again[ $key ]['name'] && $item['attrs'] === $again[ $key ]['attrs'], 'Gutenberg structure changed.' ); }
		$slot = $again[ $path ];
		$new_block = substr( $candidate, $slot['start'], $slot['end'] - $slot['start'] );
		[$actual] = self::scan_text( $new_block );
		$rows[ $node ]['text'] = $desired;
		$rows[ $node ]['text_sha256'] = self::sha( $desired );
		self::demand( $actual === $rows, 'Unexpected decoded content or HTML context.' );
		return $candidate;
	}
}
