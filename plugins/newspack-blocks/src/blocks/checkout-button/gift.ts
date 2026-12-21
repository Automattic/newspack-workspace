/**
 * Newspack dependencies
 */
import colors from 'newspack-colors';

/**
 * WordPress dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import { gift } from '@wordpress/icons';

export type GiftSubscriptionsData = {
	available: boolean;
	enabled: boolean;
	settings_url: string;
};

export type GiftAvailability = 'enabled' | 'disabled' | 'unavailable';

export function getGiftSubscriptionsData(): GiftSubscriptionsData | undefined {
	return typeof window === 'undefined' ? undefined : window.newspack_blocks_data?.gift_subscriptions;
}

/**
 * Whether a button can sell a gift right now: gifts are on, switched off in the
 * My Account settings, or not something this site can offer.
 *
 * @param data Gift subscriptions data from the editor.
 * @return The availability.
 */
export function getGiftAvailability( data?: GiftSubscriptionsData ): GiftAvailability {
	if ( ! data?.available ) {
		return 'unavailable';
	}
	return data.enabled ? 'enabled' : 'disabled';
}

export const giftVariation = {
	name: 'gift-subscription',
	title: __( 'Gift Subscription Button', 'newspack-blocks' ),
	description: __( 'Lets readers buy a subscription for someone else.', 'newspack-blocks' ),
	icon: {
		src: gift,
		foreground: colors[ 'primary-400' ],
	},
	keywords: [ __( 'gift', 'newspack-blocks' ), __( 'give', 'newspack-blocks' ), __( 'present', 'newspack-blocks' ) ],
	attributes: {
		gift: true,
		text: __( 'Give a subscription', 'newspack-blocks' ),
	},
	example: {
		attributes: {
			gift: true,
			text: __( 'Give a subscription', 'newspack-blocks' ),
		},
	},
	scope: [ 'inserter' ],
	isActive: [ 'gift' ],
};

/**
 * The gift button variation. It is only offered in the inserter while gifts are on,
 * so nobody inserts a button that can't sell a gift, but it stays registered so an
 * existing gift button is still recognized.
 *
 * @param data Gift subscriptions data from the editor.
 * @return The variation.
 */
export function getGiftVariation( data?: GiftSubscriptionsData ) {
	return {
		...giftVariation,
		scope: 'enabled' === getGiftAvailability( data ) ? giftVariation.scope : [],
	};
}

/**
 * The line under a gift button's product that says what the gift sells, such as
 * "Gift: 3 months for $45.00". Empty when the product sets no gift terms of its own.
 *
 * @param summary The product's gift price and length.
 * @return The line, or an empty string.
 */
export function getGiftSummaryLine( summary?: string | null ): string {
	// translators: %s: how long the gift lasts and its price, such as "3 months for $45.00".
	return summary ? sprintf( __( 'Gift: %s', 'newspack-blocks' ), summary ) : '';
}
