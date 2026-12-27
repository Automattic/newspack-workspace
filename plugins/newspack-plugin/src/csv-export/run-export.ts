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
};

/**
 * Drive the batched export: one AJAX request per step until the server reports
 * `done`. Resolves with the download URL and the server's notice (empty unless
 * the exported set shrank mid-run).
 *
 * Rejects with an Error carrying the server's message. The message is empty
 * when the server sent none, the request itself failed, or the run finished
 * without a download URL, so callers can fall back to their own localized text.
 */
export async function runExport( options: RunExportOptions ): Promise< { url: string; notice: string } > {
	const { ajaxUrl, action, nonce, type, listArgs, exportConfig, onProgress } = options;
	let step: number | string = 1;
	let filename: string | undefined;

	for (;;) {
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
			const raw = await fetch( ajaxUrl, { method: 'POST', credentials: 'same-origin', body } );
			response = await raw.json();
		} catch {
			throw new Error( '' );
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
		filename = data.filename;
	}
}
