"use client"

import type { MouseEvent } from 'react';
import { Button } from '@/components/ui/button';
import { MoonIcon, SunIcon } from '@/lib/newspack-ui-icons';
import { DARK_MODE } from '@/lib/site';
import { applyTheme, useTheme, type Theme } from '@/lib/theme';
import { cn } from '@/lib/utils';

export type ThemeToggleHandler = ( next: Theme, event: MouseEvent< HTMLButtonElement > ) => void;

/**
 * The light and dark switch, from the mobile menu breakpoint up. Renders nothing when
 * `DARK_MODE` is off. It shows the icon of the theme a press switches to, picked in CSS
 * because the server can't know the theme.
 *
 * - `onToggle`: runs in place of `applyTheme( next )`, so the site can apply the theme its own
 *   way, such as inside a view transition. `event.detail` is 0 when the press came from the
 *   keyboard.
 */
export function ThemeToggle( { className, onToggle }: { className?: string; onToggle?: ThemeToggleHandler } ) {
	const dark = useTheme() === 'dark';
	if ( ! DARK_MODE ) {
		return null;
	}
	return (
		<Button
			type="button"
			variant="ghost"
			size="icon-sm"
			className={ cn( 'max-md:hidden', className ) }
			onClick={ ( event ) => {
				const next = dark ? 'light' : 'dark';
				if ( onToggle ) {
					onToggle( next, event );
				} else {
					applyTheme( next );
				}
			} }
		>
			<MoonIcon className="dark:hidden" />
			<SunIcon className="not-dark:hidden" />
			<span className="sr-only">{ dark ? 'Switch to light mode' : 'Switch to dark mode' }</span>
		</Button>
	);
}
