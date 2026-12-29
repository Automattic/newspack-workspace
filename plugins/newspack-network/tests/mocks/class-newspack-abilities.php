<?php // phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, WordPress.Files.FileName.InvalidClassFileName, Squiz.Commenting
/**
 * Stand-ins for the parts of the Newspack plugin's reader abilities a Node calls.
 *
 * @package Newspack_Network_Hub
 */

namespace Newspack\Abilities;

class Test_Ability extends \WP_Ability {
	public static $refundable = 25.0;

	public function canonical_input( array $input ): array {
		return $input;
	}

	public function run_preflight( array $input ) {
		return [
			'order_id' => $input['order_id'] ?? 0,
			'amount'   => self::$refundable,
		];
	}
}

class Audit_Log {
	public static $results = [];

	public static function find_by_key( string $ability, string $key ) {
		return self::$results[ $key ] ?? null;
	}
}

class Approvals {
	public static function approve_and_run( string $name, array $input, string $key ) {
		Audit_Log::$results[ $key ] ??= wp_get_ability( $name )->execute( $input );
		return Audit_Log::$results[ $key ];
	}
}

class Reader_Abilities {
	public static $orders = [];
	public static $asked  = [];

	public static function execute_list_orders( array $input ) {
		self::$asked = $input;
		return self::$orders;
	}
}

class Access_Abilities {
	public static $access = [];

	public static function execute_get( array $input ) {
		return self::$access;
	}
}
