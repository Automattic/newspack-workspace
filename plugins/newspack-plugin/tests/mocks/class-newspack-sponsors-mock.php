<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * State for the newspack-sponsors stub.
 *
 * @package Newspack\Tests
 */

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedNamespaceFound -- Stub of the newspack-sponsors API.
namespace Newspack_Sponsors;

/**
 * Holds the sponsors the stub returns, and the arguments it was last called with.
 */
class Sponsors_Mock {
	/**
	 * Sponsors to return, keyed by post ID.
	 *
	 * @var array
	 */
	public static $sponsors = [];

	/**
	 * Scope passed on the last call.
	 *
	 * @var string|null|false False until the stub is called.
	 */
	public static $last_scope = false;

	/**
	 * Reset the stub.
	 */
	public static function reset() {
		self::$sponsors   = [];
		self::$last_scope = false;
	}
}
