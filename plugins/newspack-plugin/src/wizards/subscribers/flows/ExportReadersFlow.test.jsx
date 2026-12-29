/**
 * ExportReadersFlow: the filters sent to the export, error and completion handling.
 */
import { render, screen, fireEvent, waitFor, act } from '@testing-library/react';
import { speak } from '@wordpress/a11y';

import ExportReadersFlow from './ExportReadersFlow';
import { runExport } from '../../../csv-export/run-export';

jest.mock( '../../../csv-export/run-export', () => ( { runExport: jest.fn() } ) );
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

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
		speak.mockClear();
		window.newspackSubscribers = {
			canExport: true,
			export: {
				ajaxUrl: '/ajax',
				action: 'export_action',
				stopAction: 'stop_action',
				nonce: 'abc',
				maxCustomDateFormatLength: 20,
				delimiters: { comma: 'Comma', tab: 'Tab' },
				dateFormats: { 'Y-m-d': '2026-01-02 (Y-m-d)' },
				printProducts: { hasAny: true, unmarked: { items: [], total: 0 } },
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
		expect( exportConfig ).not.toContain( 'print_only' );
		expect( screen.queryByText( /Includes print delivery” yet/ ) ).not.toBeInTheDocument();
		expect( screen.getByRole( 'checkbox', { name: 'Print subscriptions only' } ) ).toHaveAccessibleDescription(
			'Print rows come from subscription products marked “Includes print delivery”.'
		);
	} );

	it( 'sends print_only and shows the unmarked-products notice', async () => {
		window.newspackSubscribers.export.printProducts = {
			hasAny: false,
			unmarked: {
				// Product names reach the client as WordPress stores them, entities and all.
				items: [ { id: 12, name: 'Print &amp; Digital', editUrl: 'http://x/wp-admin/post.php?post=12&action=edit' } ],
				total: 3,
			},
		};
		runExport.mockResolvedValue( { url: 'http://x/file.csv', notice: '' } );
		renderFlow();
		expect(
			screen.getByText(
				'No subscription product is marked “Includes print delivery” yet, so “Print subscriptions only” exports an empty file.'
			)
		).toBeInTheDocument();
		expect( screen.getByText( 'These subscription products ship but aren’t marked:' ) ).toBeInTheDocument();
		expect( screen.getByRole( 'link', { name: 'Print & Digital' } ) ).toHaveAttribute( 'href', 'http://x/wp-admin/post.php?post=12&action=edit' );
		expect( screen.getByText( 'and 2 more' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Print rows come from subscription products marked “Includes print delivery”.' ) ).toBeInTheDocument();
		// A screen reader hears the warning with the option, not only on reaching the notice.
		expect( screen.getByRole( 'checkbox', { name: 'Print subscriptions only' } ) ).toHaveAccessibleDescription(
			'Print rows come from subscription products marked “Includes print delivery”. No subscription product is marked “Includes print delivery” yet, so “Print subscriptions only” exports an empty file.'
		);

		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Print subscriptions only' } ) );
		exportClick();
		await waitFor( () => expect( runExport ).toHaveBeenCalled() );
		expect( runExport.mock.calls[ 0 ][ 0 ].exportConfig ).toContain( 'print_only=1' );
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

	it( 'redirects to the download url when done', async () => {
		runExport.mockResolvedValue( { url: 'http://x/file.csv', notice: '' } );
		const onClose = renderFlow();
		exportClick();
		await waitFor( () => expect( window.location.href ).toBe( 'http://x/file.csv' ) );
		expect( onClose ).toHaveBeenCalled();
		expect( speak ).toHaveBeenLastCalledWith( 'Export complete, downloading…' );
	} );

	it( 'downloads and keeps the warning open when the server sends a notice', async () => {
		runExport.mockResolvedValue( { url: 'http://x/file.csv', notice: 'Fewer readers than expected.' } );
		const onClose = renderFlow();
		exportClick();
		expect( await screen.findByText( 'Fewer readers than expected.' ) ).toBeInTheDocument();
		expect( window.location.href ).toBe( 'http://x/file.csv' );
		expect( onClose ).not.toHaveBeenCalled();
		// The modal's own X button shares the name, so the footer Close makes two.
		expect( screen.getAllByRole( 'button', { name: 'Close' } ) ).toHaveLength( 2 );
	} );

	it( 'moves focus to the notice, which stays silent, when it replaces Export', async () => {
		runExport.mockResolvedValue( { url: 'http://x/file.csv', notice: 'Fewer readers than expected.' } );
		// As the Readers screen mounts it: a legacy root commits the notice and the run's end separately.
		render( <ExportReadersFlow view={ VIEW } total={ 1234 } onClose={ jest.fn() } />, { legacyRoot: true } );
		screen.getByRole( 'button', { name: 'Export' } ).focus();
		exportClick();
		const notice = await screen.findByRole( 'group', { name: 'Export notice' } );
		await waitFor( () => expect( notice ).toHaveFocus() );
		expect( notice ).toHaveTextContent( 'Fewer readers than expected.' );
		// Focus reads it out, so a spoken copy would only cut across it.
		expect( speak.mock.calls.map( ( [ message ] ) => message ) ).not.toContain( 'Fewer readers than expected.' );
	} );

	it( 'disables the form and shows progress while exporting', async () => {
		let onProgress;
		runExport.mockImplementation( options => {
			onProgress = options.onProgress;
			return new Promise( () => {} );
		} );
		renderFlow();
		const exportButton = screen.getByRole( 'button', { name: 'Export' } );
		exportButton.focus();
		exportClick();
		await waitFor( () => expect( runExport ).toHaveBeenCalled() );
		// Still focusable, so focus stays on the button while it can't be used.
		expect( exportButton ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( exportButton ).not.toHaveAttribute( 'disabled' );
		expect( exportButton ).toHaveFocus();
		exportClick();
		expect( runExport ).toHaveBeenCalledTimes( 1 );
		expect( screen.queryByRole( 'button', { name: 'Cancel' } ) ).not.toBeInTheDocument();
		act( () => onProgress( 40 ) );
		expect( screen.getByText( 'Exporting… 40%' ) ).toBeInTheDocument();
	} );

	it( 'returns to its options when stopped, and can start again', async () => {
		let endRun;
		runExport.mockImplementation( () => new Promise( ( resolve, reject ) => ( endRun = reject ) ) );
		const onClose = renderFlow();
		fireEvent.change( screen.getByLabelText( 'Separate fields by' ), { target: { value: 'tab' } } );
		exportClick();
		const stopButton = screen.getByRole( 'button', { name: 'Stop' } );
		const { signal, action } = runExport.mock.calls[ 0 ][ 0 ].stop;
		expect( action ).toBe( 'stop_action' );
		expect( signal.aborted ).toBe( false );

		stopButton.focus();
		fireEvent.click( stopButton );
		expect( signal.aborted ).toBe( true );
		// The step in flight still has to answer, so the dialog waits for it.
		expect( screen.getByText( 'Stopping…' ) ).toBeInTheDocument();
		expect( stopButton ).toHaveAttribute( 'aria-disabled', 'true' );

		await act( async () => endRun( new DOMException( 'The export was stopped.', 'AbortError' ) ) );
		expect( screen.getAllByText( 'Export stopped. Nothing was downloaded.' ).length ).toBeGreaterThan( 0 );
		expect( screen.queryByText( 'The export was stopped.' ) ).not.toBeInTheDocument();
		expect( window.location.href ).toBe( '' );
		expect( onClose ).not.toHaveBeenCalled();
		expect( screen.getByRole( 'button', { name: 'Cancel' } ) ).toHaveFocus();
		expect( screen.getByLabelText( 'Separate fields by' ) ).toBeEnabled();
		expect( screen.getByLabelText( 'Separate fields by' ) ).toHaveValue( 'tab' );

		exportClick();
		expect( runExport ).toHaveBeenCalledTimes( 2 );
		expect( runExport.mock.calls[ 1 ][ 0 ].stop.signal.aborted ).toBe( false );
		expect( screen.queryByText( 'Export stopped. Nothing was downloaded.' ) ).not.toBeInTheDocument();
	} );

	it( 'announces progress at the start and every quarter, not every step', async () => {
		let onProgress;
		runExport.mockImplementation( options => {
			onProgress = options.onProgress;
			return new Promise( () => {} );
		} );
		renderFlow();
		exportClick();
		await waitFor( () => expect( runExport ).toHaveBeenCalled() );
		[ 10, 20, 30, 45, 55, 60 ].forEach( value => act( () => onProgress( value ) ) );
		expect( screen.getByText( 'Exporting… 60%' ) ).toBeInTheDocument();
		const spoken = speak.mock.calls.map( ( [ message ] ) => message );
		expect( spoken ).toEqual( [ 'Exporting… 0%', 'Exporting… 30%', 'Exporting… 55%' ] );
	} );

	it( 'cannot be closed while exporting', async () => {
		runExport.mockReturnValue( new Promise( () => {} ) );
		const onClose = renderFlow();
		expect( screen.getByRole( 'button', { name: 'Close' } ) ).toBeInTheDocument();
		exportClick();
		await waitFor( () => expect( runExport ).toHaveBeenCalled() );
		fireEvent.keyDown( screen.getByRole( 'dialog' ), { key: 'Escape', code: 'Escape' } );
		expect( onClose ).not.toHaveBeenCalled();
		// Nor does Escape start the modal's exit animation, only for it to snap back.
		expect( document.querySelector( '.components-modal__screen-overlay' ) ).not.toHaveClass( 'is-animating-out' );
		// No X button that would do nothing.
		expect( screen.queryByRole( 'button', { name: 'Close' } ) ).not.toBeInTheDocument();
	} );

	it( 'keeps Export disabled until a custom date format is typed', () => {
		renderFlow();
		fireEvent.change( screen.getByLabelText( 'Date format' ), { target: { value: 'custom' } } );
		expect( screen.getByLabelText( 'Custom date format' ) ).toBeRequired();
		expect( screen.getByRole( 'button', { name: 'Export' } ) ).toHaveAttribute( 'aria-disabled', 'true' );
		exportClick();
		expect( runExport ).not.toHaveBeenCalled();
		fireEvent.change( screen.getByLabelText( 'Custom date format' ), { target: { value: '   ' } } );
		expect( screen.getByRole( 'button', { name: 'Export' } ) ).toHaveAttribute( 'aria-disabled', 'true' );
		fireEvent.change( screen.getByLabelText( 'Custom date format' ), { target: { value: 'd.m.Y' } } );
		expect( screen.getByRole( 'button', { name: 'Export' } ) ).not.toHaveAttribute( 'aria-disabled' );
	} );

	it( 'sends the custom date format', async () => {
		runExport.mockResolvedValue( { url: 'http://x/file.csv', notice: '' } );
		renderFlow();
		expect( screen.getByRole( 'option', { name: 'Custom…' } ) ).toHaveValue( 'custom' );
		fireEvent.change( screen.getByLabelText( 'Date format' ), { target: { value: 'custom' } } );
		fireEvent.change( screen.getByLabelText( 'Custom date format' ), { target: { value: 'd.m.Y' } } );
		exportClick();
		await waitFor( () => expect( runExport ).toHaveBeenCalled() );
		const { exportConfig } = runExport.mock.calls[ 0 ][ 0 ];
		expect( exportConfig ).toContain( 'date_format=custom' );
		expect( exportConfig ).toContain( 'date_format_custom=d.m.Y' );
	} );
} );
