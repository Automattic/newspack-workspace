/**
 * WordPress dependencies
 */
import { Icon, chartBar, layout, pencil, search, settings } from '@wordpress/icons';

/**
 * Internal dependencies
 */
import type { JobId } from './data';
import './job-icon.scss';

export const JOB_ICONS: Record< JobId, JSX.Element > = { look: search, revenue: chartBar, build: layout, titles: pencil, custom: settings };

/**
 * A job's icon in a circle, as on the cards that pick one. Decorative: the job's name always sits beside it.
 *
 * @param props     Component props.
 * @param props.job The job.
 */
const JobIcon = ( { job }: { job: JobId } ) => (
	<span className="newspack-ai-job-icon" aria-hidden="true">
		<Icon icon={ JOB_ICONS[ job ] } />
	</span>
);

export default JobIcon;
