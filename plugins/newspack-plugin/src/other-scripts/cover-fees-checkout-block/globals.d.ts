/**
 * Ambient declarations for the `cover-fees-checkout-block` entry.
 */

interface Window {
	newspack_cover_fees_checkout_block: {
		is_ticked: string;
		has_fee: string;
		payment_method: string;
		gateways_without_fee: string[];
		total_label: string;
	};
}
