export type ColorScheme = 'light' | 'dark';

/**
 * The theme's dark mode API. Its inline script in `<head>` adds it on pages that have a dark version.
 */
export interface NewspackDarkMode {
	get: () => ColorScheme;
	set: ( scheme: ColorScheme ) => void;
	system: () => void;
}

declare global {
	interface Window {
		newspackDarkMode?: NewspackDarkMode;
	}
}
