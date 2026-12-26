<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Test stub for newspack-sponsors' Core class, for the constants naming its post
 * type and taxonomy. Loaded only by the tests that need it, as its presence
 * turns on the sponsor lookup shortcut.
 *
 * @package Newspack_Content_Blocks
 */

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Test stub deliberately impersonates the newspack-sponsors API.
namespace Newspack_Sponsors;

/**
 * Stub of newspack-sponsors' Core class.
 */
class Core {
	const NEWSPACK_SPONSORS_CPT = 'newspack_spnsrs_cpt';
	const NEWSPACK_SPONSORS_TAX = 'newspack_spnsrs_tax';
}
