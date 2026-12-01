<?php
/**
 * How each reader supports the site, for the Subscribers wizard.
 *
 * @package Newspack
 */

namespace Newspack;

defined( 'ABSPATH' ) || exit;

/**
 * Reduces the facts Subscribers_Index reads to one Support value and one donation per reader.
 */
final class Subscribers_Support {

	/**
	 * The Support value of a reader with no facts, and the Donation filter's value for one who never gave.
	 */
	const NEVER = 'never';

	/**
	 * The values the Support and Donation filters take.
	 */
	const FILTERS = [
		'support'  => [ 'active', 'cancelled', 'lapsed', self::NEVER ],
		'donation' => [ 'one-time', 'recurring', 'former', self::NEVER ],
	];

	/**
	 * How many months a one-time donation counts as support.
	 *
	 * @return int
	 */
	public static function gift_window_months(): int {
		/**
		 * Filters how many months a one-time donation counts as support.
		 *
		 * @param int $months Number of months, at least 1.
		 */
		return max( 1, (int) apply_filters( 'newspack_subscribers_gift_window_months', 12 ) );
	}

	/**
	 * Classify readers from the site's records, as of now.
	 *
	 * @param int[]|null $user_ids     Readers, or null for everyone.
	 * @param array[]    $network_rows { user_id: int, raw_status: string } rows of their subscriptions on other network sites.
	 *
	 * @return array<int,array{support:string,donation:?array,planEver:bool}> See classify().
	 */
	public static function for_users( ?array $user_ids, array $network_rows = [] ): array {
		// Network rows have no dates, because the index the filters read has none.
		$network_rows = array_map( fn( $row ) => [ 'status' => $row['raw_status'] ] + $row + array_fill_keys( [ 'id', 'donation', 'unpaid', 'ended' ], 0 ), $network_rows );
		return self::classify(
			array_merge( Subscribers_Index::subscription_facts( $user_ids ), $network_rows ),
			Subscribers_Index::gift_facts( $user_ids ),
			time()
		);
	}

	/**
	 * Classify readers from facts. A reader with no entry reads as `never`, with no donation and no plan.
	 *
	 * @param array[] $subscriptions Rows shaped like Subscribers_Index::subscription_facts().
	 * @param array[] $gifts         Rows shaped like Subscribers_Index::gift_facts().
	 * @param int     $now           Timestamp to classify at.
	 *
	 * @return array<int,array{support:string,donation:?array{date:int,id:int,kind:string,onHold:bool},planEver:bool}> By user ID.
	 */
	public static function classify( array $subscriptions, array $gifts, int $now ): array {
		$window  = '+' . self::gift_window_months() . ' months';
		$readers = [];
		// Support is [ when it ended, 1 for a cancellation, value ], and something live never ends. Donation is
		// [ rank, date, ID, kind, on hold ]. max() compares same-length lists item by item, and [] loses to any.
		$keep = function ( int $user_id, array $support, array $donation, bool $plan ) use ( &$readers ) {
			$reader              = $readers[ $user_id ] ?? [ [], [], false ];
			$readers[ $user_id ] = [ max( $reader[0], $support ), max( $reader[1], $donation ), $reader[2] || $plan ];
		};
		foreach ( $subscriptions as $row ) {
			$status = Subscribers_Wizard::map_subscription_status( $row['status'] );
			// A switched subscription became another one, and an abandoned checkout never was one.
			if ( 'switched' === $row['status'] || ( 'cancelled' === $status && $row['unpaid'] ) ) {
				continue;
			}
			$keep(
				$row['user_id'],
				match ( $status ) {
					'active', 'on-hold' => [ PHP_INT_MAX, 0, 'active' ],
					'cancelled'         => 'expired' === $row['status'] ? [ $row['ended'], 0, 'lapsed' ] : [ $row['ended'], 1, 'cancelled' ],
					default             => [],
				},
				match ( $row['donation'] ? $status : '' ) {
					'active'    => [ 5, 0, $row['id'], 'recurring', false ],
					'on-hold'   => [ 4, 0, $row['id'], 'recurring', true ],
					'cancelled' => [ 2, $row['ended'], $row['id'], 'former', false ],
					default     => [],
				},
				! $row['donation']
			);
		}
		foreach ( $gifts as $row ) {
			$end  = strtotime( $window, $row['date'] );
			$live = $end >= $now;
			$keep(
				$row['user_id'],
				$live ? [ PHP_INT_MAX, 0, 'active' ] : [ $end, 0, 'lapsed' ],
				[ $live ? 3 : 1, $row['date'], $row['order_id'], 'one-time', false ],
				false
			);
		}
		return array_map(
			fn( $reader ) => [
				'support'  => $reader[0][2] ?? self::NEVER,
				'donation' => $reader[1] ? array_combine( [ 'date', 'id', 'kind', 'onHold' ], array_slice( $reader[1], 1 ) ) : null,
				'planEver' => $reader[2],
			],
			$readers
		);
	}

	/**
	 * The readers a filter matches. Those with no value are `never`, so a filter that wants `never` leaves out the rest.
	 *
	 * @param string[] $values Each reader's value, by user ID.
	 * @param string[] $wanted Values to match.
	 *
	 * @return array{include:?int[],exclude:int[]} Readers to list, or null for anyone, and readers to leave out.
	 */
	public static function user_set( array $values, array $wanted ): array {
		$never   = in_array( self::NEVER, $wanted, true );
		$include = $never ? null : array_keys( array_intersect( $values, $wanted ) );
		$exclude = $never ? array_keys( array_diff( $values, $wanted ) ) : [];
		return compact( 'include', 'exclude' );
	}
}
