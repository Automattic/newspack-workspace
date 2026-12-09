/**
 * The subset of newspack-plugin's `window.newspackUI` this script uses.
 */
interface NewspackUIGlobal {
	notices?: {
		createNotice?: ( message: string, type?: string ) => unknown;
	};
}

interface Window {
	newspackUI?: NewspackUIGlobal;
}
