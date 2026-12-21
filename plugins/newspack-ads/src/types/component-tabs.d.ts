/**
 * `@10up/component-tabs` ships no types. Ambient declaration (this file has no
 * top-level import/export, so it stays a script and supplies the module's types
 * rather than augmenting the untyped package). The media-kit frontend constructs
 * a `Tabs` instance over a selector with an options object.
 */
declare module '@10up/component-tabs' {
	export class Tabs {
		constructor( selector?: string | Element, options?: Record< string, unknown > );
	}
}
