/**
 * External dependencies
 */
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import { createReduxStore, createRegistry, RegistryProvider } from '@wordpress/data';

/**
 * Internal dependencies
 */
import ConvertToV2Panel from './convert-to-v2';

const mockConverted = [ { name: 'newspack-blocks/content-loop' } ];

jest.mock( '@wordpress/block-editor', () => ( { store: 'core/block-editor' } ) );
jest.mock( '../content-loop/transform-from-v1', () => ( {
	...jest.requireActual( '../content-loop/transform-from-v1' ),
	transformFromV1: jest.fn( () => mockConverted ),
} ) );

const { transformFromV1 } = jest.requireMock( '../content-loop/transform-from-v1' );

/**
 * Render the panel against a block editor store that allows the replacement
 * or not, and records each replaceBlocks call.
 *
 * @param {Object}  props      Panel props.
 * @param {boolean} canReplace Whether the block can be removed and v2 inserted in its place.
 */
const renderPanel = ( props, canReplace = true ) => {
	const replaceBlocks = jest.fn();
	const registry = createRegistry();
	registry.register(
		createReduxStore( 'core/block-editor', {
			reducer: ( state = {} ) => state,
			selectors: {
				canRemoveBlock: () => canReplace,
				canInsertBlockType: () => canReplace,
				getBlockRootClientId: () => null,
			},
			actions: {
				replaceBlocks: ( ...args ) => {
					replaceBlocks( ...args );
					return { type: 'REPLACE_BLOCKS' };
				},
			},
		} )
	);
	const { container } = render(
		<RegistryProvider value={ registry }>
			<ConvertToV2Panel { ...props } />
		</RegistryProvider>
	);
	return { container, replaceBlocks };
};

describe( 'Convert to v2 panel', () => {
	beforeEach( () => {
		transformFromV1.mockClear();
	} );

	it( 'renders nothing when the block cannot be removed or replaced', () => {
		const { container } = renderPanel( { clientId: 'a', attributes: {} }, false );

		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'renders nothing for a block that shows the full content', () => {
		const { container } = renderPanel( { clientId: 'a', attributes: { showFullContent: true } } );

		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'renders the panel otherwise', () => {
		renderPanel( { clientId: 'a', attributes: {} } );

		expect( screen.getByRole( 'button', { name: 'Convert to New Content Loop' } ) ).toBeInTheDocument();
	} );

	it( 'replaces the block with its conversion in one step once confirmed', () => {
		const attributes = { postsToShow: 3, typeScale: 5 };
		const { replaceBlocks } = renderPanel( { clientId: 'block-1', attributes } );

		fireEvent.click( screen.getByRole( 'button', { name: 'Convert to New Content Loop' } ) );
		expect( replaceBlocks ).not.toHaveBeenCalled();
		fireEvent.click( screen.getByRole( 'button', { name: 'Convert' } ) );

		expect( transformFromV1 ).toHaveBeenCalledWith( attributes );
		expect( replaceBlocks ).toHaveBeenCalledTimes( 1 );
		expect( replaceBlocks ).toHaveBeenCalledWith( 'block-1', mockConverted );
	} );
} );
