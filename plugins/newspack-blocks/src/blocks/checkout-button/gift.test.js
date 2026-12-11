/**
 * WordPress dependencies
 */
import { registerBlockType, store as blocksStore, unregisterBlockType } from '@wordpress/blocks';
import { select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { getGiftNotice, giftVariation } from './gift';

jest.mock( 'newspack-colors', () => ( { 'primary-400': '#3366ff' } ) );

const BLOCK_NAME = 'newspack-blocks-test/checkout-button';

const getActiveBlockVariation = ( name, attributes ) => select( blocksStore ).getActiveBlockVariation( name, attributes );

describe( 'giftVariation', () => {
	beforeAll( () => {
		registerBlockType( BLOCK_NAME, {
			apiVersion: 3,
			title: 'Checkout Button',
			category: 'widgets',
			attributes: {
				gift: { type: 'boolean', default: false },
				text: { type: 'string' },
				className: { type: 'string' },
			},
			styles: [
				{ name: 'fill', label: 'Fill', isDefault: true },
				{ name: 'outline', label: 'Outline' },
			],
			save: () => null,
			variations: [ giftVariation ],
		} );
	} );

	afterAll( () => {
		unregisterBlockType( BLOCK_NAME );
	} );

	it( 'recognises any gift button as the variation, whatever its text or style', () => {
		expect( getActiveBlockVariation( BLOCK_NAME, { gift: true, text: 'Buy it for a friend', className: 'is-style-outline' } )?.name ).toBe(
			giftVariation.name
		);
	} );

	it( 'leaves a regular checkout button as the plain block', () => {
		expect( getActiveBlockVariation( BLOCK_NAME, { gift: false, text: 'Give a subscription' } ) ).toBeUndefined();
	} );
} );

describe( 'getGiftNotice', () => {
	const enabled = { available: true, enabled: true, settings_url: '' };

	it( 'shows nothing for a regular button, even where gifts are off', () => {
		expect( getGiftNotice( { gift: false, data: { ...enabled, enabled: false } } ) ).toBeNull();
	} );

	it( 'says gifts are unavailable when the site cannot offer them', () => {
		expect( getGiftNotice( { gift: true, data: { ...enabled, available: false, enabled: false } } ) ).toBe( 'unavailable' );
		expect( getGiftNotice( { gift: true, data: undefined } ) ).toBe( 'unavailable' );
	} );

	it( 'says gifts are off before judging the product', () => {
		expect( getGiftNotice( { gift: true, data: { ...enabled, enabled: false }, isProductGiftable: false } ) ).toBe( 'disabled' );
	} );

	it( 'flags a product that cannot be gifted, but not one still loading', () => {
		expect( getGiftNotice( { gift: true, data: enabled, isProductGiftable: false } ) ).toBe( 'product' );
		expect( getGiftNotice( { gift: true, data: enabled, isProductGiftable: undefined } ) ).toBeNull();
		expect( getGiftNotice( { gift: true, data: enabled, isProductGiftable: true } ) ).toBeNull();
	} );
} );
