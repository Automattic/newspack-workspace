import { runExport } from './run-export';

const options = {
	ajaxUrl: '/admin-ajax.php',
	action: 'newspack_csv_export',
	nonce: 'abc',
	type: 'readers',
	listArgs: 'page=x',
	exportConfig: 'delimiter=%2C',
};

const reply = data => ( { json: () => Promise.resolve( data ) } );

describe( 'runExport', () => {
	beforeEach( () => {
		global.fetch = jest.fn();
	} );

	it( 'echoes the filename from step 2 on', async () => {
		global.fetch
			.mockResolvedValueOnce( reply( { success: true, data: { step: 2, percentage: 40, filename: 'newspack-readers-export-x.csv' } } ) )
			.mockResolvedValueOnce( reply( { success: true, data: { step: 'done', url: 'https://x/dl' } } ) );
		await runExport( options );
		const first = global.fetch.mock.calls[ 0 ][ 1 ].body;
		const second = global.fetch.mock.calls[ 1 ][ 1 ].body;
		expect( first.get( 'step' ) ).toBe( '1' );
		expect( first.has( 'filename' ) ).toBe( false );
		expect( second.get( 'step' ) ).toBe( '2' );
		expect( second.get( 'filename' ) ).toBe( 'newspack-readers-export-x.csv' );
		expect( second.get( 'security' ) ).toBe( 'abc' );
		expect( second.get( 'export' ) ).toBe( 'readers' );
	} );

	it( 'reports progress and resolves with the download url', async () => {
		const onProgress = jest.fn();
		global.fetch
			.mockResolvedValueOnce( reply( { success: true, data: { step: 2, percentage: 40, filename: 'f.csv' } } ) )
			.mockResolvedValueOnce( reply( { success: true, data: { step: 'done', url: 'https://x/dl' } } ) );
		const result = await runExport( { ...options, onProgress } );
		expect( onProgress ).toHaveBeenCalledWith( 40 );
		expect( result ).toEqual( { url: 'https://x/dl', notice: '' } );
	} );

	it( 'rejects with an empty message when a finished run has no download url', async () => {
		global.fetch.mockResolvedValueOnce( reply( { success: true, data: { step: 'done', url: '' } } ) );
		await expect( runExport( options ) ).rejects.toThrow( new Error( '' ) );
		global.fetch.mockResolvedValueOnce( reply( { success: true, data: { step: 'done' } } ) );
		await expect( runExport( options ) ).rejects.toThrow( new Error( '' ) );
	} );

	it( 'rejects with the server message', async () => {
		global.fetch.mockResolvedValueOnce( reply( { success: false, data: { message: 'Nope' } } ) );
		await expect( runExport( options ) ).rejects.toThrow( 'Nope' );
	} );
} );
