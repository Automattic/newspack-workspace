/**
 * Internal dependencies.
 */
import { hasNoInstitutionRules } from './institution-rules';

const meta = ( rules = {} ) => ( {
	np_institution_email_domain: '',
	np_institution_ip_range: '',
	np_institution_reader_data: '',
	...rules,
} );

describe( 'hasNoInstitutionRules', () => {
	it( 'is true only when every rule field is blank', () => {
		expect( hasNoInstitutionRules( meta() ) ).toBe( true );
		expect( hasNoInstitutionRules( meta( { np_institution_ip_range: '  ' } ) ) ).toBe( true );
		expect( hasNoInstitutionRules( meta( { np_institution_reader_data: 'org=uni' } ) ) ).toBe( false );
	} );

	// The REST controller answers `meta: {}` to a role that may pick institutions for a block
	// but not see their rules. Reading that as "no rules" would mark every institution.
	it( 'says nothing about rules the server withheld', () => {
		expect( hasNoInstitutionRules( {} ) ).toBe( false );
		expect( hasNoInstitutionRules( undefined ) ).toBe( false );
	} );
} );
