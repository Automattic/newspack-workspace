/**
 * WordPress dependencies
 */
import { getBlockType } from '@wordpress/blocks';

/**
 * `template` is a real block setting that `InnerBlocks` reads, but
 * `@wordpress/blocks`' `BlockType` type omits it, so the registered block type
 * is read through this narrower shape.
 */
type LegacyTemplateBlockType = {
	template?: unknown;
};

/**
 * Before WP 7.2, InnerBlocks and useInnerBlocksProps only read the template from props.
 * Core List has a settings template from 7.2 on, so it marks support.
 * TODO: Remove once the plugin's minimum WordPress version is 7.2.
 *
 * @param name Block name.
 * @return InnerBlocks template props, empty on WP 7.2+.
 */
export const getLegacyTemplateProps = ( name: string ) => {
	if ( ( getBlockType( 'core/list' ) as LegacyTemplateBlockType | undefined )?.template ) {
		return {};
	}
	const { template } = getBlockType( name ) as LegacyTemplateBlockType;
	return { template };
};
