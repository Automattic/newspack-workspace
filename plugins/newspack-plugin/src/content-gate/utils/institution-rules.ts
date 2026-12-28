/**
 * Whether an institution can match any reader, shared by the Institutions screens and the
 * option list the gate and block pickers fetch.
 */

const INSTITUTION_RULE_KEYS = [ 'np_institution_email_domain', 'np_institution_ip_range', 'np_institution_reader_data' ];

/**
 * Whether an institution has no access rules, and so matches no reader.
 *
 * False when a rule field is missing: the server withholds them from users who can pick
 * institutions for a block but can't manage Access Control, and that says nothing about
 * the rules themselves.
 *
 * @param meta The institution's meta, as the REST API returns it.
 */
export const hasNoInstitutionRules = ( meta?: Record< string, unknown > ): boolean =>
	INSTITUTION_RULE_KEYS.every( key => {
		const value = meta?.[ key ];
		return 'string' === typeof value && '' === value.trim();
	} );
