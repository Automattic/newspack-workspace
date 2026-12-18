/**
 * Internal dependencies
 */
import { jobImage, type JobId } from './data';

/**
 * Decorative: the job's name always sits beside it.
 *
 * @param props      Component props.
 * @param props.job  The job.
 * @param props.size Small or medium.
 */
const JobImage = ( { job, size = 'md' }: { job: JobId; size?: 'sm' | 'md' } ) => (
	<img className={ `newspack-ai__job-image newspack-ai__job-image--${ size }` } src={ jobImage( job ) } alt="" />
);

export default JobImage;
