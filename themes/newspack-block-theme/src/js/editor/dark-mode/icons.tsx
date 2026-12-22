/**
 * WordPress dependencies
 */
import { SVG, Path } from '@wordpress/primitives';

export { shadow as sun } from '@wordpress/icons';

// Same shape as `moon` in packages/icons, which this theme does not depend on.
export const moon = (
	<SVG xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" style={ { fill: 'none' } } stroke="currentColor" strokeWidth="1.5">
		<Path d="M12 5.75A6.25 6.25 0 1 0 18.25 12A4.4194 4.4194 0 0 1 12 5.75Z" strokeLinejoin="round" />
	</SVG>
);
