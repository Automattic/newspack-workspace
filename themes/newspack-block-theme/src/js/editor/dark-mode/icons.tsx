/**
 * WordPress dependencies
 */
import { SVG, Path } from '@wordpress/primitives';

export const sun = (
	<SVG xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" style={ { fill: 'none' } } stroke="currentColor" strokeWidth="1.5">
		<Path d="M12 8.25a3.75 3.75 0 1 0 0 7.5 3.75 3.75 0 0 0 0-7.5ZM12 3.5v2M12 18.5v2M3.5 12h2M18.5 12h2M6 6l1.4 1.4M16.6 16.6 18 18M6 18l1.4-1.4M16.6 7.4 18 6" />
	</SVG>
);

// Same shape as `moon` in packages/icons, which this theme does not depend on.
export const moon = (
	<SVG xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" style={ { fill: 'none' } } stroke="currentColor" strokeWidth="1.5">
		<Path d="M12 5.75A6.25 6.25 0 1 0 18.25 12A4.4194 4.4194 0 0 1 12 5.75Z" strokeLinejoin="round" />
	</SVG>
);
