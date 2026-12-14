/**
 * ExportReadersFlow: the filters sent to the export, error and completion handling.
 */
import { render, screen, fireEvent, waitFor, act } from '@testing-library/react';

import ExportReadersFlow from './ExportReadersFlow';
import { runExport } from '../../../csv-export/run-export';

jest.mock( '../../../csv-export/run-export', () => ( { runExport: jest.fn() } ) );

const VIEW = {
	type: 'table',
	page: 3,
	perPage: 20,
	search: '',
	filters: [ { field: 'status', operator: 'isAny', value: [ 'on-hold' ] } ],
	sort: { field: 'memberSince', direction: 'desc' },
};

const renderFlow = ( onClose = jest.fn() ) => {
	render( <ExportReadersFlow view={ VIEW } total={ 1234 } onClose={ onClose } /> );
	return onClose;
};
const exportClick = () => fireEvent.click( screen.getByRole( 'button', { name: 'Export' } ) );

describe( 'ExportReadersFlow', () => {
	const originalLocation = window.location;
	beforeEach( () => {
		runExport.mockReset();
		window.newspackSubscribers = {
			canExport: true,
			export: {
				ajaxUrl: '/ajax',
				action: 'export_action',
				nonce: 'abc',
				maxCustomDateFormatLength: 20,
				delimiters: { comma: 'Comma', tab: 'Tab' },
				dateFormats: { 'Y-m-d': '2026-01-02 (Y-m-d)' },
			},
		};
		delete window.location;
		window.location = { href: '' };
	} );
	afterEach( () => {
		delete window.newspackSubscribers;
		window.location = originalLocation;
	} );

	it( 'shows the matching total', () => {
		renderFlow();
		expect( screen.getByText( 'Readers matching the current filters: 1,234' ) ).toBeInTheDocument();
	} );

	it( 'sends the view filters without paging', async () => {
		runExport.mockResolvedValue( { url: 'http://x/file.csv', notice: '' } );
		renderFlow();
		exportClick();
		await waitFor( () => expect( runExport ).toHaveBeenCalled() );
		const { listArgs, exportConfig, type } = runExport.mock.calls[ 0 ][ 0 ];
		expect( type ).toBe( 'readers' );
		expect( listArgs ).toContain( 'status%5B0%5D=on-hold' );
		expect( listArgs ).not.toContain( 'page=' );
		expect( listArgs ).not.toContain( 'per_page' );
		expect( exportConfig ).toContain( 'delimiter=comma' );
		expect( exportConfig ).toContain( 'date_format=Y-m-d' );
	} );

	it( 'shows the server error', async () => {
		runExport.mockRejectedValue( new Error( 'Nope' ) );
		renderFlow();
		exportClick();
		expect( ( await screen.findAllByText( 'Nope' ) ).length ).toBeGreaterThan( 0 );
	} );

	it( 'falls back to a generic error when the server gave none', async () => {
		runExport.mockRejectedValue( new Error( '' ) );
		renderFlow();
		exportClick();
		expect( ( await screen.findAllByText( 'Export failed. Please try again.' ) ).length ).toBeGreaterThan( 0 );
	} );

	it( 'treats a missing url as a failure', async () => {
		runExport.mockResolvedValue( { url: '', notice: '' } );
		renderFlow();
		exportClick();
		expect( ( await screen.findAllByText( 'Export failed. Please try again.' ) ).length ).toBeGreaterThan( 0 );
		expect( window.location.href ).toBe( '' );
	} );

	it( 'redirects to the download url when done', async () => {
		runExport.mockResolvedValue( { url: 'http://x/file.csv', notice: '' } );
		const onClose = renderFlow();
		exportClick();
		await waitFor( () => expect( window.location.href ).toBe( 'http://x/file.csv' ) );
		expect( onClose ).toHaveBeenCalled();
	} );

	it( 'downloads and keeps the warning open when the server sends a notice', async () => {
		runExport.mockResolvedValue( { url: 'http://x/file.csv', notice: 'Fewer readers than expected.' } );
		const onClose = renderFlow();
		exportClick();
		// The notice also lands in the screen-reader live region, so the text appears twice.
		expect( ( await screen.findAllByText( 'Fewer readers than expected.' ) ).length ).toBeGreaterThan( 0 );
		expect( window.location.href ).toBe( 'http://x/file.csv' );
		expect( onClose ).not.toHaveBeenCalled();
		// The modal's own X button shares the name, so the footer Close makes two.
		expect( screen.getAllByRole( 'button', { name: 'Close' } ) ).toHaveLength( 2 );
	} );

	it( 'disables the form and shows progress while exporting', async () => {
		let onProgress;
		runExport.mockImplementation( options => {
			onProgress = options.onProgress;
			return new Promise( () => {} );
		} );
		renderFlow();
		exportClick();
		await waitFor( () => expect( runExport ).toHaveBeenCalled() );
		expect( screen.getByRole( 'button', { name: 'Export' } ) ).toBeDisabled();
		expect( screen.getByRole( 'button', { name: 'Cancel' } ) ).toBeDisabled();
		act( () => onProgress( 40 ) );
		expect( screen.getByText( 'Exporting… 40%' ) ).toBeInTheDocument();
	} );

	it( 'cannot be closed while exporting', async () => {
		runExport.mockReturnValue( new Promise( () => {} ) );
		const onClose = renderFlow();
		exportClick();
		await waitFor( () => expect( runExport ).toHaveBeenCalled() );
		fireEvent.keyDown( screen.getByRole( 'dialog' ), { key: 'Escape', code: 'Escape' } );
		expect( onClose ).not.toHaveBeenCalled();
	} );

	it( 'sends the custom date format', async () => {
		runExport.mockResolvedValue( { url: 'http://x/file.csv', notice: '' } );
		renderFlow();
		fireEvent.change( screen.getByLabelText( 'Date format' ), { target: { value: 'custom' } } );
		fireEvent.change( screen.getByLabelText( 'Custom date format' ), { target: { value: 'd.m.Y' } } );
		exportClick();
		await waitFor( () => expect( runExport ).toHaveBeenCalled() );
		const { exportConfig } = runExport.mock.calls[ 0 ][ 0 ];
		expect( exportConfig ).toContain( 'date_format=custom' );
		expect( exportConfig ).toContain( 'date_format_custom=d.m.Y' );
	} );
} );
