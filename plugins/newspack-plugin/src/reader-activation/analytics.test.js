import { getEventPayload } from './analytics';

describe( 'getEventPayload', () => {
	afterEach( () => {
		delete window.newspackPopupsData;
	} );

	it( 'adds the A/B test of the prompt the form was in', () => {
		window.newspackPopupsData = {
			41: { newspack_popup_id: 41, ab_test_id: 'spring', ab_variant: 'b' },
		};
		expect( getEventPayload( { registration_method: 'form' }, { newspack_popup_id: 41 } ) ).toEqual( {
			registration_method: 'form',
			newspack_popup_id: 41,
			ab_test_id: 'spring',
			ab_variant: 'b',
		} );
	} );

	it( 'adds no test for a prompt that is not in one', () => {
		window.newspackPopupsData = { 41: { newspack_popup_id: 41 } };
		expect( getEventPayload( {}, { newspack_popup_id: 41 } ) ).toEqual( { newspack_popup_id: 41 } );
	} );

	it( 'adds no test when no prompt data is on the page', () => {
		expect( getEventPayload( {}, { newspack_popup_id: 41 } ) ).toEqual( { newspack_popup_id: 41 } );
	} );

	it( 'adds no test to a form outside a prompt', () => {
		window.newspackPopupsData = { 41: { ab_test_id: 'spring', ab_variant: 'b' } };
		expect( getEventPayload( { registration_method: 'form' }, {} ) ).toEqual( { registration_method: 'form' } );
	} );
} );
