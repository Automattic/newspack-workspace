<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Stub of the newspack-sponsors function the sponsor byline reads.
 *
 * Left unset, it returns false, as newspack-sponsors does for a post without
 * sponsors, so loading it does not change other tests.
 *
 * @package Newspack\Tests
 */

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Stub of the newspack-sponsors API.
namespace Newspack_Sponsors;

require_once __DIR__ . '/class-newspack-sponsors-mock.php';

if ( ! function_exists( __NAMESPACE__ . '\get_sponsors_for_post' ) ) {
	/**
	 * Stub of get_sponsors_for_post(), filtering by scope as the real one does.
	 *
	 * @param int|null    $post_id      Post ID.
	 * @param string|null $scope        Sponsorship scope, or null for all.
	 * @param array       $logo_options Logo size options (ignored).
	 * @return array|false
	 */
	function get_sponsors_for_post( $post_id = null, $scope = null, $logo_options = [] ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found, VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable
		Sponsors_Mock::$last_scope = $scope;
		$sponsors                  = array_values(
			array_filter(
				Sponsors_Mock::$sponsors[ $post_id ] ?? [],
				function ( $sponsor ) use ( $scope ) {
					return null === $scope || $scope === $sponsor['sponsor_scope'];
				}
			)
		);
		return empty( $sponsors ) ? false : $sponsors;
	}
}
