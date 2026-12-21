<?php
/**
 * Test_Tag_Labels class.
 *
 * @package Newspack
 */

use Newspack\Private_Tags;
use Newspack\Tag_Labels;

require_once __DIR__ . '/tags/traits/trait-private-tags-test-helper.php';

/**
 * Class Test_Tag_Labels
 */
class Test_Tag_Labels extends WP_UnitTestCase {
	use Private_Tags_Test_Helper;

	/**
	 * Start each test from default Private Tags settings.
	 */
	public function set_up() {
		parent::set_up();
		$this->reset_private_tags_state();
	}

	/**
	 * Private Tags caches its settings in a static, which outlives each test.
	 */
	public function tear_down() {
		$this->reset_private_tags_state();
		parent::tear_down();
	}

	/**
	 * A single label in the shape the renderer consumes: a `flag` to print and a
	 * `link` to wrap it in.
	 *
	 * @return array One label.
	 */
	private function make_labels() {
		return [
			[
				'flag' => 'Breaking',
				'link' => 'https://example.com/tag/breaking/',
			],
		];
	}

	/**
	 * The outer wrapper must not carry `cat-links`.
	 *
	 * That class hands an element every `.cat-links a` rule a publisher has
	 * written for categories, and per-section color overrides are common enough
	 * that labels would follow a palette they are not meant to follow. Callers
	 * declare their own `.newspack-tag-labels` styling, so re-adding the class
	 * here would open that path on every caller at once.
	 */
	public function test_display_does_not_emit_cat_links() {
		ob_start();
		Tag_Labels::display( $this->make_labels(), true, 'div' );
		$html = ob_get_clean();

		self::assertStringContainsString( 'tag-labels', $html, 'Wrapper carries the tag-labels class.' );
		self::assertStringNotContainsString( 'cat-links', $html, 'Wrapper must not carry cat-links.' );
	}

	/**
	 * Labels carry the namespaced classes that the stylesheets select.
	 *
	 * WordPress gives every post a `tag-{slug}` class, so a tag named "Labels"
	 * or "Label" puts `tag-labels` or `tag-label` on the whole article. The
	 * `newspack-` names cannot collide, because a tag-derived class always
	 * starts with `tag-`. The legacy names stay on the markup so existing
	 * custom CSS keeps matching.
	 */
	public function test_labels_carry_namespaced_and_legacy_classes() {
		ob_start();
		Tag_Labels::display( $this->make_labels(), true, 'div' );
		$html = ob_get_clean();

		self::assertStringContainsString( 'class="newspack-tag-labels tag-labels"', $html, 'Wrapper carries the namespaced class and keeps the legacy one.' );
		self::assertStringContainsString( 'class="newspack-tag-label tag-label flag"', $html, 'Each label carries the namespaced class and keeps the legacy ones.' );
		self::assertSame( Tag_Labels::generate_html( $this->make_labels(), true, [ 'newspack-tag-labels', 'tag-labels' ], [ 'newspack-tag-label', 'tag-label', 'flag' ], 'span' ), Tag_Labels::generate_html( $this->make_labels() ), 'generate_html() defaults match what display() emits.' );
	}

	/**
	 * An explicit outer-class list is still honoured.
	 */
	public function test_generate_html_honours_explicit_outer_classes() {
		$html = Tag_Labels::generate_html( $this->make_labels(), true, [ 'custom-wrapper' ], [ 'tag-label' ], 'span' );

		self::assertStringContainsString( 'custom-wrapper', $html );
		self::assertStringNotContainsString( 'cat-links', $html );
	}

	/**
	 * A caller that asks for `cat-links` gets it, in the order given.
	 *
	 * The theme's `newspack_generate_tag_labels()` forwards its outer classes
	 * here with a `span` wrapper, and a child theme can pass `cat-links` through
	 * it. Dropping the class from the defaults must not strip it from callers who
	 * ask for it.
	 */
	public function test_generate_html_keeps_caller_supplied_cat_links() {
		$html = Tag_Labels::generate_html( $this->make_labels(), true, [ 'cat-links', 'tag-labels' ], [ 'tag-label', 'flag' ], 'span' );

		self::assertSame(
			'<span class="cat-links tag-labels"><a class="tag-label flag" href="https://example.com/tag/breaking/" rel="tag">Breaking</a></span><!-- .newspack-tag-labels -->',
			$html
		);
	}

