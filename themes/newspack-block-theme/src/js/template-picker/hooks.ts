/**
 * WordPress dependencies
 */
import { store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { useMemo } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { store as preferencesStore } from '@wordpress/preferences';
import type { Block } from '@wordpress/blocks';

/**
 * Internal dependencies
 */
import { getPreviewBlocks } from './preview-blocks';

export interface TemplateOption {
	/** Template slug, or an empty string for the post type's default template. */
	id: string;
	title: string;
	blocks: Block[];
}

interface TemplateRecord {
	slug: string;
	is_custom?: boolean;
	title?: { rendered?: string; raw?: string };
	content?: { raw?: string } | string;
}

interface PatternRecord {
	blockTypes?: string[];
	postTypes?: string[];
}

// The stores' shipped selector types do not cover every selector used here, so
// they are read through these narrow shapes at the store boundary.
interface CoreSelectors {
	getEntityRecords: ( kind: string, name: string, query: Record< string, unknown > ) => TemplateRecord[] | null;
	getEntityRecord: ( kind: string, name: string, key: string ) => TemplateRecord | undefined;
	getDefaultTemplateId: ( query: { slug: string } ) => string | undefined;
	getBlockPatterns: () => PatternRecord[];
	hasFinishedResolution: ( selector: string, args?: unknown[] ) => boolean;
}

interface EditorSelectors {
	getCurrentPostType: () => string;
	isEditedPostNew: () => boolean;
	getEditedPostAttribute: ( attribute: string ) => unknown;
}

interface PreferencesSelectors {
	get: ( scope: string, name: string ) => unknown;
}

export const selectCore = ( select: ( store: unknown ) => unknown ) => select( coreStore ) as CoreSelectors;
export const selectEditor = ( select: ( store: unknown ) => unknown ) => select( editorStore ) as EditorSelectors;

const getContent = ( template: TemplateRecord ) => ( typeof template.content === 'string' ? template.content : template.content?.raw || '' );

const getTitle = ( template: TemplateRecord ) => decodeEntities( template.title?.rendered || template.title?.raw || template.slug );

/**
 * The post type's default template followed by its custom templates.
 *
 * @param postType Post type of the post being edited.
 * @return The options, or null while the templates load.
 */
export function useTemplateOptions( postType: string ): TemplateOption[] | null {
	const { templates, parts, defaultTemplate, isResolved } = useSelect(
		select => {
			const core = selectCore( select );
			const query = { per_page: -1, post_type: postType };
			const defaultQuery = { slug: postType === 'page' ? 'page' : `single-${ postType }` };
			const records = core.getEntityRecords( 'postType', 'wp_template', query );
			const defaultId = core.getDefaultTemplateId( defaultQuery );
			const hasDefaultId = core.hasFinishedResolution( 'getDefaultTemplateId', [ defaultQuery ] );
			const defaultRecord = defaultId ? core.getEntityRecord( 'postType', 'wp_template', defaultId ) : undefined;
			const partRecords = core.getEntityRecords( 'postType', 'wp_template_part', { per_page: -1 } );
			return {
				templates: records,
				parts: partRecords,
				defaultTemplate: defaultRecord,
				isResolved: records !== null && partRecords !== null && hasDefaultId && ( ! defaultId || defaultRecord !== undefined ),
			};
		},
		[ postType ]
	);

	return useMemo( () => {
		if ( ! isResolved || ! templates ) {
			return null;
		}
		const partsBySlug = Object.fromEntries( ( parts || [] ).map( part => [ part.slug, getContent( part ) ] ) );
		const toOption = ( id: string, template: TemplateRecord ) => ( {
			id,
			title: getTitle( template ),
			blocks: getPreviewBlocks( getContent( template ), partsBySlug ),
		} );
		const custom = templates
			.filter( template => template.is_custom && getContent( template ) )
			.map( template => toOption( template.slug, template ) )
			.sort( ( a, b ) => a.title.localeCompare( b.title ) );
		return defaultTemplate ? [ toOption( '', defaultTemplate ), ...custom ] : custom;
	}, [ isResolved, templates, parts, defaultTemplate ] );
}

/**
 * Whether core's "Choose a pattern" modal opens for this new post, mirroring the
 * conditions in the editor's StartPageOptions component.
 *
 * @param postType Post type of the post being edited.
 * @return The answer, or undefined while patterns load.
 */
/**
 * Whether the editor's welcome guide is showing. It opens for new users and
 * closes once dismissed, which updates this preference.
 *
 * @return The answer.
 */
export function useWelcomeGuideIsOpen(): boolean {
	return useSelect( select => Boolean( ( select( preferencesStore ) as PreferencesSelectors ).get( 'core/edit-post', 'welcomeGuide' ) ), [] );
}

export function useStartPatternModalOpens( postType: string ): boolean | undefined {
	return useSelect(
		select => {
			const isEnabled = ( select( preferencesStore ) as PreferencesSelectors ).get( 'core', 'enableChoosePatternModal' );
			if ( ! isEnabled ) {
				return false;
			}
			const core = selectCore( select );
			if ( ! core.hasFinishedResolution( 'getBlockPatterns' ) ) {
				core.getBlockPatterns();
				return undefined;
			}
			return ( core.getBlockPatterns() || [] ).some(
				pattern =>
					pattern.blockTypes?.includes( 'core/post-content' ) &&
					( ( postType === 'page' && ! pattern.postTypes ) || pattern.postTypes?.includes( postType ) )
			);
		},
		[ postType ]
	);
}
