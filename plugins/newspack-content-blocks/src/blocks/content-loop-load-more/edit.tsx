/**
 * WordPress dependencies
 */
import { useBlockProps, useInnerBlocksProps } from '@wordpress/block-editor';
import { useMemo } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { getLoadMoreTemplate } from './template';

const Edit = () => {
	const template = useMemo( () => getLoadMoreTemplate(), [] );
	const innerBlocksProps = useInnerBlocksProps( useBlockProps(), { template: template as never, templateLock: 'all' } );
	return <div { ...innerBlocksProps } />;
};

export default Edit;
