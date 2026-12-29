/** One step's response from the batched-export AJAX endpoint. */
interface ExportStepResponse {
	success: boolean;
	data?: {
		step: number | string;
		percentage?: number | string;
		filename?: string;
		url?: string;
		notice?: string;
		message?: string;
	};
}

export type RunExportOptions = {
	ajaxUrl: string;
	action: string;
	nonce: string;
	type: string;
	listArgs: string;
	exportConfig: string;
	onProgress?: ( percentage: number ) => void;
	/** Lets the caller stop the run: `signal` asks for it, and `action` is the AJAX action that deletes the run's files. */
	stop?: { signal: AbortSignal; action: string };
};

/**
 * Drive the batched export: one AJAX request per step until the server reports
 * `done`. Resolves with the download URL and the server's notice (empty unless
 * the exported set shrank mid-run).
 *
 * Rejects with an Error carrying the server's message. The message is empty
 * when the server sent none, the request itself failed, or the run finished
 * without a download URL, so callers can fall back to their own localized text.
 *
 * Aborting `stop.signal` ends the run with an AbortError once the step in flight
 * has answered or failed, even if that step finished the export. The step is
 * never cancelled: PHP would carry on without the browser and write the files
 * again after they were deleted, and step 1's answer is what names them.
 */
export async function runExport( options: RunExportOptions ): Promise< { url: string; notice: string } > {
	const { ajaxUrl, action, nonce, type, listArgs, exportConfig, onProgress, stop } = options;
	let step: number | string = 1;
	let filename: string | undefined;

	const post = ( body: URLSearchParams, keepalive = false ) => fetch( ajaxUrl, { method: 'POST', credentials: 'same-origin', body, keepalive } );

	// Has the server delete the run's files, and gives the error to end the run with.
	// Nothing waits for the delete: the run is over either way, a stalled request
	// would hold the caller up, and the daily sweep covers a failed one.
	const discardRun = () => {
		if ( stop && filename ) {
			post( new URLSearchParams( { action: stop.action, security: nonce, export: type, filename } ), true ).catch( () => {} );
		}
		return new DOMException( 'The export was stopped.', 'AbortError' );
	};

	for (;;) {
		if ( stop?.signal.aborted ) {
			throw discardRun();
		}
		const body = new URLSearchParams( {
			action,
			security: nonce,
			export: type,
			step: String( step ),
			list_args: listArgs,
			export_config: exportConfig,
		} );
		if ( filename ) {
			body.set( 'filename', filename );
		}
		let response: ExportStepResponse;
		try {
			const raw = await post( body );
			response = await raw.json();
		} catch {
			if ( stop?.signal.aborted ) {
				throw discardRun();
			}
			throw new Error( '' );
		}
		filename = response.data?.filename || filename;
		if ( stop?.signal.aborted ) {
			throw discardRun();
		}
		if ( ! response.success || ! response.data ) {
			throw new Error( ( response.data && response.data.message ) || '' );
		}
		const { data } = response;
		if ( 'done' === data.step ) {
			// A run with no file to download failed, whatever the server said.
			if ( ! data.url ) {
				throw new Error( '' );
			}
			return { url: data.url, notice: data.notice || '' };
		}
		if ( onProgress && undefined !== data.percentage ) {
			onProgress( Number( data.percentage ) );
		}
		step = data.step;
	}
}
