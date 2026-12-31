<?php
/**
 * Stand-in for Action Scheduler, which the suite doesn't load.
 *
 * Scheduled actions are recorded in `$GLOBALS['newspack_network_test_group']['scheduled']`
 * as [ hook, arguments ]. The declaration sits inside the guard because PHP declares a
 * top-level function at compile time, before any early return runs.
 *
 * @package Newspack_Network
 */

if ( ! function_exists( 'as_enqueue_async_action' ) ) {
	/**
	 * Stand-in for as_enqueue_async_action().
	 *
	 * @param string $hook  Hook.
	 * @param array  $args  Arguments.
	 * @param string $group Group.
	 * @return int
	 */
	function as_enqueue_async_action( $hook, $args = [], $group = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$GLOBALS['newspack_network_test_group']['scheduled'][] = [ $hook, $args ];
		return count( $GLOBALS['newspack_network_test_group']['scheduled'] );
	}
}