	/**
	 * Inner classes reach every label, linked or not.
	 */
	public function test_generate_html_applies_inner_classes_to_each_label() {
		$labels = [
			[
				'flag' => 'Breaking',
				'link' => 'https://example.com/tag/breaking/',
			],
			[ 'flag' => 'Opinion' ],
		];

		$html = Tag_Labels::generate_html( $labels, true, [ 'tag-labels' ], [ 'custom-label', 'flag' ] );

		self::assertStringContainsString( '<a class="custom-label flag" href="https://example.com/tag/breaking/" rel="tag">Breaking</a>', $html );
		self::assertStringContainsString( '<span class="custom-label flag">Opinion</span>', $html );
		self::assertSame( 2, substr_count( $html, 'class="custom-label flag"' ) );
	}

	/**
	 * `div` is honoured as the outer element.
	 */
	public function test_generate_html_accepts_div_outer_element() {
		$html = Tag_Labels::generate_html( $this->make_labels(), true, [ 'tag-labels' ], [ 'tag-label', 'flag' ], 'div' );

		self::assertStringStartsWith( '<div class="tag-labels">', $html );
		self::assertStringEndsWith( '</div><!-- .newspack-tag-labels -->', $html );
	}

	/**
	 * Outer elements the renderer rejects.
	 *
	 * @return array Test cases.
	 */
	public function invalid_outer_element_provider() {
		return [
			'paragraph'           => [ 'p' ],
			'section'             => [ 'section' ],
			'script'              => [ 'script' ],
			'uppercase DIV'       => [ 'DIV' ],
			'empty string'        => [ '' ],
			'attribute injection' => [ 'div onclick="x"' ],
		];
	}

	/**
	 * Anything other than `span` or `div` falls back to `span`.
	 *
	 * @dataProvider invalid_outer_element_provider
	 *
	 * @param string $outer_element Rejected outer element.
	 */
	public function test_generate_html_falls_back_to_span_outer_element( $outer_element ) {
		$html = Tag_Labels::generate_html( $this->make_labels(), true, [ 'tag-labels' ], [ 'tag-label', 'flag' ], $outer_element );

		self::assertStringStartsWith( '<span class="tag-labels">', $html );
		self::assertStringEndsWith( '</span><!-- .newspack-tag-labels -->', $html );
	}

	/**
	 * A label with a link renders an anchor; one without renders a span.
	 *
	 * The flag-only label is the NPPM-3051 path: it used to raise an "undefined
	 * array key" warning before falling through to the span, and this suite
	 * converts warnings to exceptions, so the warning fails the test.
	 */
	public function test_generate_html_links_only_labels_that_have_a_link() {
		$labels = [
			[
				'flag' => 'Breaking',
				'link' => 'https://example.com/tag/breaking/',
			],
			[ 'flag' => 'Opinion' ],
		];

		$html = Tag_Labels::generate_html( $labels );

		self::assertSame(
			'<span class="newspack-tag-labels tag-labels"><a class="newspack-tag-label tag-label flag" href="https://example.com/tag/breaking/" rel="tag">Breaking</a><span class="newspack-tag-label tag-label flag">Opinion</span></span><!-- .newspack-tag-labels -->',
			$html
		);
	}

	/**
	 * With links turned off, a label that has a link still renders as a span.
	 */
	public function test_generate_html_without_links_renders_spans() {
		$html = Tag_Labels::generate_html( $this->make_labels(), false );

		self::assertStringContainsString( '<span class="newspack-tag-label tag-label flag">Breaking</span>', $html );
		self::assertStringNotContainsString( '<a ', $html );
	}

	/**
	 * Empty input returns an empty string, not a bare wrapper.
	 */
	public function test_generate_html_returns_empty_string_for_empty_input() {
		self::assertSame( '', Tag_Labels::generate_html( null ) );
		self::assertSame( '', Tag_Labels::generate_html( [] ) );
	}

	/**
	 * A list where no entry has a flag renders nothing, not an empty wrapper.
	 */
	public function test_generate_html_returns_empty_string_when_no_label_renders() {
		$labels = [
			[ 'link' => 'https://example.com/tag/breaking/' ],
			[],
		];

		self::assertSame( '', Tag_Labels::generate_html( $labels ) );
		self::assertSame( '', Tag_Labels::generate_html( $labels, false, [ 'cat-links', 'tag-labels' ], [ 'tag-label' ], 'div' ) );
	}

	/**
	 * A list where no entry has a flag prints nothing, including the space that
	 * follows a rendered wrapper.
	 */
	public function test_display_prints_nothing_when_no_label_renders() {
		ob_start();
		Tag_Labels::display( [ [ 'link' => 'https://example.com/tag/breaking/' ], [] ] );

		self::assertSame( '', ob_get_clean() );
	}

