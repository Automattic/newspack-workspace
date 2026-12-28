<?php
/**
 * Verified_Crawler with no token configured.
 *
 * @package Newspack\Tests
 */

use Newspack\Verified_Crawler;

/**
 * Stands in for a site whose token constant is missing or empty.
 */
class Verified_Crawler_Without_Token extends Verified_Crawler {
	/**
	 * No token configured.
	 *
	 * @return string
	 */
	protected static function get_token(): string {
		return '';
	}
}
