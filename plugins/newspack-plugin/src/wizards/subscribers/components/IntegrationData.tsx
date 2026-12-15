/**
 * What the site's integrations have stored on one reader.
 *
 * For troubleshooting rather than daily use, so each integration is folded away
 * behind a line that says how much is in it. Opened, it lists every enabled
 * incoming field, empty ones included: a missing value is often the answer.
 */

/**
 * WordPress dependencies.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies.
 */
import { CollapsibleGroup } from '../../../../packages/components/src';
import type { ReaderIntegration } from '../types';

const summary = ( { fields, syncing, failed }: ReaderIntegration ): string => {
	if ( failed ) {
		return __( 'This integration’s data could not be read.', 'newspack-plugin' );
	}
	const filled = fields.filter( ( { value } ) => null !== value ).length;
	const count = sprintf(
		// translators: 1: number of fields with a value. 2: total number of fields.
		_n( '%1$d of %2$d field has a value.', '%1$d of %2$d fields have a value.', fields.length, 'newspack-plugin' ),
		filled,
		fields.length
	);
	return syncing
		? count
		: // translators: %s: how many fields have a value, as a full sentence.
		  sprintf( __( '%s Not syncing, so values may be out of date.', 'newspack-plugin' ), count );
};

export default function IntegrationData( { integrations }: { integrations: ReaderIntegration[] } ) {
	return (
		<CollapsibleGroup titleLevel={ 3 }>
			{ integrations.map( integration => (
				<CollapsibleGroup.Item key={ integration.id } title={ integration.name } description={ summary( integration ) }>
					<dl className="newspack-subscribers__integration-fields">
						{ integration.fields.map( ( { key, name, value } ) => (
							<div key={ key } className="newspack-subscribers__integration-field">
								<dt>
									{ name }
									{ name !== key && <span className="newspack-subscribers__muted">{ key }</span> }
								</dt>
								<dd>{ value ?? <span className="newspack-subscribers__muted">{ __( 'No value', 'newspack-plugin' ) }</span> }</dd>
							</div>
						) ) }
					</dl>
				</CollapsibleGroup.Item>
			) ) }
		</CollapsibleGroup>
	);
}
