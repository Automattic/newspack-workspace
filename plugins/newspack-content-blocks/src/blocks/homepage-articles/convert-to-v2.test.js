import ConvertToV2Panel from './convert-to-v2';

jest.mock( '@wordpress/element', () => ( { useState: initial => [ initial, jest.fn() ] } ) );
jest.mock( '@wordpress/i18n', () => ( { __: text => text } ) );
jest.mock( '@wordpress/block-editor', () => ( { store: 'core/block-editor' } ) );
jest.mock( '@wordpress/components', () => ( { Button: 'button', PanelBody: 'div', __experimentalConfirmDialog: 'dialog' } ) );
jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( { replaceBlocks: jest.fn() } ),
	useSelect: jest.fn(),
} ) );
jest.mock( '../content-loop/transform-from-v1', () => ( {
	canConvertFromV1: attributes => ! attributes.showFullContent,
	transformFromV1: jest.fn(),
} ) );

const { useSelect } = jest.requireMock( '@wordpress/data' );

describe( 'Convert to v2 panel', () => {
	it( 'renders nothing when the block cannot be removed or replaced', () => {
		useSelect.mockReturnValue( false );

		expect( ConvertToV2Panel( { clientId: 'a', attributes: {} } ) ).toBeNull();
	} );

	it( 'renders nothing for a block that shows the full content', () => {
		useSelect.mockReturnValue( true );

		expect( ConvertToV2Panel( { clientId: 'a', attributes: { showFullContent: true } } ) ).toBeNull();
	} );

	it( 'renders the panel otherwise', () => {
		useSelect.mockReturnValue( true );

		expect( ConvertToV2Panel( { clientId: 'a', attributes: {} } ) ).not.toBeNull();
	} );
} );
