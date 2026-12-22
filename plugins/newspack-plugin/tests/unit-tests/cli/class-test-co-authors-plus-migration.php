<?php // phpcs:disable Squiz.Commenting, Generic.Files.OneObjectStructurePerFile
/**
 * Tests the Co-Authors Plus guest author migration command.
 *
 * @package Newspack\Tests
 */

require_once __DIR__ . '/../../mocks/wp-cli-mocks.php';
require_once dirname( __DIR__, 3 ) . '/includes/cli/class-co-authors-plus.php';

if ( ! class_exists( 'CoAuthors_Guest_Authors' ) ) {
	/**
	 * Stand-in for CAP's guest author API. The command only needs the class to exist
	 * and to hand back guest author objects.
	 */
	class CoAuthors_Guest_Authors {
		public function get_guest_author_by( $key, $value ) {
			$post       = get_post( $value );
			$user_login = get_post_meta( $post->ID, 'cap-user_login', true );
			return (object) [
				'ID'             => $post->ID,
				'user_login'     => $user_login,
				'user_nicename'  => sanitize_title( $user_login ),
				'linked_account' => get_post_meta( $post->ID, 'cap-linked_account', true ),
				'type'           => 'guest-author',
			];
		}

		public function delete_guest_author_cache( $guest_author ) {}

		/*
		 * Copies what Co-Authors Plus 4.2.2 does to author terms: when the linked user has a
		 * separate term, the guest author's term is deleted and its posts move to the user's.
		 */
		public function delete( $id, $reassign_to = false ) {
			global $coauthors_plus;
			if ( $reassign_to ) {
				$guest_term = $coauthors_plus->get_author_term( $this->get_guest_author_by( 'ID', $id ) );
				$user_term  = $coauthors_plus->get_author_term( get_user_by( 'login', $reassign_to ) );
				if ( $guest_term && $user_term && $guest_term->term_id !== $user_term->term_id ) {
					wp_delete_term(
						$guest_term->term_id,
						'author',
						[
							'default'       => $user_term->term_id,
							'force_default' => true,
						]
					);
				}
			}
			wp_delete_post( $id, true );
			return true;
		}
	}
}

/**
 * Tests the guest author migration command.
 *
 * @group cli
 */
class Newspack_Test_Co_Authors_Plus_Migration extends WP_UnitTestCase {

	private $previous_coauthors_plus;

	public function set_up() {
		parent::set_up();
		WP_CLI::reset();
		register_post_type( 'guest-author' );
		register_taxonomy( 'author', [ 'post', 'guest-author' ] );
		$this->previous_coauthors_plus = $GLOBALS['coauthors_plus'] ?? null;

		/*
		 * Copies the term lookup of Co-Authors Plus 4.2.2, including the check that
		 * reads user_login when the term slug is exactly the nicename passed in.
		 */
		$GLOBALS['coauthors_plus'] = new class() {
			public $guest_authors;

			public function __construct() {
				$this->guest_authors = new CoAuthors_Guest_Authors();
			}

			public function get_author_term( $coauthor ) {
				$term = get_term_by( 'slug', 'cap-' . $coauthor->user_nicename, 'author' );
				if ( ! $term ) {
					$term = get_term_by( 'slug', $coauthor->user_nicename, 'author' );
				}
				if (
					$term
					&& $term->slug === $coauthor->user_nicename
					&& str_starts_with( $term->slug, 'cap-' )
					&& $term->name !== ( $coauthor->user_login ?? null )
				) {
					return false;
				}
				return $term;
			}
		};
	}

	public function tear_down() {
		wp_defer_term_counting( false );
		$GLOBALS['coauthors_plus'] = $this->previous_coauthors_plus;
		unregister_taxonomy( 'author' );
		unregister_post_type( 'guest-author' );
		parent::tear_down();
	}

