<?php
/**
 * Newspack Hub Reader Registered Event Log Item
 *
 * @package Newspack
 */

namespace Newspack_Network\Hub\Stores\Event_Log_Items;

use Newspack_Network\Hub\Stores\Abstract_Event_Log_Item;

/**
 * Class to handle the Reader Registered Event Log Item
 */
class Subscription_Changed extends Abstract_Event_Log_Item {

	/**
	 * Gets a summary for this event
	 *
	 * @return string
	 */
	public function get_summary() {
		$url = empty( $this->get_node_id() ) ? get_bloginfo( 'url' ) : $this->get_node_url();
		if ( ! empty( $this->get_data()->deleted_at ) ) {
			return sprintf(
				/* translators: 1: Subscription ID, 2: site url */
				__( 'Subscription #%1$d was deleted on %2$s', 'newspack-network' ),
				$this->get_data()->id,
				$url
			);
		}
		if ( ! empty( $this->get_data()->previous_email ) ) {
			return sprintf(
				/* translators: 1: Subscription ID 2: previous reader's email, 3: new reader's email, 4: site url */
				__( 'Subscription #%1$d moved from %2$s to %3$s on %4$s', 'newspack-network' ),
				$this->get_data()->id,
				$this->get_data()->previous_email,
				$this->get_data()->email,
				$url
			);
		}
		// A restamp resends the item with its status unchanged.
		if ( isset( $this->get_data()->status_before ) && $this->get_data()->status_before === $this->get_data()->status_after ) {
			return sprintf(
				/* translators: 1: Subscription ID 2: Status, 3: site url */
				__( 'Subscription #%1$d was re-sent with status %2$s on %3$s', 'newspack-network' ),
				$this->get_data()->id,
				$this->get_data()->status_after,
				$url
			);
		}
		return sprintf(
			/* translators: 1: Subscription ID 2: Previous status, 3: New status, 4: site url */
			__( 'Subscription #%1$d updated its status from %2$s to %3$s on %4$s', 'newspack-network' ),
			$this->get_data()->id,
			$this->get_data()->status_before,
			$this->get_data()->status_after,
			$url
		);
	}
}
