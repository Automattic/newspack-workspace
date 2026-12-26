import {
	Button,
	Card,
	CardBody,
	CardHeader,
	CheckboxControl,
	SelectControl,
	TextControl,
	TextareaControl,
	__experimentalToggleGroupControl as ToggleGroupControl, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalToggleGroupControlOption as ToggleGroupControlOption, // eslint-disable-line @wordpress/no-unsafe-wp-apis
	__experimentalVStack as VStack, // eslint-disable-line @wordpress/no-unsafe-wp-apis
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';

import type { ReactElement } from 'react';
import type { OptionsSchemaField } from './types';

interface OptionsSectionProps {
	title: string;
	description?: string;
	options?: Record< string, string | boolean >;
	schema?: OptionsSchemaField[];
	activeProvider: string;
	pendingValues: Record< string, string | boolean >;
	onChange: ( key: string, value: string | boolean ) => void;
	onSave: () => void;
	isDirty: boolean;
	isSaving: boolean;
	disabled: boolean;
}

export default function OptionsSection( {
	title,
	description,
	options,
	schema,
	activeProvider,
	pendingValues,
	onChange,
	onSave,
	isDirty,
	isSaving,
	disabled,
}: OptionsSectionProps ): ReactElement {
	const heading = title || __( 'Newsletter options', 'newspack-newsletters' );

	const resolveValue = ( key: string ): string | boolean | undefined => {
		if ( pendingValues && Object.prototype.hasOwnProperty.call( pendingValues, key ) ) {
			return pendingValues[ key ];
		}
		return options?.[ key ];
	};
	const resolveText = ( key: string ): string => {
		const value = resolveValue( key );
		return value === false || value === null || value === undefined ? '' : String( value );
	};

	return (
		<Card>
			<CardHeader>
				<h2>{ heading }</h2>
				<Button variant="primary" onClick={ onSave } disabled={ ! isDirty || isSaving } isBusy={ isSaving }>
					{ __( 'Save', 'newspack-newsletters' ) }
				</Button>
			</CardHeader>
			<CardBody>
				<VStack spacing={ 4 }>
					{ description && <p>{ description }</p> }
					{ ( schema || [] ).map( field => {
						if ( field.provider && field.provider !== activeProvider ) {
							return null;
						}
						if (
							field.show_if &&
							! Object.entries( field.show_if ).every( ( [ dependency, expected ] ) => resolveText( dependency ) === expected )
						) {
							return null;
						}
						const value = resolveValue( field.key );
						if ( field.type === 'toggle' ) {
							return (
								<ToggleGroupControl
									key={ field.key }
									label={ field.label }
									value={ resolveText( field.key ) || String( field.default ?? '' ) }
									help={ field.help || '' }
									onChange={ next => onChange( field.key, String( next ?? '' ) ) }
									disabled={ disabled }
									isBlock
									__nextHasNoMarginBottom
									__next40pxDefaultSize
								>
									{ ( field.options || [] ).map( option => (
										<ToggleGroupControlOption key={ option.value } label={ option.name } value={ option.value } />
									) ) }
								</ToggleGroupControl>
							);
						}
						if ( field.type === 'select' ) {
							return (
								<SelectControl
									key={ field.key }
									label={ field.label }
									value={ resolveText( field.key ) || String( field.default ?? '' ) }
									options={ ( field.options || [] ).map( option => ( { label: option.name, value: option.value } ) ) }
									help={ field.help || '' }
									onChange={ next => onChange( field.key, next ) }
									disabled={ disabled }
									__nextHasNoMarginBottom
									__next40pxDefaultSize
								/>
							);
						}
						if ( field.type === 'checkbox' ) {
							return (
								<CheckboxControl
									key={ field.key }
									label={ field.label }
									checked={ !! value }
									onChange={ next => onChange( field.key, next ) }
									disabled={ disabled }
									__nextHasNoMarginBottom
								/>
							);
						}
						if ( field.type === 'textarea' ) {
							return (
								<TextareaControl
									key={ field.key }
									label={ field.label }
									value={ ( value ?? '' ) as string }
									placeholder={ field.placeholder || '' }
									help={ field.help || '' }
									onChange={ next => onChange( field.key, next ) }
									disabled={ disabled }
									__nextHasNoMarginBottom
								/>
							);
						}
						return (
							<TextControl
								key={ field.key }
								label={ field.label }
								value={ ( value ?? '' ) as string }
								placeholder={ field.placeholder || '' }
								help={
									field.help && field.help_url ? (
										<a href={ field.help_url } target="_blank" rel="noreferrer noopener">
											{ field.help }
										</a>
									) : (
										field.help || ''
									)
								}
								onChange={ next => onChange( field.key, next ) }
								disabled={ disabled }
								__nextHasNoMarginBottom
								__next40pxDefaultSize
							/>
						);
					} ) }
				</VStack>
			</CardBody>
		</Card>
	);
}
