<?php
/**
 * Tests the one-off that shrinks the default heading in unedited emails.
 *
 * @package Newspack\Tests
 */

use Newspack\Emails;

/**
 * Tests the email heading size upgrade.
 */
class Newspack_Test_Emails_Heading_Size extends WP_UnitTestCase {
	const OLD_STYLE = 'style="font-size:46px;font-style:normal;font-weight:500"';
	const NEW_STYLE = 'style="font-size:30px;font-style:normal;font-weight:500;letter-spacing:-0.01em;line-height:1.2"';
	const OLD_BLOCK = '"fontSize":"46px","fontStyle":"normal","fontWeight":"500"';
	const NEW_BLOCK = '"fontSize":"30px","fontStyle":"normal","fontWeight":"500","letterSpacing":"-0.01em","lineHeight":"1.2"';
	const OLD_CSS   = "h2 {\n\t\t\t\t\tfont-size: 1.95em;\n\t\t\t\t\tline-height: 1.36;\n\t\t\t\t}";
	const NEW_CSS   = "h2 {\n\t\t\t\t\tfont-size: 1.875em;\n\t\t\t\t\tline-height: 1.2;\n\t\t\t\t\tletter-spacing: -0.01em;\n\t\t\t\t}";

	/**
	 * Reset the one-off flag.
	 */
	public function set_up() {
		parent::set_up();
		delete_option( 'newspack_email_heading_size_migrated' );
	}

	/**
	 * Build the block content of an email with the given heading attributes.
	 *
	 * @param string $block Block comment typography attributes.
	 * @param string $style Inline style attribute of the h2.
	 * @return string
	 */
	private static function content( $block, $style ) {
		return '<!-- wp:heading {"style":{"typography":{' . $block . '}}} --><h2 class="wp-block-heading" ' . $style . '>Title</h2><!-- /wp:heading --><!-- wp:paragraph --><p>Body font-size:46px</p><!-- /wp:paragraph -->';
	}

	/**
	 * Build the stored rendered HTML of an email.
	 *
	 * @param string $style Inline style attribute of the h2.
	 * @param string $css   The h2 CSS rule.
	 * @return string
	 */
	private static function html( $style, $css ) {
		return '<style>' . $css . '</style><div><h2 class="wp-block-heading" ' . $style . '>Title</h2></div>';
	}

