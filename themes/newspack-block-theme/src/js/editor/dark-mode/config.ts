/**
 * What the page was loaded with. Printed by includes/class-dark-mode.php.
 */
export const getConfig = () => window.newspackBlockThemeDarkMode ?? {};

/**
 * Whether dark mode can be used here, now or once the palette gets a light
 * base. The setting can be on while a filter turns dark mode off, so that case
 * is told apart by the base.
 */
export const canHaveDarkMode = () => {
	const { enabled, optionEnabled, isDarkBase } = getConfig();
	return !! enabled || ( !! optionEnabled && !! isDarkBase );
};
