<?php
/**
 * Billing and shipping address contact metadata fields.
 *
 * @package Newspack
 */

namespace Newspack\Reader_Activation\Sync\Contact_Metadata;

use Newspack\Reader_Activation\Sync\Contact_Metadata;
use Newspack\Reader_Activation\Sync\Metadata;

defined( 'ABSPATH' ) || exit;

/**
 * Address metadata class.
 *
 * Sends the addresses saved on the reader's WooCommerce customer record. These
 * fields are personal data, so they are left out of the default selection (see
 * Metadata::get_default_enabled_fields()): a publisher has to turn them on.
 */
class Address extends Contact_Metadata {

	/**
	 * Whether or not the metadata fields of this class are available to be synced.
	 *
	 * @return boolean
	 */
	public static function is_available() {
		return class_exists( 'WC_Customer' );
	}

	/**
	 * The name of the metadata class, used as a section name for the fields handled by this class when syncing and in the UI for selecting which fields to sync.
	 *
	 * @return string
	 */
	public static function get_section_name() {
		return __( 'Address', 'newspack-plugin' );
	}

	/**
	 * The fields handled by this metadata class.
	 *
	 * Each raw key is the WooCommerce customer meta key it mirrors, in title
	 * case. get_raw_key_for_meta() relies on that.
	 *
	 * @return array
	 */
	public static function get_fields() {
		return [
			'Billing_Address_1'  => 'Billing Address 1',
			'Billing_Address_2'  => 'Billing Address 2',
			'Billing_City'       => 'Billing City',
			'Billing_State'      => 'Billing State',
			'Billing_Postcode'   => 'Billing Postcode',
			'Billing_Country'    => 'Billing Country',
			'Shipping_Address_1' => 'Shipping Address 1',
			'Shipping_Address_2' => 'Shipping Address 2',
			'Shipping_City'      => 'Shipping City',
			'Shipping_State'     => 'Shipping State',
			'Shipping_Postcode'  => 'Shipping Postcode',
			'Shipping_Country'   => 'Shipping Country',
		];
	}

	/**
	 * Per-field configuration for the fields handled by this class.
	 *
	 * @return array
	 */
	public static function get_fields_config() {
		$descriptions = [
			'Billing_Address_1'  => __( 'Street address of the reader\'s saved billing address', 'newspack-plugin' ),
			'Billing_Address_2'  => __( 'Apartment, suite or unit of the reader\'s saved billing address', 'newspack-plugin' ),
			'Billing_City'       => __( 'City of the reader\'s saved billing address', 'newspack-plugin' ),
			'Billing_State'      => __( 'State, county or province of the reader\'s saved billing address, as a code where WooCommerce has one (e.g. CA)', 'newspack-plugin' ),
			'Billing_Postcode'   => __( 'Postcode or ZIP of the reader\'s saved billing address', 'newspack-plugin' ),
			'Billing_Country'    => __( 'Two-letter country code of the reader\'s saved billing address (e.g. US)', 'newspack-plugin' ),
			'Shipping_Address_1' => __( 'Street address of the reader\'s saved shipping address', 'newspack-plugin' ),
			'Shipping_Address_2' => __( 'Apartment, suite or unit of the reader\'s saved shipping address', 'newspack-plugin' ),
			'Shipping_City'      => __( 'City of the reader\'s saved shipping address', 'newspack-plugin' ),
			'Shipping_State'     => __( 'State, county or province of the reader\'s saved shipping address, as a code where WooCommerce has one (e.g. CA)', 'newspack-plugin' ),
			'Shipping_Postcode'  => __( 'Postcode or ZIP of the reader\'s saved shipping address', 'newspack-plugin' ),
			'Shipping_Country'   => __( 'Two-letter country code of the reader\'s saved shipping address (e.g. US)', 'newspack-plugin' ),
		];

		$config = [];
		foreach ( self::get_fields() as $raw_key => $name ) {
			$config[ $raw_key ] = [
				'name'        => $name,
				'description' => $descriptions[ $raw_key ],
				'status'      => 'new',
			];
		}
		return $config;
	}

	/**
	 * The raw key of the field that mirrors a customer meta key.
	 *
	 * @param string $meta_key User meta key, e.g. `billing_city`.
	 *
	 * @return string|null Null when the meta key is not one of these fields.
	 */
	public static function get_raw_key_for_meta( string $meta_key ): ?string {
		foreach ( array_keys( self::get_fields() ) as $raw_key ) {
			if ( strtolower( $raw_key ) === $meta_key ) {
				return $raw_key;
			}
		}
		return null;
	}

	/**
	 * The names these fields have at a provider.
	 *
	 * @param string $prefix The integration's metadata prefix.
	 *
	 * @return string[]
	 */
	public static function get_prefixed_names( string $prefix ): array {
		// Resolved through the catalog, where a site can rename a field.
		$labels = array_intersect_key( Metadata::get_all_fields(), self::get_fields() );
		return array_map( fn( $label ) => $prefix . $label, array_values( $labels ) );
	}

	/**
	 * Hide the address in a contact about to be logged outside the site.
	 *
	 * The field names stay, and so do empty values, so the log still shows which
	 * parts were sent and which were cleared.
	 *
	 * @param mixed  $contact The prepared contact.
	 * @param string $prefix  The integration's metadata prefix.
	 *
	 * @return mixed
	 */
	public static function redact_for_log( $contact, string $prefix ) {
		if ( ! is_array( $contact ) || ! is_array( $contact['metadata'] ?? null ) ) {
			return $contact;
		}
		foreach ( self::get_prefixed_names( $prefix ) as $name ) {
			if ( '' !== (string) ( $contact['metadata'][ $name ] ?? '' ) ) {
				$contact['metadata'][ $name ] = '[redacted]';
			}
		}
		return $contact;
	}

	/**
	 * Get the metadata for the given user, customer or order.
	 *
	 * An address with nothing saved is omitted, so it can't blank an address the
	 * contact already has at the provider. A country and state alone count as
	 * nothing saved, because checkout fills them in with the store's own when its
	 * form doesn't ask for them. Otherwise the whole address is sent, empty parts
	 * included: without them, the apartment of a previous address would stay next
	 * to the new street.
	 *
	 * @return array
	 */
	public function get_metadata() {
		if ( ! $this->customer ) {
			return [];
		}

		$addresses = [
			'Billing'  => $this->customer->get_billing(),
			'Shipping' => $this->customer->get_shipping(),
		];

		$metadata = [];
		foreach ( $addresses as $type => $address ) {
			$values   = [];
			$is_saved = false;
			foreach ( array_keys( self::get_fields() ) as $raw_key ) {
				if ( 0 === strpos( $raw_key, $type . '_' ) ) {
					$part               = strtolower( substr( $raw_key, strlen( $type ) + 1 ) );
					$values[ $raw_key ] = (string) ( $address[ $part ] ?? '' );
					$is_saved           = $is_saved || ( '' !== $values[ $raw_key ] && ! in_array( $part, [ 'country', 'state' ], true ) );
				}
			}
			if ( $is_saved ) {
				$metadata = array_merge( $metadata, $values );
			}
		}
		return $metadata;
	}
}