	/**
	 * Entries the renderer has no flag to print for.
	 *
	 * @return array Test cases.
	 */
	public function malformed_entry_provider() {
		return [
			'link without flag' => [ [ 'link' => 'https://example.com/tag/no-flag/' ] ],
			'empty array'       => [ [] ],
			'string'            => [ 'Opinion' ],
			'null'              => [ null ],
			'integer'           => [ 42 ],
		];
	}

	/**
	 * A malformed entry is skipped, and a valid label beside it still renders.
	 *
	 * @dataProvider malformed_entry_provider
	 *
	 * @param mixed $entry Malformed entry.
	 */
	public function test_generate_html_skips_malformed_entry( $entry ) {
		$labels = [ $entry, $this->make_labels()[0] ];

		self::assertSame(
			'<span class="newspack-tag-labels tag-labels"><a class="newspack-tag-label tag-label flag" href="https://example.com/tag/breaking/" rel="tag">Breaking</a></span><!-- .newspack-tag-labels -->',
			Tag_Labels::generate_html( $labels )
		);
	}

	/**
	 * An empty `link` counts as no link.
	 */
	public function test_generate_html_renders_label_with_empty_link_as_span() {
		$labels = [
			[
				'flag' => 'Empty link',
				'link' => '',
			],
			$this->make_labels()[0],
		];

		self::assertSame(
			'<span class="newspack-tag-labels tag-labels"><span class="newspack-tag-label tag-label flag">Empty link</span><a class="newspack-tag-label tag-label flag" href="https://example.com/tag/breaking/" rel="tag">Breaking</a></span><!-- .newspack-tag-labels -->',
			Tag_Labels::generate_html( $labels )
		);
	}

	/**
	 * Create a tag with "Display as label" turned on.
	 *
	 * @param string      $name       Tag name.
	 * @param bool        $is_private Whether to mark the tag private.
	 * @param string|null $label_text Label text to store, or null to store none.
	 *
	 * @return WP_Term The tag.
	 */
	private function make_label_tag( $name, $is_private, $label_text = null ) {
		$term_id = self::factory()->term->create(
			[
				'taxonomy' => 'post_tag',
				'name'     => $name,
			]
		);
		update_term_meta( $term_id, Tag_Labels::TAG_LABEL_META_KEY, true );
		if ( null !== $label_text ) {
			update_term_meta( $term_id, Tag_Labels::TAG_LABEL_FLAG_META_KEY, $label_text );
		}
		if ( $is_private ) {
			update_term_meta( $term_id, Private_Tags::META_KEY, 1 );
		}
		return get_term( $term_id, 'post_tag' );
	}

	/**
	 * Render the tag edit form fields for a tag.
	 *
	 * @param WP_Term $term Tag.
	 *
	 * @return string The fields' HTML.
	 */
	private function render_edit_fields( $term ) {
		ob_start();
		Tag_Labels::edit_term( $term );
		return ob_get_clean();
	}

	/**
	 * A public tag's label links to its archive.
	 */
	public function test_public_tag_label_links_to_archive() {
		$term = $this->make_label_tag( 'Public news', false );

		self::assertSame(
			[
				'flag' => 'Public news',
				'link' => get_term_link( $term->term_id ),
			],
			Tag_Labels::get_tag_label_for_term( $term )
		);
	}

	/**
	 * A private tag's archive returns 404, so its label must not link there.
	 */
	public function test_private_tag_label_with_text_has_no_link() {
		$term = $this->make_label_tag( 'breakingNews', true, 'BREAKING NEWS' );

		self::assertSame(
			[
				'flag' => 'BREAKING NEWS',
				'link' => '',
			],
			Tag_Labels::get_tag_label_for_term( $term )
		);
	}

	/**
	 * Label text an editor typed counts even when it repeats the tag's name.
	 */
	public function test_private_tag_label_text_matching_name_still_shows() {
		$term = $this->make_label_tag( 'Breaking', true, 'Breaking' );

		self::assertSame(
			[
				'flag' => 'Breaking',
				'link' => '',
			],
			Tag_Labels::get_tag_label_for_term( $term )
		);
	}

	/**
	 * Without label text the label would fall back to the private tag's own
	 * name, which private tags keep off the frontend.
	 */
	public function test_private_tag_without_label_text_shows_no_label() {
		$term = $this->make_label_tag( 'internal-desk-tag', true );

		self::assertNull( Tag_Labels::get_tag_label_for_term( $term ) );
	}

