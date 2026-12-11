/**
 * Newspack dependencies
 */
import colors from 'newspack-colors';

/**
 * WordPress dependencies
 */
import { __ } from '@wordpress/i18n';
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
	title: __( 'Gift subscription button', 'newspack-blocks' ),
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
	scope: [ 'inserter', 'transform' ],
	isActive: [ 'gift' ],
};

/**
 * The gift button variation. It is only offered in the inserter while gifts are on,
 * so nobody inserts a button that can't sell a gift, but it stays registered so an
 * existing gift button is still recognised.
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