	/**
	 * Create an email post.
	 *
	 * @param string $content  Post content.
	 * @param string $html     Stored rendered HTML.
	 * @param bool   $modified Whether the post was saved after it was created.
	 * @return int
	 */
	private static function create_email( $content, $html, $modified = false ) {
		global $wpdb;
		$post_id = wp_insert_post(
			[
				'post_type'    => Emails::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => 'Email',
				'post_content' => $content,
			]
		);
		update_post_meta( $post_id, Newspack_Newsletters::EMAIL_HTML_META, wp_slash( $html ) );
		$date = '2026-01-01 10:00:00';
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->posts,
			[
				'post_date'         => $date,
				'post_date_gmt'     => $date,
				'post_modified'     => $modified ? '2026-02-01 10:00:00' : $date,
				'post_modified_gmt' => $modified ? '2026-02-01 10:00:00' : $date,
			],
			[ 'ID' => $post_id ]
		);
		clean_post_cache( $post_id );
		return $post_id;
	}

	/**
	 * An unedited email with the default heading is updated, and its modified date is kept.
	 */
	public function test_unedited_default_heading_is_updated() {
		$id = self::create_email(
			self::content( self::OLD_BLOCK, self::OLD_STYLE ),
			self::html( self::OLD_STYLE, self::OLD_CSS )
		);

		Emails::maybe_shrink_default_heading();

		$post = get_post( $id );
		$this->assertSame( self::content( self::NEW_BLOCK, self::NEW_STYLE ), $post->post_content );
		$this->assertSame( self::html( self::NEW_STYLE, self::NEW_CSS ), get_post_meta( $id, Newspack_Newsletters::EMAIL_HTML_META, true ) );
		$this->assertSame( $post->post_date_gmt, $post->post_modified_gmt, 'The email must still read as unedited.' );
		$this->assertSame( 'v1', get_option( 'newspack_email_heading_size_migrated' ) );
	}

	/**
	 * An email saved after it was created is updated too, and its modified date is kept.
	 */
	public function test_edited_email_with_the_default_heading_is_updated() {
		$id = self::create_email(
			self::content( self::OLD_BLOCK, self::OLD_STYLE ),
			self::html( self::OLD_STYLE, self::OLD_CSS ),
			true
		);

		Emails::maybe_shrink_default_heading();

		$post = get_post( $id );
		$this->assertSame( self::content( self::NEW_BLOCK, self::NEW_STYLE ), $post->post_content );
		$this->assertSame( self::html( self::NEW_STYLE, self::NEW_CSS ), get_post_meta( $id, Newspack_Newsletters::EMAIL_HTML_META, true ) );
		$this->assertSame( '2026-02-01 10:00:00', $post->post_modified_gmt );
	}

	/**
	 * An email whose heading the publisher customised is left alone, edited or not.
	 */
	public function test_customised_heading_is_unchanged() {
		$custom_block = '"fontSize":"52px","fontStyle":"normal","fontWeight":"500"';
		$custom_style = 'style="font-size:52px;font-style:normal;font-weight:500"';
		$content      = self::content( $custom_block, $custom_style );
		$html         = self::html( $custom_style, self::OLD_CSS );
		$ids          = [ self::create_email( $content, $html, true ), self::create_email( $content, $html ) ];

		Emails::maybe_shrink_default_heading();

		foreach ( $ids as $id ) {
			$this->assertSame( $content, get_post( $id )->post_content );
			$this->assertSame( $html, get_post_meta( $id, Newspack_Newsletters::EMAIL_HTML_META, true ) );
		}
	}

	/**
	 * A heading that matches the default in only one of its two places is left alone.
	 */
	public function test_partial_match_is_unchanged() {
		$content = self::content( self::OLD_BLOCK, 'style="font-size:46px;font-style:normal;font-weight:500;color:#c00"' );
		$html    = self::html( self::OLD_STYLE, self::OLD_CSS );
		$id      = self::create_email( $content, $html );

		Emails::maybe_shrink_default_heading();

		$this->assertSame( $content, get_post( $id )->post_content );
		$this->assertSame( $html, get_post_meta( $id, Newspack_Newsletters::EMAIL_HTML_META, true ) );

		$content = self::content( '"fontSize":"46px","fontStyle":"normal","fontWeight":"700"', self::OLD_STYLE );
		$id      = self::create_email( $content, $html );
		delete_option( 'newspack_email_heading_size_migrated' );

		Emails::maybe_shrink_default_heading();

		$this->assertSame( $content, get_post( $id )->post_content );
	}

	/**
	 * The flag stops a later run, and a run with the flag cleared finds nothing left to change.
	 */
	public function test_flag_stops_later_runs_and_rerun_is_a_no_op() {
		$id = self::create_email(
			self::content( self::OLD_BLOCK, self::OLD_STYLE ),
			self::html( self::OLD_STYLE, self::OLD_CSS )
		);

		Emails::maybe_shrink_default_heading();
		$content = get_post( $id )->post_content;
		$html    = get_post_meta( $id, Newspack_Newsletters::EMAIL_HTML_META, true );

		$later = self::create_email(
			self::content( self::OLD_BLOCK, self::OLD_STYLE ),
			self::html( self::OLD_STYLE, self::OLD_CSS )
		);
		Emails::maybe_shrink_default_heading();
		$this->assertStringContainsString( self::OLD_STYLE, get_post( $later )->post_content, 'The flag stops a second run.' );

		delete_option( 'newspack_email_heading_size_migrated' );
		Emails::maybe_shrink_default_heading();
		$this->assertSame( $content, get_post( $id )->post_content );
		$this->assertSame( $html, get_post_meta( $id, Newspack_Newsletters::EMAIL_HTML_META, true ) );
	}

	/**
	 * No meta hook fires, so ESP providers do not sync, and a backslash in the stored HTML survives.
	 */
	public function test_no_meta_hooks_fire_and_html_round_trips() {
		$calls = 0;
		$count = function () use ( &$calls ) {
			++$calls;
		};
		add_action( 'updated_post_meta', $count );
		add_action( 'added_post_meta', $count );
		add_action( 'save_post', $count );

		$html = self::html( self::OLD_STYLE, self::OLD_CSS ) . '<p style="background:url(a\\b)">C:\\path \' quote</p>';
		$id   = self::create_email( self::content( self::OLD_BLOCK, self::OLD_STYLE ), $html );
		$calls = 0;

		Emails::maybe_shrink_default_heading();

		$this->assertSame( 0, $calls, 'The upgrade must not fire post or meta hooks.' );
		$expected = str_replace( [ self::OLD_STYLE, self::OLD_CSS ], [ self::NEW_STYLE, self::NEW_CSS ], $html );
		$this->assertSame( $expected, get_post_meta( $id, Newspack_Newsletters::EMAIL_HTML_META, true ) );
		$this->assertStringContainsString( 'a\\b', get_post_meta( $id, Newspack_Newsletters::EMAIL_HTML_META, true ) );
	}

	/**
	 * A failed write leaves the flag unset and the content matching, so the next run retries both writes.
	 *
	 * @dataProvider failing_table_provider
	 *
	 * @param string $table Which table's UPDATE fails: posts or postmeta.
	 */
	public function test_failed_write_leaves_the_flag_unset_and_is_retried( $table ) {
		global $wpdb;
		$old_content = self::content( self::OLD_BLOCK, self::OLD_STYLE );
		$old_html    = self::html( self::OLD_STYLE, self::OLD_CSS );
		$id          = self::create_email( $old_content, $old_html );
		$target      = 'posts' === $table ? $wpdb->posts : $wpdb->postmeta;
		$break       = function ( $query ) use ( $target ) {
			return 0 === strpos( $query, 'UPDATE `' . $target . '`' ) ? 'UPDATE `newspack_no_such_table` SET `a` = 1' : $query;
		};
		$suppress    = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );

		Emails::maybe_shrink_default_heading();

		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );
		$this->assertSame( '', get_option( 'newspack_email_heading_size_migrated', '' ) );
		if ( 'postmeta' === $table ) {
			$this->assertSame( $old_content, get_post( $id )->post_content, 'A failed meta write must leave the content matching.' );
			$this->assertSame( $old_html, get_post_meta( $id, Newspack_Newsletters::EMAIL_HTML_META, true ) );
		}

		Emails::maybe_shrink_default_heading();
		$this->assertSame( self::content( self::NEW_BLOCK, self::NEW_STYLE ), get_post( $id )->post_content );
		$this->assertSame( self::html( self::NEW_STYLE, self::NEW_CSS ), get_post_meta( $id, Newspack_Newsletters::EMAIL_HTML_META, true ) );
		$this->assertSame( 'v1', get_option( 'newspack_email_heading_size_migrated' ) );
	}

	/**
	 * Tables whose UPDATE is made to fail.
	 *
	 * @return array
	 */
	public function failing_table_provider() {
		return [
			'posts'    => [ 'posts' ],
			'postmeta' => [ 'postmeta' ],
		];
	}

	/**
	 * A heading whose typography extends the default is left byte-for-byte alone, next to a default one that is updated.
	 */
	public function test_extended_typography_is_unchanged_beside_a_default_heading() {
		$extended_block = '"fontSize":"46px","fontStyle":"normal","fontWeight":"500","lineHeight":"1.1"';
		$extended_style = 'style="font-size:46px;font-style:normal;font-weight:500;line-height:1.1"';
		$extended       = '<!-- wp:heading {"style":{"typography":{' . $extended_block . '}}} --><h2 class="wp-block-heading" ' . $extended_style . '>Other</h2><!-- /wp:heading -->';
		$id             = self::create_email(
			self::content( self::OLD_BLOCK, self::OLD_STYLE ) . $extended,
			self::html( self::OLD_STYLE, self::OLD_CSS )
		);

		Emails::maybe_shrink_default_heading();

		$this->assertSame( self::content( self::NEW_BLOCK, self::NEW_STYLE ) . $extended, get_post( $id )->post_content );
	}

	/**
	 * Sending an email runs the upgrade, and admin_init is hooked to it.
	 */
	public function test_upgrade_is_wired_to_send_and_admin_init() {
		$this->assertNotFalse( has_action( 'admin_init', [ Emails::class, 'maybe_shrink_default_heading' ] ) );

		$id = self::create_email(
			self::content( self::OLD_BLOCK, self::OLD_STYLE ),
			self::html( self::OLD_STYLE, self::OLD_CSS )
		);

		update_option( 'newspack_email_templates_migrated', 'v1' );
		Emails::send_email( 'no-such-email-type', 'reader@yourgroovydomain.com' );

		$this->assertSame( self::content( self::NEW_BLOCK, self::NEW_STYLE ), get_post( $id )->post_content );
	}
}
