/**
 * WordPress dependencies
 */
import { CheckboxControl, RadioControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { Stack, Text } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import { JOBS, type Choice, type JobId, type Options, type Publishing } from './data';

const WRITES: JobId[] = [ 'build', 'custom' ];

/**
 * Pick a job for a connection, and for a job that writes, what it can change and what happens to its posts.
 * Offers only what the person asking may give, so nothing here can be refused on save.
 *
 * @param props          Component props.
 * @param props.value    The current choice.
 * @param props.options  What the person asking may give.
 * @param props.onChange Called with the new choice.
 * @param props.disabled Whether the choice is locked, as while saving.
 */
const JobPicker = ( {
	value,
	options,
	onChange,
	disabled = false,
}: {
	value: Choice;
	options: Options;
	onChange: ( next: Choice ) => void;
	disabled?: boolean;
} ) => {
	const set = ( patch: Partial< Choice > ) => onChange( { ...value, ...patch } );
	const publishing = [
		{ value: 'draft', label: __( 'Save them as drafts. A person publishes.', 'botcreds-agent-access' ) },
		{ value: 'pending', label: __( 'Send them to an editor for review.', 'botcreds-agent-access' ) },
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
				options={ options.jobs.map( job => ( { value: job, label: JOBS[ job ].title, description: JOBS[ job ].description } ) ) }
				onChange={ job => set( { job: job as JobId } ) }
			/>
			{ ! options.jobs.includes( 'revenue' ) && (
				<Text variant="body-md" render={ <p /> } className="newspack-ai__muted">
					{ __( 'Reporting on revenue and improving search titles are set up by an administrator.', 'botcreds-agent-access' ) }
				</Text>
			) }
			{ 'custom' === value.job && (
				<fieldset className="newspack-ai__fieldset">
					<legend>{ __( 'What it can change', 'botcreds-agent-access' ) }</legend>
					<Stack direction="column" gap="md">
						{ options.everything && (
							<CheckboxControl
								__nextHasNoMarginBottom
								label={ __( 'Everything its person can change', 'botcreds-agent-access' ) }
								help={ __( 'Includes settings and anything added to the site later.', 'botcreds-agent-access' ) }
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
