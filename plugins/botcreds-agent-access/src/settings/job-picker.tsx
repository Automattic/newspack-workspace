/**
 * WordPress dependencies
 */
import { CheckboxControl, RadioControl } from '@wordpress/components';
import { useEffect, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Stack, Text } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { JOBS, type Choice, type JobId, type Options, type Publishing } from './data';

const WRITES: JobId[] = [ 'build', 'custom' ];

/**
 * Pick a job for a connection, and for a job that writes, what it can change and what happens to its posts.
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
const JobPicker = ( {
	value,
	options,
	onChange,
	disabled = false,
	showErrors = false,
	attempt = 0,
}: {
	value: Choice;
	options: Options;
	onChange: ( next: Choice ) => void;
	disabled?: boolean;
	showErrors?: boolean;
	attempt?: number;
} ) => {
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
		{ value: 'draft', label: __( 'Save them as drafts. A person publishes.', 'botcreds-agent-access' ) },
		{ value: 'pending', label: __( 'Send them for review. An editor publishes.', 'botcreds-agent-access' ) },
		...( options.publish ? [ { value: 'allow', label: __( 'Publish them on its own.', 'botcreds-agent-access' ) } ] : [] ),
	];
	const toggleType = ( type: string, on: boolean ) =>
		set( { types: on ? [ ...value.types, type ] : value.types.filter( current => current !== type ) } );

	return (
		<Stack direction="column" gap="xl">
			<RadioControl
				label={ __( 'Its job', 'botcreds-agent-access' ) }
				selected={ value.job }
				disabled={ disabled }
				help={ __( 'Every job can also read your site.', 'botcreds-agent-access' ) }
				options={ options.jobs.map( job => ( { value: job, label: JOBS[ job ].title, description: JOBS[ job ].description } ) ) }
				onChange={ job => set( { job: job as JobId } ) }
			/>
			{ ! options.jobs.includes( value.job ) && (
				<Text variant="body-md" render={ <p /> } className="newspack-ai__muted">
					{ sprintf(
						/* translators: %s: a job, such as Report on revenue. */
						__( 'Its job now is “%s”, which you can’t give it here. You can pick a different one.', 'botcreds-agent-access' ),
						JOBS[ value.job ].title
					) }
				</Text>
			) }
			{ /* Search titles is missing only when this person can't give it, which is also when revenue is missing. */ }
			{ ! options.jobs.includes( 'titles' ) && (
				<Text variant="body-md" render={ <p /> } className="newspack-ai__muted">
					{ options.publish
						? __( 'Reporting on revenue and improving search titles are set up by another administrator.', 'botcreds-agent-access' )
						: __( 'Reporting on revenue and improving search titles are set up by an administrator.', 'botcreds-agent-access' ) }
				</Text>
			) }
			{ 'custom' === value.job && (
				<fieldset
					ref={ fieldset }
					tabIndex={ -1 }
					className="newspack-ai__fieldset"
					aria-describedby={ showErrors && noTypes ? 'newspack-ai-types-error' : undefined }
				>
					<legend>{ __( 'What it can change', 'botcreds-agent-access' ) }</legend>
					{ showErrors && noTypes && (
						<Text variant="body-md" render={ <p id="newspack-ai-types-error" /> } className="newspack-ai__error">
							{ __( 'Choose at least one thing it can change.', 'botcreds-agent-access' ) }
						</Text>
					) }
					<Stack direction="column" gap="md">
						{ options.everything && (
							<CheckboxControl
								__nextHasNoMarginBottom
								label={ __( 'Everything its person can change', 'botcreds-agent-access' ) }
								help={ __(
									'It can do anything its person can, including settings, anything added to the site later, and its own access. Give this only to an app you trust as much as that person.',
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
			{ WRITES.includes( value.job ) && (
				<RadioControl
					label={ __( 'Its posts', 'botcreds-agent-access' ) }
					selected={ value.publishing }
					disabled={ disabled }
					options={ publishing }
					onChange={ next => set( { publishing: next as Publishing } ) }
				/>
			) }
		</Stack>
	);
};

export default JobPicker;
