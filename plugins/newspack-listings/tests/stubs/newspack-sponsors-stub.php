<?php
/**
 * Test stub for the \Newspack_Sponsors function Listings uses to fetch a listing's sponsors.
 *
 * The newspack-listings test suite runs without newspack-sponsors loaded, so
 * Utils\get_sponsors() would return false before any sponsor reached a
 * template. A test supplies sponsors through the
 * `newspack_listings_test_sponsors` filter; with no filter it returns false,
 * as the absent plugin does.
 *
 * @package Newspack_Listings
 */

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Test stub deliberately impersonates the newspack-sponsors API.
namespace Newspack_Sponsors;

/**
 * Stub of newspack-sponsors' get_all_sponsors().
 *
 * @param int|null    $id           Object ID (ignored by the stub).
 * @param string|null $scope        Sponsorship scope (ignored by the stub).
 * @param string|null $type         Object type (ignored by the stub).
 * @param array       $logo_options Logo size options (ignored by the stub).
 * @return array|false Sponsors the test supplied, or false when none are set.
 */
function get_all_sponsors( $id = null, $scope = null, $type = null, $logo_options = [] ) { // phpcs:ignore VariableAnalysis.CodeAnalysis.VariableAnalysis.UnusedVariable -- Signature parity with the real function; the stub ignores its arguments.
	return apply_filters( 'newspack_listings_test_sponsors', false );
}
