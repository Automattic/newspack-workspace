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

export type GiftNotice = 'unavailable' | 'disabled' | 'product' | null;

export function getGiftSubscriptionsData(): GiftSubscriptionsData | undefined {
	return typeof window === 'undefined' ? undefined : window.newspack_blocks_data?.gift_subscriptions;
}

/**
 * Which notice a gift button shows in the editor, if any. Each one means the button
 * falls back to a regular checkout on the front end.
 *
 * @param args                   Arguments.
 * @param args.gift              Whether the button is set to sell as a gift.
 * @param args.data              Gift subscriptions data from the editor.
 * @param args.isProductGiftable Whether the chosen product can be gifted, or undefined before it loads.
 * @return The notice to show.
 */
export function getGiftNotice( {
	gift: isGift,
	data,
	isProductGiftable,
}: {
	gift?: boolean;
	data?: GiftSubscriptionsData;
	isProductGiftable?: boolean;
} ): GiftNotice {
	if ( ! isGift ) {
		return null;
	}
	if ( ! data?.available ) {
		return 'unavailable';
	}
	if ( ! data.enabled ) {
		return 'disabled';
	}
	if ( false === isProductGiftable ) {
		return 'product';
	}
	return null;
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