	private function create_guest_author( $login, $meta = [] ) {
		$guest_author_id = self::factory()->post->create(
			[
				'post_type' => 'guest-author',
				'post_name' => 'cap-' . $login,
			]
		);
		$meta = array_merge(
			[
				'user_login'   => $login,
				'display_name' => 'Guest ' . $login,
			],
			$meta
		);
		foreach ( $meta as $key => $value ) {
			update_post_meta( $guest_author_id, 'cap-' . $key, wp_slash( $value ) );
		}
		return $guest_author_id;
	}

	private function migrate( $assoc_args = [] ) {
		( new Newspack\CLI\Co_Authors_Plus() )->migrate_guest_authors( [], $assoc_args );
	}

	/**
	 * A linked user without an author term takes over the guest author's term.
	 */
	public function test_live_run_migrates_linked_guest_author() {
		$user_id = self::factory()->user->create(
			[
				'user_login' => 'linked123',
				'role'       => 'administrator',
			]
		);
		$term_id         = wp_insert_term( 'jane-doe', 'author', [ 'slug' => 'cap-jane-doe' ] )['term_id'];
		$guest_author_id = $this->create_guest_author( 'jane-doe', [ 'linked_account' => 'linked123' ] );

		$this->migrate( [ 'live' => true ] );

		$user = get_userdata( $user_id );
		$this->assertSame( 'jane-doe', $user->user_nicename );
		$this->assertNull( get_post( $guest_author_id ) );
		$this->assertNotNull( get_term( $term_id, 'author' ) );
		$this->assertContains( 'administrator', $user->roles );
		$this->assertContains( 'contributor_no_edit', $user->roles );
	}

	public function test_dry_run_leaves_linked_user_unchanged() {
		$user_id = self::factory()->user->create(
			[
				'user_login' => 'linked123',
				'role'       => 'administrator',
			]
		);
		wp_insert_term( 'jane-doe', 'author', [ 'slug' => 'cap-jane-doe' ] );
		$guest_author_id = $this->create_guest_author( 'jane-doe', [ 'linked_account' => 'linked123' ] );

		$this->migrate();

		$user = get_userdata( $user_id );
		$this->assertSame( [ 'administrator' ], array_values( $user->roles ) );
		$this->assertSame( 'linked123', $user->user_nicename );
		$this->assertNotNull( get_post( $guest_author_id ) );
		$this->assertStringContainsString( 'Would add the Non-Editing Contributor role', implode( "\n", WP_CLI::$logs ) );
		$this->assertSame( [], get_user_meta( $user_id, '_np_cap_guest_author_migration_data', false ) );
	}

	public function linked_user_terms() {
		return [
			'linked user without an author term' => [ false ],
			'linked user with an author term'    => [ true ],
		];
	}

	/**
	 * The guest author is deleted during the run, so anything not copied is lost.
	 *
	 * @dataProvider linked_user_terms
	 */
	public function test_live_run_copies_the_guest_profile_to_the_linked_user( $has_own_term ) {
		$user_id = self::factory()->user->create( [ 'user_login' => 'linked123' ] );
		if ( $has_own_term ) {
			wp_insert_term( 'linked123', 'author', [ 'slug' => 'cap-linked123' ] );
		}
		wp_insert_term( 'jane-doe', 'author', [ 'slug' => 'cap-jane-doe' ] );
		$profile = [
			'first_name'         => 'Jane',
			'last_name'          => 'Doe',
			'description'        => 'Guest bio',
			'newspack_job_title' => 'Guest title',
		];
		$this->create_guest_author( 'jane-doe', array_merge( [ 'linked_account' => 'linked123' ], $profile ) );

		$this->migrate( [ 'live' => true ] );

		foreach ( $profile as $key => $value ) {
			$this->assertSame( $value, get_user_meta( $user_id, $key, true ), $key );
		}
	}

