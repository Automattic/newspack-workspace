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

	describe( 'when stopped', () => {
		const stepTwo = { success: true, data: { step: 2, percentage: 40, filename: 'f.csv' } };
		const done = { success: true, data: { step: 'done', url: 'https://x/dl', filename: 'f.csv' } };

		// Stops the run while the last of the given steps is in flight.
		const stopDuring = async ( ...steps ) => {
			const controller = new AbortController();
			const onProgress = jest.fn();
			steps.forEach( ( step, index ) =>
				global.fetch.mockImplementationOnce( async () => {
					if ( index === steps.length - 1 ) {
						controller.abort();
					}
					if ( step instanceof Error ) {
						throw step;
					}
					return reply( step );
				} )
			);
			global.fetch.mockResolvedValue( reply( { success: true } ) );
			await expect( runExport( { ...options, onProgress, stop: { signal: controller.signal, action: 'stop_action' } } ) ).rejects.toMatchObject(
				{
					name: 'AbortError',
				}
			);
			const cleanups = global.fetch.mock.calls.slice( steps.length ).map( ( [ , { body } ] ) => Object.fromEntries( body ) );
			return { cleanups, onProgress };
		};
		const cleanup = { action: 'stop_action', security: 'abc', export: 'readers', filename: 'f.csv' };

		it( 'takes no further step, and has the server delete the files the first step named', async () => {
			const { cleanups, onProgress } = await stopDuring( stepTwo );
			expect( cleanups ).toEqual( [ cleanup ] );
			expect( onProgress ).not.toHaveBeenCalled();
		} );

		it( 'sends nothing when already stopped', async () => {
			const signal = AbortSignal.abort();
			await expect( runExport( { ...options, stop: { signal, action: 'stop_action' } } ) ).rejects.toMatchObject( { name: 'AbortError' } );
			expect( global.fetch ).not.toHaveBeenCalled();
		} );

		it( 'ends without waiting for the delete, so a stalled request holds nothing up', async () => {
			const controller = new AbortController();
			global.fetch.mockImplementationOnce( async () => {
				controller.abort();
				return reply( stepTwo );
			} );
			global.fetch.mockReturnValueOnce( new Promise( () => {} ) );
			await expect( runExport( { ...options, stop: { signal: controller.signal, action: 'stop_action' } } ) ).rejects.toMatchObject( {
				name: 'AbortError',
			} );
			expect( global.fetch ).toHaveBeenCalledTimes( 2 );
		} );

		it( 'discards an export that finished while it was being stopped', async () => {
			const { cleanups } = await stopDuring( done );
			expect( cleanups ).toEqual( [ cleanup ] );
		} );

		it( 'still deletes the files when the step in flight fails', async () => {
			const { cleanups } = await stopDuring( stepTwo, new Error( 'offline' ) );
			expect( cleanups ).toEqual( [ cleanup ] );
		} );
	} );
} );
