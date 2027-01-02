/**
 * WordPress dependencies
 */
import { registerBlockType, store as blocksStore, unregisterBlockType } from '@wordpress/blocks';
import { select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { getGiftAvailability, getGiftSummaryLine, getGiftVariation, giftVariation } from './gift';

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
			variations: [ getGiftVariation( { available: true, enabled: false, settings_url: '' } ) ],
		} );
	} );

	afterAll( () => {
		unregisterBlockType( BLOCK_NAME );
	} );

	it( 'recognizes any gift button as the variation, whatever its text or style, even while gifts are off', () => {
		expect( getActiveBlockVariation( BLOCK_NAME, { gift: true, text: 'Buy it for a friend', className: 'is-style-outline' } )?.name ).toBe(
			giftVariation.name
		);
	} );

	it( 'leaves a regular checkout button as the plain block', () => {
		expect( getActiveBlockVariation( BLOCK_NAME, { gift: false, text: 'Give a subscription' } ) ).toBeUndefined();
	} );
} );

describe( 'getGiftVariation', () => {
	it( 'offers the variation in the inserter only while gifts are on', () => {
		expect( getGiftVariation( { available: true, enabled: true, settings_url: '' } ).scope ).toEqual( [ 'inserter' ] );
		expect( getGiftVariation( { available: true, enabled: false, settings_url: '' } ).scope ).toEqual( [] );
		expect( getGiftVariation( { available: false, enabled: false, settings_url: '' } ).scope ).toEqual( [] );
	} );
} );

describe( 'getGiftAvailability', () => {
	it( 'tells gifts that are off apart from a site that cannot offer them', () => {
		expect( getGiftAvailability( { available: true, enabled: true, settings_url: '' } ) ).toBe( 'enabled' );
		expect( getGiftAvailability( { available: true, enabled: false, settings_url: '' } ) ).toBe( 'disabled' );
		expect( getGiftAvailability( { available: false, enabled: false, settings_url: '' } ) ).toBe( 'unavailable' );
		expect( getGiftAvailability( undefined ) ).toBe( 'unavailable' );
	} );
} );

describe( 'getGiftSummaryLine', () => {
	it( 'says what a gift button sells when the product sets its own gift terms', () => {
		expect( getGiftSummaryLine( '3 months for $45.00' ) ).toBe( 'Gift: 3 months for $45.00' );
	} );

	it( 'says nothing for a product without gift terms of its own', () => {
		expect( getGiftSummaryLine( null ) ).toBe( '' );
		expect( getGiftSummaryLine( undefined ) ).toBe( '' );
	} );
} );