	/**
	 * The guest author is deleted, so a website left on it would be lost.
	 *
	 * @dataProvider linked_user_terms
	 */
	public function test_live_run_copies_the_guest_website_to_the_linked_user( $has_own_term ) {
		$user_id = self::factory()->user->create(
			[
				'user_login' => 'linked123',
				'user_url'   => 'https://old.example/',
			]
		);
		if ( $has_own_term ) {
			wp_insert_term( 'linked123', 'author', [ 'slug' => 'cap-linked123' ] );
		}
		wp_insert_term( 'jane-doe', 'author', [ 'slug' => 'cap-jane-doe' ] );
		$this->create_guest_author(
			'jane-doe',
			[
				'linked_account' => 'linked123',
				'website'        => 'https://guest.example/',
			]
		);

		$this->migrate( [ 'live' => true ] );

		$this->assertSame( 'https://guest.example/', get_userdata( $user_id )->user_url );
		$backup = get_user_meta( $user_id, '_np_cap_guest_author_migration_data', true );
		$this->assertSame( 'https://old.example/', $backup['user_url'] );
	}

	/**
	 * WordPress escapes the website before checking its length, so a website that grows past 100 characters
	 * would make the whole user update fail, nicename included, after the guest author is gone.
	 */
	public function test_live_run_skips_a_guest_website_wordpress_would_refuse() {
		$user_id = self::factory()->user->create(
			[
				'user_login' => 'linked123',
				'user_url'   => 'https://old.example/',
			]
		);
		wp_insert_term( 'jane-doe', 'author', [ 'slug' => 'cap-jane-doe' ] );
		$website = str_pad( 'https://example.org/profile?id=1&ref=', 97, 'x' );
		$this->create_guest_author(
			'jane-doe',
			[
				'linked_account' => 'linked123',
				'website'        => $website,
			]
		);

		$this->migrate( [ 'live' => true ] );

		$user = get_userdata( $user_id );
		$this->assertSame( 'jane-doe', $user->user_nicename );
		$this->assertSame( 'https://old.example/', $user->user_url );
		$this->assertStringContainsString( 'Not copying the guest author website ' . $website, implode( "\n", WP_CLI::$warnings ) );
	}

	public function test_live_run_keeps_the_linked_user_website_when_the_guest_website_is_not_a_url() {
		$user_id = self::factory()->user->create(
			[
				'user_login' => 'linked123',
				'user_url'   => 'https://old.example/',
			]
		);
		wp_insert_term( 'jane-doe', 'author', [ 'slug' => 'cap-jane-doe' ] );
		$this->create_guest_author(
			'jane-doe',
			[
				'linked_account' => 'linked123',
				'website'        => 'Twitter: @jane',
			]
		);

		$this->migrate( [ 'live' => true ] );

		$this->assertSame( 'https://old.example/', get_userdata( $user_id )->user_url );
	}

	public function test_live_run_keeps_the_linked_user_website_when_the_guest_has_none() {
		$user_id = self::factory()->user->create(
			[
				'user_login' => 'linked123',
				'user_url'   => 'https://old.example/',
			]
		);
		wp_insert_term( 'jane-doe', 'author', [ 'slug' => 'cap-jane-doe' ] );
		$this->create_guest_author( 'jane-doe', [ 'linked_account' => 'linked123' ] );

		$this->migrate( [ 'live' => true ] );

		$this->assertSame( 'https://old.example/', get_userdata( $user_id )->user_url );
	}

