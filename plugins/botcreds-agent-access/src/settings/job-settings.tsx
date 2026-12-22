/**
 * WordPress dependencies
 */
import { BaseControl, CheckboxControl, Notice, RadioControl } from '@wordpress/components';
import { useEffect, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { EDITABLE_JOBS, type Choice, type Options, type Publishing } from './data';

export type JobSettingsProps = {
	value: Choice;
	options: Options;
	onChange: ( next: Choice ) => void;
	disabled?: boolean;
	showErrors?: boolean;
	attempt?: number;
};

/**
 * For a job that writes: what it can change, and what happens to its posts. Nothing for the others.
 * Offers only what the person asking may give.
 *
 * @param props            Component props.
 * @param props.value      The current choice.
 * @param props.options    What the person asking may give.
 * @param props.onChange   Called with the new choice.
 * @param props.disabled   Whether the choice is locked, as while saving.
 * @param props.showErrors Whether a save was tried, so a missing choice is pointed out.
 * @param props.attempt    Counts tried saves, so each one moves focus to the missing choice.
 */
const JobSettings = ( { value, options, onChange, disabled = false, showErrors = false, attempt = 0 }: JobSettingsProps ) => {
	const fieldset = useRef< HTMLFieldSetElement >( null );
	const noTypes = 'custom' === value.job && ! value.everything && ! value.types.length;
	// Point out the missing choice on each tried save, without pulling focus from a checkbox click.
	useEffect( () => {
		if ( showErrors && noTypes ) {
			fieldset.current?.focus();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ attempt ] );
	const set = ( patch: Partial< Choice > ) => onChange( { ...value, ...patch } );
	const publishing = [
		{ value: 'draft', label: __( 'Save it as a draft. A person publishes it.', 'botcreds-agent-access' ) },
		{
			value: 'pending',
			label: __( 'Send it for review. An editor publishes it.', 'botcreds-agent-access' ),
			description: __( 'The connection can add up to 10 items a day, uploads included.', 'botcreds-agent-access' ),
		},
		...( options.publish ? [ { value: 'allow', label: __( 'Publish it without review.', 'botcreds-agent-access' ) } ] : [] ),
	];
	const toggleType = ( type: string, on: boolean ) =>
		set( { types: on ? [ ...value.types, type ] : value.types.filter( current => current !== type ) } );

	if ( ! EDITABLE_JOBS.includes( value.job ) ) {
		return null;
	}

	return (
		<Stack direction="column" gap="xl">
			{ 'custom' === value.job && (
				<fieldset ref={ fieldset } tabIndex={ -1 } aria-describedby={ showErrors && noTypes ? 'newspack-ai-types-error' : undefined }>
					<BaseControl.VisualLabel as="legend">{ __( 'What it can change', 'botcreds-agent-access' ) }</BaseControl.VisualLabel>
					<Stack direction="column" gap="md">
						{ showErrors && noTypes && (
							<div id="newspack-ai-types-error">
								<Notice status="error" isDismissible={ false } spokenMessage="">
									{ __( 'Choose at least one thing it can change.', 'botcreds-agent-access' ) }
								</Notice>
							</div>
						) }
						{ options.everything && (
							<CheckboxControl
								__nextHasNoMarginBottom
								label={ __( 'Everything the account can change', 'botcreds-agent-access' ) }
								help={ __(
									'It can do anything the account can, now and later. That can include settings and the connection’s own access. Choose this only for an app you trust as much as the account’s owner.',
									'botcreds-agent-access'
								) }
								checked={ value.everything }
								disabled={ disabled }
								onChange={ everything => set( { everything } ) }
							/>
						) }
						{ ! value.everything &&
							options.types.map( type => (
								<CheckboxControl
									key={ type.value }
									__nextHasNoMarginBottom
									label={ type.label }
									checked={ value.types.includes( type.value ) }
									disabled={ disabled }
									onChange={ on => toggleType( type.value, on ) }
								/>
							) ) }
					</Stack>
				</fieldset>
			) }
			<RadioControl
				label={ __( 'When it writes a post', 'botcreds-agent-access' ) }
				help={ __( 'It can also edit posts that are already published. Those edits go live right away.', 'botcreds-agent-access' ) }
				selected={ value.publishing }
				disabled={ disabled }
				options={ publishing }
				onChange={ next => set( { publishing: next as Publishing } ) }
			/>
		</Stack>
	);
};

export default JobSettings;
