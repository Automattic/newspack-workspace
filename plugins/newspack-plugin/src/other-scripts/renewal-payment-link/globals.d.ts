/**
 * Ambient declarations for the `renewal-payment-link` entry. Global-script form
 * (no top-level imports/exports) so every declaration lands in the global scope.
 */

/**
 * Data localized by Renewal_Payment_Link (includes/plugins/woocommerce-subscriptions/class-renewal-payment-link.php).
 */
interface NewspackRenewalPaymentLinkConfig {
	/** Set when the reader must sign in before the payment opens. */
	signIn?: boolean | string;
	/** The order's payment page, opened in the modal checkout. */
	paymentUrl?: string;
	/** The action My Account's Pay button sends for the order. */
	actionType?: string;
	/** The subscription the order renews, if any. */
	subscriptionId?: string;
	/** The link's query args, the order first, removed from the address bar once the payment opens. */
	params?: string[];
	/** Announced to screen readers while the payment loads. */
	loadingLabel?: string;
}

interface Window {
	newspackRenewalPaymentLink?: NewspackRenewalPaymentLinkConfig;
}