	/**
	 * Co-Authors Plus caches each post's author terms with no expiry, so a renamed term
	 * would keep showing the old slug on the posts that use it.
	 *
	 * @dataProvider linked_user_terms
	 */
	public function test_live_run_clears_cached_author_terms_of_the_posts_it_moves( $has_own_term ) {
		self::factory()->user->create( [ 'user_login' => 'linked123' ] );
		$term_id = wp_insert_term( 'linked123', 'author', [ 'slug' => 'cap-linked123' ] )['term_id'];
		if ( ! $has_own_term ) {
			wp_delete_term( $term_id, 'author' );
			$term_id = wp_insert_term( 'jane-doe', 'author', [ 'slug' => 'cap-jane-doe' ] )['term_id'];
		} else {
			wp_insert_term( 'jane-doe', 'author', [ 'slug' => 'cap-jane-doe' ] );
		}
		$post_id = self::factory()->post->create();
		wp_set_object_terms( $post_id, [ (int) $term_id ], 'author' );
		$other_post_id = self::factory()->post->create();
		wp_cache_set( 'coauthors_post_' . $post_id, [ 'stale' ], 'co-authors-plus' );
		wp_cache_set( 'coauthors_post_' . $other_post_id, [ 'untouched' ], 'co-authors-plus' );
		wp_cache_set( 'author-term-linked123', 'stale', 'co-authors-plus' );
		$this->create_guest_author( 'jane-doe', [ 'linked_account' => 'linked123' ] );

		$this->migrate( [ 'live' => true ] );

		$this->assertFalse( wp_cache_get( 'coauthors_post_' . $post_id, 'co-authors-plus' ) );
		$this->assertFalse( wp_cache_get( 'author-term-linked123', 'co-authors-plus' ) );
		$this->assertSame( [ 'untouched' ], wp_cache_get( 'coauthors_post_' . $other_post_id, 'co-authors-plus' ) );
	}

	/**
	 * Co-Authors Plus lists authors by reading each term's name as a login.
	 *
	 * @dataProvider linked_user_terms
	 */
	public function test_live_run_names_the_author_term_after_the_user_login( $has_own_term ) {
		self::factory()->user->create( [ 'user_login' => 'linked123' ] );
		if ( $has_own_term ) {
			wp_insert_term( 'linked123', 'author', [ 'slug' => 'cap-linked123' ] );
		}
		wp_insert_term( 'jane-doe', 'author', [ 'slug' => 'cap-jane-doe' ] );
		$this->create_guest_author( 'jane-doe', [ 'linked_account' => 'linked123' ] );

		$this->migrate( [ 'live' => true ] );

		$term = get_term_by( 'slug', 'cap-jane-doe', 'author' );
		$this->assertSame( 'linked123', $term->name );
	}

	/**
	 * A guest author linked to a user is often never given posts of its own, so it has no
	 * term. Its posts sit on the user's term and there is nothing to reassign.
	 *
	 * @dataProvider linked_user_terms
	 */
	public function test_live_run_migrates_a_linked_guest_author_that_has_no_term( $has_own_term ) {
		$user_id = self::factory()->user->create( [ 'user_login' => 'linked123' ] );
		$post_id = self::factory()->post->create();
		if ( $has_own_term ) {
			$term_id = wp_insert_term( 'old-name', 'author', [ 'slug' => 'cap-linked123' ] )['term_id'];
			wp_set_object_terms( $post_id, [ (int) $term_id ], 'author' );
			wp_cache_set( 'coauthors_post_' . $post_id, [ 'stale' ], 'co-authors-plus' );
		}
		$guest_author_id = $this->create_guest_author(
			'jane-doe',
			[
				'linked_account' => 'linked123',
				'first_name'     => 'Jane',
				'description'    => 'Guest bio',
			]
		);

		$this->migrate( [ 'live' => true ] );

		$user = get_userdata( $user_id );
		$this->assertNull( get_post( $guest_author_id ) );
		$this->assertStringNotContainsString( 'Skipping', implode( "\n", WP_CLI::$warnings ) );
		$this->assertContains( 'contributor_no_edit', $user->roles );
		$this->assertSame( 'Jane', get_user_meta( $user_id, 'first_name', true ) );
		$this->assertSame( 'Guest bio', get_user_meta( $user_id, 'description', true ) );
		// The user's term is found by their nicename, so it must not move.
		$this->assertSame( 'linked123', $user->user_nicename );
		$this->assertFalse( get_term_by( 'slug', 'cap-jane-doe', 'author' ) );
		if ( $has_own_term ) {
			$term = get_term_by( 'slug', 'cap-linked123', 'author' );
			$this->assertSame( 'linked123', $term->name );
			$this->assertSame( [ $post_id ], array_map( 'intval', get_objects_in_term( $term->term_id, 'author' ) ) );
			$this->assertFalse( wp_cache_get( 'coauthors_post_' . $post_id, 'co-authors-plus' ) );
		} else {
			$this->assertFalse( get_term_by( 'slug', 'cap-linked123', 'author' ) );
		}
	}

