<?php
/**
 * Fail closed before core REST saves that could lose page or pattern markup.
 *
 * @package BotCreds Agent Access
 */

defined( 'ABSPATH' ) || exit;

/**
 * Blocks agent saves that would lose page or pattern markup.
 */
class Agent_Access_Save_Guard {
	/**
	 * Register the pre-insert filters.
	 */
	public static function init() {
		add_filter( 'rest_pre_insert_page', array( __CLASS__, 'check' ), PHP_INT_MAX, 2 );
		add_filter( 'rest_pre_insert_wp_block', array( __CLASS__, 'check' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Whether KSES would change the content.
	 *
	 * @param string $content Unslashed post content.
	 * @return bool
	 */
	private static function would_filter( $content ) {
		$slashed = wp_slash( $content );
		return wp_filter_post_kses( $slashed ) !== $slashed;
	}

	/**
	 * Refuse a save that would filter existing or submitted markup.
	 *
	 * @param object          $prepared Prepared post object.
	 * @param WP_REST_Request $request  REST request.
	 * @return object|WP_Error
	 */
	public static function check( $prepared, $request ) {
		if ( is_wp_error( $prepared ) || ! Agent_Access_Activity_Log::get_authenticated_botcreds_uuid() || current_user_can( 'unfiltered_html' ) ) {
			return $prepared;
		}

		$existing = ! empty( $prepared->ID ) ? get_post( $prepared->ID ) : null;
		// Refuse even title-only changes to these objects. Native update merges
		// the stored body, and a replacement body could hide omitted markup.
		if ( $existing && self::would_filter( $existing->post_content ) ) {
			return new WP_Error(
				'agent_existing_markup_at_risk',
				__( 'Save blocked: this page or pattern contains existing markup that WordPress would filter. No content was saved. Ask an editor to review the change.', 'botcreds-agent-access' ),
				array( 'status' => 409 )
			);
		}
		if ( isset( $prepared->post_content ) && self::would_filter( $prepared->post_content ) ) {
			return new WP_Error(
				'agent_submitted_markup_at_risk',
				__( 'Save blocked: WordPress would filter the submitted page or pattern markup. No content was saved.', 'botcreds-agent-access' ),
				array( 'status' => 409 )
			);
		}
		return $prepared;
	}
}
