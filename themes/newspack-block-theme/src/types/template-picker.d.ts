declare global {
	interface Window {
		/**
		 * Template picker data, injected by Template_Picker::enqueue_assets()
		 * in includes/class-template-picker.php on the new post screen.
		 */
		newspackBlockThemeTemplatePicker?: {
			defaultTemplate: string;
			canSetDefault: boolean;
			optionName: string;
		};
	}
}

export {};