	public function test_dry_run_leaves_a_linked_guest_author_without_a_term_alone() {
		$user_id = self::factory()->user->create( [ 'user_login' => 'linked123' ] );
		wp_insert_term( 'old-name', 'author', [ 'slug' => 'cap-linked123' ] );
		$guest_author_id = $this->create_guest_author( 'jane-doe', [ 'linked_account' => 'linked123' ] );

		$this->migrate();

		$this->assertNotNull( get_post( $guest_author_id ) );
		$this->assertSame( 'old-name', get_term_by( 'slug', 'cap-linked123', 'author' )->name );
		$this->assertNotContains( 'contributor_no_edit', get_userdata( $user_id )->roles );
		$this->assertStringContainsString( 'has no author term', implode( "\n", WP_CLI::$logs ) );
	}

	/**
	 * Co-Authors Plus reads the term at "cap-ri" as another author's prefixed term, not the term of a
	 * guest author whose own nicename is "cap-ri", so it never returns it. Deleting the guest author
	 * would strand that term's posts, and a draft keeps the stored count at zero.
	 */
	public function test_linked_guest_author_whose_term_is_not_returned_is_left_alone() {
		self::factory()->user->create( [ 'user_login' => 'linked123' ] );
		$term_id         = wp_insert_term( 'someone-else', 'author', [ 'slug' => 'cap-ri' ] )['term_id'];
		$post_id         = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		$guest_author_id = $this->create_guest_author( 'cap-ri', [ 'linked_account' => 'linked123' ] );
		wp_set_object_terms( $post_id, [ (int) $term_id ], 'author' );

		$this->migrate( [ 'live' => true ] );

		$this->assertNotNull( get_post( $guest_author_id ) );
		$this->assertStringContainsString( 'Skipping guest author', implode( "\n", WP_CLI::$warnings ) );
	}

	/**
	 * The term at the guest author's "cap-" slug can be the linked user's own term. Co-Authors Plus
	 * returns it for the user but not for the guest author, whose nicename it reads as a prefixed
	 * slug. The posts already sit on the user's term, so nothing needs reassigning.
	 */
	public function test_live_run_migrates_a_linked_guest_author_whose_unreturned_term_is_the_users_own() {
		$user_id = self::factory()->user->create( [ 'user_login' => 'linked123' ] );
		$term_id = wp_insert_term( 'linked123', 'author', [ 'slug' => 'cap-linked123' ] )['term_id'];
		$post_id = self::factory()->post->create();
		wp_set_object_terms( $post_id, [ (int) $term_id ], 'author' );
		$guest_author_id = $this->create_guest_author( 'cap-linked123', [ 'linked_account' => 'linked123' ] );

		$this->migrate( [ 'live' => true ] );

		$this->assertNull( get_post( $guest_author_id ) );
		$this->assertStringNotContainsString( 'Skipping', implode( "\n", WP_CLI::$warnings ) );
		$this->assertContains( 'contributor_no_edit', get_userdata( $user_id )->roles );
		$term = get_term_by( 'slug', 'cap-linked123', 'author' );
		$this->assertSame( (int) $term_id, $term->term_id );
		$this->assertSame( [ $post_id ], array_map( 'intval', get_objects_in_term( $term->term_id, 'author' ) ) );
	}

	public function test_dry_run_leaves_author_terms_alone() {
		self::factory()->user->create( [ 'user_login' => 'linked123' ] );
		wp_insert_term( 'jane-doe', 'author', [ 'slug' => 'cap-jane-doe' ] );
		$this->create_guest_author( 'jane-doe', [ 'linked_account' => 'linked123' ] );

		$this->migrate();

		$this->assertSame( 'jane-doe', get_term_by( 'slug', 'cap-jane-doe', 'author' )->name );
	}

