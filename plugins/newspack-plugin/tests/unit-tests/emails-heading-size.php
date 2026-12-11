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
		update_post_meta( $post_id, Newspack_Newsletters::EMAIL_HTML_META, $html );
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
	 * An email saved after it was created is left alone.
	 */
	public function test_edited_email_is_unchanged() {
		$content = self::content( self::OLD_BLOCK, self::OLD_STYLE );
		$html    = self::html( self::OLD_STYLE, self::OLD_CSS );
		$id      = self::create_email( $content, $html, true );

		Emails::maybe_shrink_default_heading();

		$this->assertSame( $content, get_post( $id )->post_content );
		$this->assertSame( $html, get_post_meta( $id, Newspack_Newsletters::EMAIL_HTML_META, true ) );
	}

	/**
	 * An unedited email with a heading that is not the exact default is left alone.
	 */
	public function test_custom_heading_is_unchanged() {
		$custom_block = '"fontSize":"52px","fontStyle":"normal","fontWeight":"500"';
		$custom_style = 'style="font-size:52px;font-style:normal;font-weight:500"';
		$content      = self::content( $custom_block, $custom_style );
		$html         = self::html( $custom_style, self::OLD_CSS );
		$id           = self::create_email( $content, $html );

		Emails::maybe_shrink_default_heading();

		$this->assertSame( $content, get_post( $id )->post_content );
		$this->assertSame( $html, get_post_meta( $id, Newspack_Newsletters::EMAIL_HTML_META, true ) );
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
	}

	/**
	 * Once the flag is set, a later run changes nothing, and a forced run finds nothing left to change.
	 */
	public function test_second_run_is_a_no_op() {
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

		Emails::maybe_shrink_default_heading( true );
		$this->assertSame( $content, get_post( $id )->post_content );
		$this->assertSame( $html, get_post_meta( $id, Newspack_Newsletters::EMAIL_HTML_META, true ) );
	}
}
