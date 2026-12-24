/**
 * Shell-wide values shared between the screens and `style.scss`.
 */

/**
 * Class every screen puts on its `EmptyState.Root`.
 *
 * `style.scss` keys `:has()` off it to cap the main region at 1006px. Omitting it
 * silently restores the full width.
 *
 * @type {string}
 */
export const EMPTY_STATE_CLASS = 'newspack-newsletters-admin__empty-state';