	public function test_verbose_linked_dry_run_does_not_read_as_a_change() {
		self::factory()->user->create( [ 'user_login' => 'linked123' ] );
		wp_insert_term( 'jane-doe', 'author', [ 'slug' => 'cap-jane-doe' ] );
		$this->create_guest_author( 'jane-doe', [ 'linked_account' => 'linked123' ] );

		$this->migrate( [ 'verbose' => true ] );

		$logs = implode( "\n", WP_CLI::$logs );
		$this->assertStringContainsString( 'Would update display_name to Guest jane-doe.', $logs );
		$this->assertStringContainsString( 'Would update user_nicename to jane-doe.', $logs );
	}

	/**
	 * With Newspack Manager active, Co-Authors Plus 4.2.2 looks each term up right after
	 * WordPress counts it, and crashes if the term has been deleted.
	 */
	public function test_live_run_never_counts_a_deleted_author_term() {
		global $wpdb;

		self::factory()->user->create( [ 'user_login' => 'linked123' ] );
		$user_term_id  = wp_insert_term( 'linked123', 'author', [ 'slug' => 'cap-linked123' ] )['term_id'];
		$guest_term_id = wp_insert_term( 'jane-doe', 'author', [ 'slug' => 'cap-jane-doe' ] )['term_id'];
		wp_set_object_terms( self::factory()->post->create(), [ $user_term_id ], 'author' );
		wp_set_object_terms( self::factory()->post->create(), [ $guest_term_id ], 'author' );
		$this->create_guest_author( 'jane-doe', [ 'linked_account' => 'linked123' ] );

		$counted_after_deletion = [];
		add_action(
			'edited_term_taxonomy',
			function ( $tt_id, $taxonomy ) use ( $wpdb, &$counted_after_deletion ) {
				if ( 'author' === $taxonomy && ! $wpdb->get_var( $wpdb->prepare( "SELECT term_id FROM $wpdb->term_taxonomy WHERE term_taxonomy_id = %d", $tt_id ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$counted_after_deletion[] = $tt_id;
				}
			},
			10,
			2
		);

		$this->migrate( [ 'live' => true ] );

		$this->assertNull( get_term( $guest_term_id, 'author' ), 'The guest author term should have been merged away.' );
		$this->assertSame( [], $counted_after_deletion );
		$this->assertSame( 2, get_term( $user_term_id, 'author' )->count );
	}

	public function unusable_slugs() {
		return [
			'held by another user, live run' => [ 'jane-doe', true, [ 'live' => true ] ],
			'held by another user, dry run'  => [ 'jane-doe', true, [] ],
			'over 50 characters, live run'   => [ str_repeat( 'long-', 11 ), false, [ 'live' => true ] ],
			'over 50 characters, dry run'    => [ str_repeat( 'long-', 11 ), false, [] ],
			// Slugs as Co-Authors Plus stores them for non-Latin logins.
			'non-Latin, live run'            => [ sanitize_title( 'анна' ), false, [ 'live' => true ] ],
			'partly non-Latin, live run'     => [ sanitize_title( 'anna-п' ), false, [ 'live' => true ] ],
			'partly non-Latin, dry run'      => [ sanitize_title( 'anna-п' ), false, [] ],
		];
	}

	/**
	 * Migrating any of these would move the guest author's posts to another byline, or to none.
	 *
	 * @dataProvider unusable_slugs
	 */
	public function test_linked_guest_author_with_an_unusable_slug_is_left_alone( $slug, $held_by_another_user, $args ) {
		$slug    = rtrim( $slug, '-' );
		$user_id = self::factory()->user->create(
			[
				'user_login' => 'linked123',
				'role'       => 'administrator',
			]
		);
		if ( $held_by_another_user ) {
			self::factory()->user->create( [ 'user_nicename' => $slug ] );
		}
		$term_id         = wp_insert_term( rawurldecode( $slug ), 'author', [ 'slug' => 'cap-' . $slug ] )['term_id'];
		$guest_author_id = $this->create_guest_author( $slug, [ 'linked_account' => 'linked123' ] );

		$this->migrate( $args );

		$user = get_userdata( $user_id );
		$this->assertNotNull( get_post( $guest_author_id ) );
		$this->assertSame( 'cap-' . $slug, get_term( $term_id, 'author' )->slug );
		$this->assertSame( 'linked123', $user->user_nicename );
		$this->assertSame( [ 'administrator' ], array_values( $user->roles ) );
		$this->assertStringContainsString( sprintf( 'Skipping guest author %d', $guest_author_id ), implode( "\n", WP_CLI::$warnings ) );
		$this->assertNotContains( 'Simple Local Avatars plugin not active.', WP_CLI::$warnings );
	}

	public function test_live_run_reports_a_failed_update_of_a_linked_user() {
		self::factory()->user->create( [ 'user_login' => 'linked123' ] );
		wp_insert_term( 'jane-doe', 'author', [ 'slug' => 'cap-jane-doe' ] );
		$this->create_guest_author(
			'jane-doe',
			[
				'linked_account' => 'linked123',
				'website'        => 'https://guest.example/',
			]
		);
		// An empty result from this filter makes WordPress refuse the user write.
		add_filter( 'wp_pre_insert_user_data', '__return_empty_array' );

		$this->migrate( [ 'live' => true ] );

		$warnings = implode( "\n", WP_CLI::$warnings );
		$this->assertStringContainsString( 'Could not update user', $warnings );
		$this->assertStringContainsString( 'nicename jane-doe', $warnings );
		$this->assertStringContainsString( 'display name Guest jane-doe', $warnings );
		$this->assertStringContainsString( 'website https://guest.example/', $warnings );
	}

	public function test_live_run_backs_up_the_linked_user_name_and_nicename() {
		$user_id = self::factory()->user->create(
			[
				'user_login'   => 'linked123',
				'display_name' => 'Original Name',
			]
		);
		wp_insert_term( 'jane-doe', 'author', [ 'slug' => 'cap-jane-doe' ] );
		$this->create_guest_author( 'jane-doe', [ 'linked_account' => 'linked123' ] );

		$this->migrate( [ 'live' => true ] );

		$backup = get_user_meta( $user_id, '_np_cap_guest_author_migration_data', true );
		$this->assertSame( 'Original Name', $backup['display_name'] );
		$this->assertSame( 'linked123', $backup['user_nicename'] );
	}

	public function test_live_run_keeps_the_linked_user_name_when_the_guest_name_is_blank() {
		$user_id = self::factory()->user->create(
			[
				'user_login'   => 'linked123',
				'display_name' => 'Original Name',
			]
		);
		wp_insert_term( 'jane-doe', 'author', [ 'slug' => 'cap-jane-doe' ] );
		$this->create_guest_author(
			'jane-doe',
			[
				'linked_account' => 'linked123',
				'display_name'   => ' ',
			]
		);

		$this->migrate( [ 'live' => true ] );

		$this->assertSame( 'Original Name', get_userdata( $user_id )->display_name );
	}

	public function test_live_run_keeps_backslashes_for_a_linked_user() {
		$user_id = self::factory()->user->create( [ 'user_login' => 'linked123' ] );
		update_user_meta( $user_id, 'newspack_job_title', wp_slash( 'Old A\\B' ) );
		wp_insert_term( 'jane-doe', 'author', [ 'slug' => 'cap-jane-doe' ] );
		$this->create_guest_author(
			'jane-doe',
			[
				'linked_account'     => 'linked123',
				'display_name'       => 'Jane C\\D',
				'newspack_job_title' => 'New E\\F',
			]
		);

		$this->migrate( [ 'live' => true ] );

		$this->assertSame( 'Jane C\\D', get_userdata( $user_id )->display_name );
		$this->assertSame( 'New E\\F', get_user_meta( $user_id, 'newspack_job_title', true ) );
		$this->assertSame( 'Old A\\B', get_user_meta( $user_id, '_np_original_newspack_job_title', true ) );
		$this->assertSame( 'Old A\\B', get_user_meta( $user_id, '_np_cap_guest_author_migration_data', true )['newspack_job_title'] );
	}

	public function test_dry_run_stores_no_backup_for_an_existing_user() {
		$user_id = self::factory()->user->create( [ 'user_nicename' => 'jane-doe' ] );
		$this->create_guest_author( 'jane-doe' );

		$this->migrate();

		$this->assertSame( [], get_user_meta( $user_id, '_np_cap_guest_author_migration_data', false ) );
	}

	public function test_updating_existing_user_keeps_values_the_guest_author_lacks() {
		$user_id = self::factory()->user->create(
			[
				'user_nicename' => 'jane-doe',
				'user_url'      => 'https://existing.example/',
			]
		);
		update_user_meta( $user_id, 'newspack_job_title', 'Existing title' );
		$this->create_guest_author( 'jane-doe', [ 'newspack_job_title' => '' ] );

		$this->migrate( [ 'live' => true ] );

		$this->assertSame( 'https://existing.example/', get_userdata( $user_id )->user_url );
		$this->assertSame( 'Existing title', get_user_meta( $user_id, 'newspack_job_title', true ) );
	}

	public function test_updating_existing_user_backs_up_values_it_replaces() {
		$user_id = self::factory()->user->create(
			[
				'user_nicename' => 'jane-doe',
				'user_url'      => 'https://existing.example/',
			]
		);
		update_user_meta( $user_id, 'newspack_job_title', 'Existing title' );
		$this->create_guest_author(
			'jane-doe',
			[
				'website'            => 'https://guest.example/',
				'newspack_job_title' => 'Guest title',
			]
		);

		$this->migrate( [ 'live' => true ] );

		$this->assertSame( 'https://guest.example/', get_userdata( $user_id )->user_url );
		$this->assertSame( 'Guest title', get_user_meta( $user_id, 'newspack_job_title', true ) );
		$backup = get_user_meta( $user_id, '_np_cap_guest_author_migration_data', true );
		$this->assertSame( 'https://existing.example/', $backup['user_url'] );
		$this->assertSame( 'Existing title', $backup['newspack_job_title'] );
	}

	public function test_live_run_keeps_backslashes_for_new_and_updated_users() {
		$user_id = self::factory()->user->create( [ 'user_nicename' => 'jane-doe' ] );
		update_user_meta( $user_id, 'description', wp_slash( 'Old C:\\bio' ) );
		$this->create_guest_author( 'jane-doe', [ 'description' => 'Guest D:\\bio' ] );
		$this->create_guest_author( 'new-writer', [ 'newspack_job_title' => 'Editor E:\\desk' ] );

		$this->migrate( [ 'live' => true ] );

		$this->assertSame( 'Guest D:\\bio', get_user_meta( $user_id, 'description', true ) );
		$this->assertSame( 'Old C:\\bio', get_user_meta( $user_id, '_np_cap_guest_author_migration_data', true )['description'] );
		$this->assertSame( 'Editor E:\\desk', get_user_meta( get_user_by( 'login', 'new-writer' )->ID, 'newspack_job_title', true ) );
	}

	public function test_verbose_dry_run_describes_only_what_a_live_run_would_do() {
		self::factory()->user->create( [ 'user_nicename' => 'jane-doe' ] );
		$this->create_guest_author( 'jane-doe', [ 'display_name' => ' ' ] );

		$this->migrate( [ 'verbose' => true ] );

		$logs = implode( "\n", WP_CLI::$logs );
		$this->assertStringContainsString( 'would be stored in _np_cap_guest_author_migration_data', $logs );
		$this->assertStringNotContainsString( 'Display name will be updated', $logs );
	}
}
