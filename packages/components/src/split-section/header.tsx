/**
 * WordPress dependencies
 */
import { useContext, useState } from '@wordpress/element';
import { Stack } from '@wordpress/ui';

/**
 * External dependencies
 */
import classnames from 'classnames';

/**
 * Internal dependencies
 */
import { PageHeaderHeightContext } from '../page/header-height';
import SectionHeader from '../section-header';
import type { SplitSectionHeaderProps } from './types';
import useIsSticky from './use-is-sticky';
import './style.scss';

export default function Header( { title, description, heading = 2, id, backNav, className, style, children, ...props }: SplitSectionHeaderProps ) {
	const [ element, setElement ] = useState< HTMLElement | null >( null );
	const pageHeaderHeight = useContext( PageHeaderHeightContext );
	const isSticky = useIsSticky( element, pageHeaderHeight );

	return (
		<Stack
			{ ...props }
			ref={ setElement }
			direction="column"
			gap="xl"
			className={ classnames( 'newspack-split-section__header', { 'newspack-split-section__header--is-sticky': isSticky }, className ) }
			style={ { ...style, '--newspack-split-section-page-header-height': `${ pageHeaderHeight }px` } as React.CSSProperties }
		>
			<SectionHeader heading={ heading } noMargin fullWidthText title={ title } description={ description } id={ id } backNav={ backNav } />
			{ children }
		</Stack>
	);
}
