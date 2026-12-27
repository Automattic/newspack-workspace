declare global {
	/**
	 * Printed before the `editor-script` handle by includes/class-dark-mode.php.
	 */
	interface NewspackBlockThemeDarkModeData {
		enabled?: boolean;
		optionEnabled?: boolean;
		isDarkBase?: boolean;
		palette?: Record< string, string >;
		lightPalette?: Record< string, string >;
		darkSlugs?: string[];
		css?: string;
		settingsUrl?: string;
	}

	interface Window {
		newspackBlockThemeDarkMode?: NewspackBlockThemeDarkModeData;
	}
}

export {};
