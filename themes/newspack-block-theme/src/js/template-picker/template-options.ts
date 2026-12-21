/**
 * WordPress dependencies
 */
import type { Block } from '@wordpress/blocks';
import { decodeEntities } from '@wordpress/html-entities';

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

export interface TemplateRecord {
	slug: string;
	is_custom?: boolean;
	title?: { rendered?: string; raw?: string };
	content?: { raw?: string } | string;
}

const getContent = ( template: TemplateRecord ) => ( typeof template.content === 'string' ? template.content : template.content?.raw || '' );

const getTitle = ( template: TemplateRecord ) => decodeEntities( template.title?.rendered || template.title?.raw || template.slug );

/**
 * Build the picker's options: the default template, then every custom template
 * by title. A custom template made in the Site Editor has no content until it
 * is edited, and is still listed, as Newspack's Default Template setting does.
 *
 * @param templates       Templates available to the post type.
 * @param parts           Template parts, for the previews.
 * @param defaultTemplate The post type's default template, if it has one.
 * @return The options.
 */
export function buildTemplateOptions(
	templates: TemplateRecord[],
	parts: TemplateRecord[],
	defaultTemplate: TemplateRecord | undefined
): TemplateOption[] {
	const partsBySlug = Object.fromEntries( parts.map( part => [ part.slug, getContent( part ) ] ) );
	const toOption = ( id: string, template: TemplateRecord ) => ( {
		id,
		title: getTitle( template ),
		blocks: getPreviewBlocks( getContent( template ), partsBySlug ),
	} );
	const custom = templates
		.filter( template => template.is_custom )
		.map( template => toOption( template.slug, template ) )
		.sort( ( a, b ) => a.title.localeCompare( b.title ) );
	return defaultTemplate ? [ toOption( '', defaultTemplate ), ...custom ] : custom;
}