	/**
	 * With Private Tags turned off, the tag's archive works again, so its label
	 * behaves like any public tag's.
	 */
	public function test_private_tag_label_links_when_private_tags_disabled() {
		add_filter( 'newspack_private_tags_enabled', '__return_false' );
		$term = $this->make_label_tag( 'internal-desk-tag', true );

		self::assertSame(
			[
				'flag' => 'internal-desk-tag',
				'link' => get_term_link( $term->term_id ),
			],
			Tag_Labels::get_tag_label_for_term( $term )
		);
	}

	/**
	 * A site can keep private tag archives working. There the label has a
	 * working archive to link to, so it behaves like any public tag's.
	 */
	public function test_private_tag_label_links_when_archives_are_kept() {
		$this->set_private_tags_settings( [ 'all' => false ] );
		$term = $this->make_label_tag( 'internal-desk-tag', true );

		self::assertSame(
			[
				'flag' => 'internal-desk-tag',
				'link' => get_term_link( $term->term_id ),
			],
			Tag_Labels::get_tag_label_for_term( $term )
		);
	}

	/**
	 * The archive setting alone decides: with only it on, the archive is still
	 * hidden, so the label keeps the private-tag rule.
	 */
	public function test_private_tag_label_has_no_link_with_only_archives_setting_on() {
		$this->set_private_tags_settings(
			[
				'all'      => false,
				'archives' => true,
			]
		);
		$term = $this->make_label_tag( 'breakingNews', true, 'BREAKING NEWS' );

		self::assertSame(
			[
				'flag' => 'BREAKING NEWS',
				'link' => '',
			],
			Tag_Labels::get_tag_label_for_term( $term )
		);
	}

	/**
	 * End to end on a post: the private tag's label renders without a link,
	 * and a private tag without label text renders nothing.
	 */
	public function test_post_labels_render_private_tag_without_link() {
		$labeled   = $this->make_label_tag( 'breakingNews', true, 'BREAKING NEWS' );
		$unlabeled = $this->make_label_tag( 'internal-desk-tag', true );
		$post_id   = self::factory()->post->create();
		wp_set_post_terms( $post_id, [ $labeled->term_id, $unlabeled->term_id ], 'post_tag' );

		self::assertSame(
			'<span class="newspack-tag-labels tag-labels"><span class="newspack-tag-label tag-label flag">BREAKING NEWS</span></span><!-- .newspack-tag-labels -->',
			Tag_Labels::generate_html( Tag_Labels::get_labels_for_post( $post_id ) )
		);
	}

	/**
	 * The edit form shows stored label text even when it matches the tag's name.
	 * Showing it blank meant the next save deleted it, which now hides a private
	 * tag's label.
	 */
	public function test_edit_form_shows_label_text_matching_name() {
		$term = $this->make_label_tag( 'Breaking', true, 'Breaking' );

		self::assertStringContainsString( 'value="Breaking"', $this->render_edit_fields( $term ) );
	}

	/**
	 * The private-tag note on "Display as label" shows for a private tag and is
	 * present but hidden for a public one, so the form can reveal it when the
	 * "Private tag" box is ticked.
	 */
	public function test_edit_form_private_note_follows_private_status() {
		$private_html = $this->render_edit_fields( $this->make_label_tag( 'Private one', true, 'Label' ) );
		$public_html  = $this->render_edit_fields( $this->make_label_tag( 'Public one', false ) );

		self::assertMatchesRegularExpression( '/<span class="newspack-label-private-note">/', $private_html );
		self::assertMatchesRegularExpression( '/<span class="newspack-label-private-note" hidden>/', $public_html );
	}

	/**
	 * With Private Tags turned off there is no "Private tag" box, so no note.
	 */
	public function test_edit_form_omits_private_note_when_private_tags_disabled() {
		add_filter( 'newspack_private_tags_enabled', '__return_false' );

		self::assertStringNotContainsString(
			'newspack-label-private-note',
			$this->render_edit_fields( $this->make_label_tag( 'Private one', true, 'Label' ) )
		);
	}

	/**
	 * Where private tag archives stay public, labels don't change for private
	 * tags, so the note has nothing to explain.
	 */
	public function test_edit_form_omits_private_note_when_archives_are_kept() {
		$this->set_private_tags_settings( [ 'all' => false ] );

		self::assertStringNotContainsString(
			'newspack-label-private-note',
			$this->render_edit_fields( $this->make_label_tag( 'Private one', true, 'Label' ) )
		);
	}
}
