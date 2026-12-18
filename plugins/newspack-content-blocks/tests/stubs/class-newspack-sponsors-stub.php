<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Test stub for the \Newspack_Sponsors functions newspack-blocks uses to fetch sponsors.
 *
 * The newspack-content-blocks test suite runs without newspack-sponsors loaded, so
 * Blocks::get_all_sponsors() would return false before reaching the
 * sponsor payload. This stub lets a test supply sponsors; left unset, it
 * returns false as the absent plugin does.
 *
 * @package Newspack_Content_Blocks
 */

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Test stub deliberately impersonates the newspack-sponsors API.
namespace Newspack_Sponsors;

/**
 * Holds the sponsors the stubbed functions return.
 */
class Sponsors_Stub {
	/**
	 * Sponsors returned by the stubbed functions. Set by the test; null means
	 * "behave as if newspack-sponsors is absent".
	 *
	 * @var array|null
	 */
	public static $stub_sponsors = null;

	/**
	 * Whether sponsored posts also show their categories.
	 *
	 * @var bool
	 */
	public static $show_categories = false;

	/**
	 * How many times get_sponsors_for_post() was called.
	 *
	 * @var int
	 */
	public static $sponsors_for_post_calls = 0;
}

/**
 * Stub of newspack-sponsors' get_sponsors_for_post(). Like the real function,
 * a scope keeps only the sponsors with that scope.
 *
 * @param int|null    $post_id      Post ID (ignored by the stub).
 * @param string|null $scope        Sponsorship scope: 'native', 'underwritten' or null for all.
 * @param array       $logo_options Logo size options (ignored by the stub).
 * @return array|false Stubbed sponsors, or false when none are set or match.
 */
function get_sponsors_for_post( $post_id = null, $scope = null, $logo_options = [] ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found, VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Signature parity with the real function.
	++Sponsors_Stub::$sponsors_for_post_calls;
	if ( null === Sponsors_Stub::$stub_sponsors ) {
		return false;
	}
	if ( null === $scope ) {
		return Sponsors_Stub::$stub_sponsors;
	}
	$sponsors = array_values(
		array_filter(
			Sponsors_Stub::$stub_sponsors,
			function ( $sponsor ) use ( $scope ) {
				return ( $sponsor['sponsor_scope'] ?? 'native' ) === $scope;
			}
		)
	);
	return $sponsors ? $sponsors : false;
}

/**
 * Stub of newspack-sponsors' get_all_sponsors().
 *
 * @param int|null    $id           Object ID (ignored by the stub).
 * @param string|null $scope        Sponsorship scope (ignored by the stub).
 * @param string|null $type         Object type (ignored by the stub).
 * @param array       $logo_options Logo size options (ignored by the stub).
 * @return array|false Stubbed sponsors, or false when none are set.
 */
function get_all_sponsors( $id = null, $scope = null, $type = null, $logo_options = [] ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found, VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Signature parity with the real function; the stub ignores its arguments.
	return get_sponsors_for_post();
}

/**
 * Stub of newspack-sponsors' newspack_display_sponsors_and_categories().
 *
 * @param array $sponsors Sponsors (ignored by the stub).
 * @return bool
 */
function newspack_display_sponsors_and_categories( $sponsors ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found, VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Signature parity with the real function; the stub ignores its arguments.
	return Sponsors_Stub::$show_categories;
}
