<?php
/**
 * The integration data a reader holds, for the Subscribers wizard.
 *
 * @package Newspack
 */

namespace Newspack;

use Newspack\Reader_Activation\Integration;
use Newspack\Reader_Activation\Integrations;
use Newspack\Reader_Activation\Integrations\Incoming_Field;

defined( 'ABSPATH' ) || exit;

/**
 * Lists what each active integration has stored on a reader.
 *
 * Reads the values already stored here and never asks the provider for the
 * reader's current ones: someone troubleshooting a reader needs to see what
 * Newspack holds. Every stored value is listed, including one that access rules
 * would not count (see Reader_Data_Trust).
 */
final class Subscribers_Integrations {

	/**
	 * Every active integration's enabled incoming fields, with the reader's values.
	 *
	 * An integration with no enabled incoming field is left out. One that is no
	 * longer syncing is kept, because the values it stored are still there. One whose
	 * fields can't be read is kept too, marked as failed, rather than silently missing.
	 *
	 * @param int $user_id The reader's user ID.
	 *
	 * @return array[] { id: string, name: string, syncing: bool, failed: bool, fields: { key: string, name: string, value: ?string }[] }
	 */
	public static function for_user( int $user_id ): array {
		$items = [];
		foreach ( Integrations::get_active_integrations() as $integration ) {
			try {
				$item = self::prepare_integration( $integration, $user_id );
			} catch ( \Throwable $e ) {
				// Integrations can come from other plugins. One that breaks must not
				// take down the profile, which is also where subscriptions are managed.
				Logger::error( sprintf( 'Could not read the incoming fields of integration "%s": %s', $integration->get_id(), $e->getMessage() ) );
				$item = [
					'id'      => $integration->get_id(),
					'name'    => $integration->get_name(),
					'syncing' => false,
					'failed'  => true,
					'fields'  => [],
				];
			}
			if ( $item ) {
				$items[] = $item;
			}
		}
		return $items;
	}

	/**
	 * One integration's entry, or null when it has no enabled incoming field.
	 *
	 * @param Integration $integration The integration.
	 * @param int         $user_id     The reader's user ID.
	 *
	 * @return array|null
	 */
	private static function prepare_integration( Integration $integration, int $user_id ): ?array {
		if ( ! $integration->supports_pull() ) {
			return null;
		}
		$fields = array_map(
			fn( Incoming_Field $field ) => [
				'key'   => $field->get_key(),
				'name'  => $field->get_name() ? $field->get_name() : $field->get_key(),
				'value' => self::display_value( Reader_Data::get_data( $user_id, $field->get_key() ), $field ),
			],
			$integration->get_enabled_incoming_fields()
		);
		if ( ! $fields ) {
			return null;
		}
		return [
			'id'      => $integration->get_id(),
			'name'    => $integration->get_name(),
			'syncing' => $integration->is_set_up() && $integration->is_pull_enabled(),
			'failed'  => false,
			'fields'  => $fields,
		];
	}

	/**
	 * A stored value as text, or null when the reader has none.
	 *
	 * @param mixed          $stored The stored item, JSON-encoded. False when there is none.
	 * @param Incoming_Field $field  The field it belongs to.
	 *
	 * @return string|null
	 */
	private static function display_value( $stored, Incoming_Field $field ): ?string {
		if ( ! is_string( $stored ) ) {
			return null;
		}
		$value = json_decode( $stored, true );
		if ( null === $value && 'null' !== $stored ) {
			// Storing strips backslashes, so a value with a quote in it no longer
			// decodes. Show it as it is, without the quotes JSON put around it. Access
			// rules compare the stored form, quotes included.
			$value = preg_replace( '/^"(.*)"$/s', '$1', $stored );
		}
		if ( is_string( $value ) && preg_match( '/^\|\|.*\|\|$/s', $value ) ) {
			// ActiveCampaign sends a multi-select as `||one||two||`.
			$value = array_values( array_filter( explode( '||', $value ), 'strlen' ) );
		}

		$labels = [];
		foreach ( $field->get_options() as $option ) {
			if ( is_array( $option ) && isset( $option['value'], $option['label'] ) && is_scalar( $option['value'] ) ) {
				$labels[ (string) $option['value'] ] = (string) $option['label'];
			}
		}
		$to_text = function ( $item ) use ( $labels ): string {
			if ( is_bool( $item ) ) {
				return $item ? __( 'Yes', 'newspack-plugin' ) : __( 'No', 'newspack-plugin' );
			}
			if ( null === $item || is_scalar( $item ) ) {
				return $labels[ (string) $item ] ?? trim( (string) $item );
			}
			return (string) wp_json_encode( $item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		};

		$text = is_array( $value ) && array_is_list( $value )
			? implode( ', ', array_filter( array_map( $to_text, $value ), 'strlen' ) )
			: $to_text( $value );
		return '' === $text ? null : $text;
	}
}
