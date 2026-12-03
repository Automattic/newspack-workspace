import { render } from '@testing-library/react';

import StoryFieldPanelRow from './story-field-panel-row';

jest.mock( './story-field', () => () => null );

const field = { slug: 'notes', name: 'Notes' };
const story = { id: 12, notes: 'Call the source back.' };

describe( 'StoryFieldPanelRow', () => {
	// React tracks hooks by call order, so a hook that runs for one anchor and not
	// the other crashes the row when the anchor changes between renders.
	it( 'keeps rendering when the anchor changes', () => {
		const { rerender } = render( <StoryFieldPanelRow field={ field } story={ story } anchor="field" onChange={ () => {} } /> );

		expect( () => rerender( <StoryFieldPanelRow field={ field } story={ story } anchor="panel" onChange={ () => {} } /> ) ).not.toThrow();
	} );
} );
