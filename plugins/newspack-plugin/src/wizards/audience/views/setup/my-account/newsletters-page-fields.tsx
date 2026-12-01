/**
 * WordPress dependencies
 */
import {
	SelectControl,
	TextareaControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControl as ToggleGroupControl,
	// eslint-disable-next-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption,
} from '@wordpress/components';

/**
 * Internal dependencies
 */
import { TextControl } from '../../../../../../packages/components/src';
import type { NewslettersSetting } from '../../../../newsletters/types';

type NewslettersPageFieldsProps = {
	settings: NewslettersSetting[];
	values: Record< string, string >;
	onChange: ( key: string, value: string ) => void;
	disabled?: boolean;
};

/**
 * The Newsletters page settings, rendered from the metadata Newspack Newsletters
 * registers in its `my_account` settings group.
 */
const NewslettersPageFields = ( { settings, values, onChange, disabled }: NewslettersPageFieldsProps ) => (
	<>
		{ settings.map( setting => {
			const isShown = Object.entries( setting.show_if || {} ).every( ( [ dependency, expected ] ) => values[ dependency ] === expected );
			if ( ! isShown ) {
				return null;
			}
			const value = values[ setting.key ] ?? '';
			const change = ( next: string ) => onChange( setting.key, next );
			switch ( setting.type ) {
				case 'toggle':
					return (
						<ToggleGroupControl
							key={ setting.key }
							label={ setting.description || '' }
							value={ value }
							help={ setting.help }
							onChange={ next => change( String( next ?? '' ) ) }
							disabled={ disabled }
							isBlock
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						>
							{ ( setting.options || [] ).map( option => (
								<ToggleGroupControlOption key={ option.value } label={ option.name } value={ option.value } />
							) ) }
						</ToggleGroupControl>
					);
				case 'select':
					return (
						<SelectControl
							key={ setting.key }
							label={ setting.description }
							value={ value }
							options={ ( setting.options || [] ).map( option => ( { label: option.name, value: option.value } ) ) }
							help={ setting.help }
							onChange={ change }
							disabled={ disabled }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					);
				case 'textarea':
					return (
						<TextareaControl
							key={ setting.key }
							label={ setting.description }
							value={ value }
							placeholder={ setting.placeholder }
							help={ setting.help }
							onChange={ change }
							disabled={ disabled }
							rows={ 3 }
							__nextHasNoMarginBottom
						/>
					);
				default:
					return (
						<TextControl
							key={ setting.key }
							label={ setting.description }
							value={ value }
							placeholder={ setting.placeholder }
							help={ setting.help }
							onChange={ change }
							disabled={ disabled }
							withMargin={ false }
							__next40pxDefaultSize
							__nextHasNoMarginBottom
						/>
					);
			}
		} ) }
	</>
);

export default NewslettersPageFields;
