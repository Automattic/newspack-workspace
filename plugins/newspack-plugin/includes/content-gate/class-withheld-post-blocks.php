<?php
/**
 * Restrict blocks that print a listed post's stored content themselves.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Most listings print a post through 'the_content' or its excerpt, where
 * {@see Content_Gate} and {@see Content_Gate_Excerpt} withhold a restricted post.
 * The core blocks here read what is stored for the post and print that:
 *
 * - Latest Posts, set to show the full post.
 * - Footnotes, placed in a listing or a template.
 *
 * They follow the rule every listing follows: a restricted post shows its teaser
 * and nothing else, to every reader, with access or without.
 */
class Withheld_Post_Blocks {

	/**
	 * What core's Latest Posts prints in place of a body it may not show.
	 */
	const PASSWORD_NOTICE = 'This content is password protected.';

	/**
	 * Initialize hooks.
	 */
	public static function init(): void {
		// First, so that the wrapper sits directly around core's callback and no other
		// plugin's query can run inside it before the block's own.
		add_filter( 'register_block_type_args', [ __CLASS__, 'register_block_type_args' ], PHP_INT_MIN, 2 );
		add_filter( 'render_block_core/footnotes', [ __CLASS__, 'filter_footnotes' ], 10, 3 );
	}

	/**
	 * Wrap the Latest Posts render callback.
	 *
	 * @param array  $args       Block type arguments.
	 * @param string $block_type Block type name.
	 * @return array
	 */
	public static function register_block_type_args( $args, $block_type ) {
		if ( 'core/latest-posts' !== $block_type || ! is_callable( $args['render_callback'] ?? null ) ) {
			return $args;
		}
		$render                  = $args['render_callback'];
		$args['render_callback'] = static function ( $attributes, ...$rest ) use ( $render ) {
			$shows_full_post = ! empty( $attributes['displayPostContent'] ) && 'full_post' === ( $attributes['displayPostContentRadio'] ?? '' );
			if ( ! $shows_full_post ) {
				return $render( $attributes, ...$rest );
			}
			return self::render_full_posts( static fn() => $render( $attributes, ...$rest ) );
		};
		return $args;
	}

	/**
	 * Render Latest Posts with the teaser in place of each restricted post's body.
	 *
	 * Core offers no filter on the body, and where it reads it from depends on the
	 * WordPress version. Every version prints a notice instead of the body when the
	 * post needs a password. So a restricted post is reported as needing one, and
	 * the notice is swapped for the teaser. If core ever words the notice
	 * differently, the notice is what readers see.
	 *
	 * @param callable $render Renders the block.
	 * @return string
	 */
	private static function render_full_posts( callable $render ): string {
		$block_query = null;
		$teasers     = [];
		$placeholder = null;

		// The block's own query is the first to run. Later ones belong to the
		// bodies being rendered.
		$find_query = static function ( $query ) use ( &$block_query ) {
			$block_query ??= $query;
		};

		// Compares instances, not IDs: the same post can appear in a loop inside a
		// listed body, where the usual handling applies.
		$require_password = static function ( $required, $post ) use ( &$block_query, &$teasers, &$placeholder ) {
			if ( Content_Gate::is_checking_password() || ! in_array( $post, $block_query->posts ?? [], true ) ) {
				return $required;
			}
			$teaser = Content_Gate::get_teaser_outside_article( $post );
			if ( null === $teaser ) {
				return $required;
			}
			// Plain text, because WordPress before 7.1 sanitizes what it prints here.
			$placeholder             = 'newspack-withheld-' . wp_generate_uuid4();
			$teasers[ $placeholder ] = str_replace( ']]>', ']]&gt;', $teaser );
			return true;
		};

		$replace_notice = static function ( $translation, $text ) use ( &$placeholder ) {
			if ( null === $placeholder || self::PASSWORD_NOTICE !== $text ) {
				return $translation;
			}
			$translation = $placeholder;
			$placeholder = null;
			return $translation;
		};

		add_action( 'parse_query', $find_query, PHP_INT_MIN );
		add_filter( 'post_password_required', $require_password, PHP_INT_MAX, 2 );
		add_filter( 'gettext_default', $replace_notice, PHP_INT_MAX, 2 );
		try {
			return strtr( (string) $render(), $teasers );
		} finally {
			remove_action( 'parse_query', $find_query, PHP_INT_MIN );
			remove_filter( 'post_password_required', $require_password, PHP_INT_MAX );
			remove_filter( 'gettext_default', $replace_notice, PHP_INT_MAX );
		}
	}

	/**
	 * Leave out a restricted post's footnotes, unless the block is part of the post.
	 *
	 * The notes are stored beside the post, so the block prints them wherever it is
	 * placed, with or without the body they belong to.
	 *
	 * @param string    $content Rendered block.
	 * @param array     $parsed  Parsed block.
	 * @param \WP_Block $block   Block instance.
	 * @return string
	 */
	public static function filter_footnotes( $content, $parsed, $block ) {
		$post = '' === $content ? null : get_post( $block->context['postId'] ?? 0 );
		if (
			! $post
			|| Content_Gate::is_rendering_as_article( $post->ID )
			|| ! Content_Gate::is_withheld_in_listings( $post )
		) {
			return $content;
		}
		return '';
	}
}
Withheld_Post_Blocks::init();
