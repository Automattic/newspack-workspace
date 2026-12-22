/**
 * WordPress dependencies
 */
import { Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { Stack, Text } from '@wordpress/ui';

/**
 * External dependencies
 */
import { CardSettingsGroup } from 'newspack-components';

/**
 * Internal dependencies
 */
import { EDITABLE_JOBS, JOBS, pendingHint } from './data';
import { JOB_ICONS } from './job-icon';
import JobSettings, { type JobSettingsProps } from './job-settings';

/**
 * Pick a job for a new connection. A job with settings opens them in its card. Takes the same props as JobSettings.
 *
 * @param props Component props.
 */
const JobPicker = ( props: JobSettingsProps ) => {
	const { value, options, onChange, disabled } = props;
	return (
		<Stack direction="column" gap="lg" role="group" aria-label={ __( 'Job', 'botcreds-agent-access' ) }>
			<Text variant="body-md" render={ <p /> }>
				{ __( 'Pick a job. Every job can also read your site.', 'botcreds-agent-access' ) }
			</Text>
			{ options.jobs.map( job => {
				const { title, description } = JOBS[ job ];
				const pick = () => onChange( { ...value, job } );
				return (
					<CardSettingsGroup
						key={ job }
						title={ title }
						description={ description }
						icon={ JOB_ICONS[ job ] }
						isActive={ job === value.job }
						disabled={ disabled }
						onEnable={ pick }
						onHeaderClick={ pick }
					>
						{ EDITABLE_JOBS.includes( job ) && <JobSettings { ...props } /> }
					</CardSettingsGroup>
				);
			} ) }
			{ options.reviewed.includes( value.job ) && (
				<Notice status="warning" isDismissible={ false }>
					{ pendingHint( value.job ) }
				</Notice>
			) }
		</Stack>
	);
};

export default JobPicker;
