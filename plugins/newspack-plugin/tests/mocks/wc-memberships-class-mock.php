<?php // phpcs:disable WordPress.Files.FileName.InvalidClassFileName, Squiz.Commenting.ClassComment.Missing, WordPress.NamingConventions.PrefixAllGlobals
/**
 * The `WC_Memberships` class alone, in the global namespace, which is where
 * Newspack\Memberships::is_active() looks for it.
 *
 * Two mock files need it and neither can hold it: `wc-memberships-mocks.php`
 * brings a whole membership store with it, and `wc-memberships-active-mock.php`
 * is deliberately minimal for isolated tests. Declaring it in both is a
 * duplicate class name, which PHPCS reports and CI treats as a failure.
 *
 * @package Newspack\Tests
 */

if ( ! class_exists( 'WC_Memberships' ) ) {
	class WC_Memberships {
		/**
		 * Access method of each plan restricting content, whichever post is asked
		 * about. A `-delayed` suffix stands for a rule that gives access later.
		 *
		 * @var string[]
		 */
		public static $content_restriction_plans = [];

		/**
		 * The rules instance, which this class doubles as.
		 */
		public function get_rules_instance() {
			return $this;
		}

		/**
		 * One rule per restricting plan, with the parts of the rule and plan APIs that
		 * tell what the plan asks for.
		 */
		public function get_post_content_restriction_rules() {
			return array_map(
				function ( $access_method ) {
					return new class( $access_method ) {
						/**
						 * Access method, with its optional suffix.
						 *
						 * @var string
						 */
						private $access_method;

						/**
						 * Constructor.
						 *
						 * @param string $access_method Access method, with its optional suffix.
						 */
						public function __construct( $access_method ) {
							$this->access_method = $access_method;
						}

						/**
						 * The plan, which this class doubles as.
						 */
						public function get_membership_plan() {
							return $this;
						}

						/**
						 * How the plan is granted: signup, purchase or manual-only.
						 */
						public function get_access_method() {
							return str_replace( '-delayed', '', $this->access_method );
						}

						/**
						 * Whether a new member gets in at once.
						 */
						public function grants_immediate_access() {
							return ! str_ends_with( $this->access_method, '-delayed' );
						}
					};
				},
				self::$content_restriction_plans
			);
		}
	}
}
