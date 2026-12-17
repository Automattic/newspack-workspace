import matchingFunctions from './matching-functions';

const { date_range: dateRange, boolean, range } = matchingFunctions;

const absolute = date => ( { type: 'absolute', date } );
const relative = days => ( { type: 'relative', days } );

describe( 'date_range matching function', () => {
	beforeEach( () => {
		// Local-time construction: `new Date( '2026-07-28' )` would be parsed as UTC
		// and could land on the 27th or 29th depending on the runner's timezone.
		jest.useFakeTimers().setSystemTime( new Date( 2026, 6, 28, 12, 0, 0 ) );
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'matches a value inside an absolute window', () => {
		const config = { value: { start: absolute( '2026-01-01' ), end: absolute( '2026-12-31' ) } };
		expect( dateRange( { value: '2026-06-15' }, config ) ).toBe( true );
	} );

	it( 'includes both edges of the window', () => {
		const config = { value: { start: absolute( '2026-01-01' ), end: absolute( '2026-12-31' ) } };
		expect( dateRange( { value: '2026-01-01' }, config ) ).toBe( true );
		expect( dateRange( { value: '2026-12-31' }, config ) ).toBe( true );
	} );

	it( 'rejects values outside the window', () => {
		const config = { value: { start: absolute( '2026-01-01' ), end: absolute( '2026-12-31' ) } };
		expect( dateRange( { value: '2025-12-31' }, config ) ).toBe( false );
		expect( dateRange( { value: '2027-01-01' }, config ) ).toBe( false );
	} );

	it( 'treats an absent bound as unbounded', () => {
		expect( dateRange( { value: '1999-01-01' }, { value: { end: absolute( '2026-12-31' ) } } ) ).toBe( true );
		expect( dateRange( { value: '2099-01-01' }, { value: { start: absolute( '2026-01-01' ) } } ) ).toBe( true );
		expect( dateRange( { value: '2026-06-15' }, { value: {} } ) ).toBe( true );
	} );

	it( 'resolves relative bounds against today', () => {
		// "in the last 30 days", evaluated on 2026-07-28.
		const config = { value: { start: relative( -30 ), end: relative( 0 ) } };
		expect( dateRange( { value: '2026-07-28' }, config ) ).toBe( true );
		expect( dateRange( { value: '2026-06-28' }, config ) ).toBe( true );
		expect( dateRange( { value: '2026-06-27' }, config ) ).toBe( false );
		expect( dateRange( { value: '2026-07-29' }, config ) ).toBe( false );
	} );

	it( 'resolves forward-looking relative bounds', () => {
		// "expiring within the next 30 days".
		const config = { value: { start: relative( 0 ), end: relative( 30 ) } };
		expect( dateRange( { value: '2026-08-27' }, config ) ).toBe( true );
		expect( dateRange( { value: '2026-08-28' }, config ) ).toBe( false );
	} );

	it( 'reads the date part of a datetime without converting timezones', () => {
		const config = { value: { start: absolute( '2026-01-15' ), end: absolute( '2026-01-15' ) } };
		expect( dateRange( { value: '2026-01-15T23:30:00-06:00' }, config ) ).toBe( true );
	} );

	it( 'never matches a non-ISO reader value', () => {
		// A legacy un-normalized Mailchimp value slices to a comparable string that
		// sorts below every ISO date, so an unvalidated compare would match here.
		const config = { value: { start: absolute( '2026-01-01' ), end: absolute( '2026-12-31' ) } };
		expect( dateRange( { value: '03/04/2026' }, config ) ).toBe( false );
	} );

	it( 'rejects an ISO-looking prefix with trailing junk, but not a real time', () => {
		const config = { value: { start: absolute( '2026-01-01' ), end: absolute( '2026-12-31' ) } };
		// The normalizer stores these untouched precisely because it could not
		// trust them; matching on the first ten characters would fail open.
		expect( dateRange( { value: '2026-01-15abc' }, config ) ).toBe( false );
		expect( dateRange( { value: '2026-01-15/bogus' }, config ) ).toBe( false );
		expect( dateRange( { value: '2026-01-15 TBD' }, config ) ).toBe( false );
		// A time component in either separator style is not junk.
		expect( dateRange( { value: '2026-01-15 23:30:00' }, config ) ).toBe( true );
		expect( dateRange( { value: '2026-01-15T23:30:00Z' }, config ) ).toBe( true );
	} );

	it( 'trims whitespace and rejects year zero, matching the server side', () => {
		const config = { value: { start: absolute( '2026-01-01' ), end: absolute( '2026-12-31' ) } };
		// The access-rule evaluator trims before validating; agree with it.
		expect( dateRange( { value: ' 2026-01-15' }, config ) ).toBe( true );
		// checkdate() on the PHP side has no year zero.
		expect( dateRange( { value: '0000-01-15' }, { value: { end: absolute( '2026-01-01' ) } } ) ).toBe( false );
	} );

	it( 'rejects a day that does not exist in its month, on either side', () => {
		// The bounded pattern admits '2026-02-30' — it sorts perfectly well between
		// real dates, so as a stored value it would match a window it isn't in, and
		// as a bound it would silently shift one edge of that window.
		expect( dateRange( { value: '2026-02-30' }, { value: { start: absolute( '2026-01-01' ), end: absolute( '2026-12-31' ) } } ) ).toBe( false );
		expect( dateRange( { value: '2026-06-15' }, { value: { start: absolute( '2026-02-30' ) } } ) ).toBe( false );
		expect( dateRange( { value: '2026-06-15' }, { value: { end: absolute( '2026-02-31' ) } } ) ).toBe( false );
		// Feb 29 is a date in a leap year and not otherwise.
		expect( dateRange( { value: '2024-02-29' }, { value: { start: absolute( '2024-01-01' ) } } ) ).toBe( true );
		expect( dateRange( { value: '2026-02-29' }, { value: { start: absolute( '2026-01-01' ) } } ) ).toBe( false );
	} );

	it( 'rejects a digit-shaped but impossible calendar date', () => {
		// '2026-13-45' has the right digit shape but no such month or day. The PHP
		// side stores exactly this kind of value verbatim on a parse failure,
		// expecting the matcher to reject it — an unvalidated compare would instead
		// sort it above every December date, matching this no-upper-bound window.
		const config = { value: { start: absolute( '2026-01-01' ) } };
		expect( dateRange( { value: '2026-13-45' }, config ) ).toBe( false );
	} );

	it( 'accepts a real date with a year below 100, matching the server side', () => {
		// new Date( 26, … ) would map the year into 1926 and reject it, while
		// PHP's checkdate() accepts year 26 — the two sides must agree.
		expect( dateRange( { value: '0026-01-15' }, { value: { end: absolute( '2026-01-01' ) } } ) ).toBe( true );
		expect( dateRange( { value: '0026-02-30' }, { value: { end: absolute( '2026-01-01' ) } } ) ).toBe( false );
	} );

	it( 'never matches an empty or non-string reader value', () => {
		const config = { value: { start: absolute( '2026-01-01' ) } };
		expect( dateRange( { value: '' }, config ) ).toBe( false );
		expect( dateRange( { value: undefined }, config ) ).toBe( false );
		expect( dateRange( { value: 20260615 }, config ) ).toBe( false );
	} );

	it( 'never matches when the criterion value is the wrong shape', () => {
		expect( dateRange( { value: '2026-06-15' }, { value: '2026-06-15' } ) ).toBe( false );
		expect( dateRange( { value: '2026-06-15' }, { value: [ '2026-06-15' ] } ) ).toBe( false );
		expect( dateRange( { value: '2026-06-15' }, { value: null } ) ).toBe( false );
	} );

	it( 'fails closed on a malformed bound rather than widening the window', () => {
		expect( dateRange( { value: '2026-06-15' }, { value: { start: { type: 'absolute' } } } ) ).toBe( false );
		expect( dateRange( { value: '2026-06-15' }, { value: { start: absolute( '15/06/2026' ) } } ) ).toBe( false );
		expect( dateRange( { value: '2026-06-15' }, { value: { end: { type: 'relative', days: 'ten' } } } ) ).toBe( false );
	} );

	it( 'fails closed on a present-but-unusable bound of any type', () => {
		// null, 0 and '' are present bounds that resolve to nothing. The check is
		// on presence, not truthiness: reading them as "no bound set" would widen
		// the window to every reader with a date — a broken "since 2030" segment
		// matching everybody. Neither the wizard nor the schema produces them,
		// but import and the register_meta route accept them.
		expect( dateRange( { value: '2026-06-15' }, { value: { start: null } } ) ).toBe( false );
		expect( dateRange( { value: '2026-06-15' }, { value: { start: 0 } } ) ).toBe( false );
		expect( dateRange( { value: '2026-06-15' }, { value: { start: '' } } ) ).toBe( false );
		expect( dateRange( { value: '2026-06-15' }, { value: { start: {} } } ) ).toBe( false );
		expect( dateRange( { value: '2026-06-15' }, { value: { end: null } } ) ).toBe( false );
	} );

	it( 'fails closed on a relative offset beyond the Date range', () => {
		// The number input is unconstrained, so a nine-digit offset is typeable.
		// setDate() then yields an Invalid Date whose components format to the
		// truthy string 'NaN-NaN-NaN' — as an end bound an unguarded compare reads
		// that as satisfied and matches every reader with a valid date.
		expect( dateRange( { value: '2026-06-15' }, { value: { end: relative( 999999999 ) } } ) ).toBe( false );
		expect( dateRange( { value: '2026-06-15' }, { value: { start: relative( -999999999 ) } } ) ).toBe( false );
	} );

	it( 'still resolves a large but in-range relative offset', () => {
		// Guarding the overflow must not reject ordinary multi-year windows.
		expect( dateRange( { value: '2026-06-15' }, { value: { start: relative( -3650 ) } } ) ).toBe( true );
	} );

	it( 'sorts a distant-past relative bound correctly via a zero-padded year', () => {
		// Year 931 must format as '0931-…' — unpadded it sorts above '2026-…'
		// lexicographically, so the bound would exclude the dates it should include.
		expect( dateRange( { value: '2026-06-15' }, { value: { start: relative( -400000 ) } } ) ).toBe( true );
	} );

	it( 'fails closed once a relative offset leaves four-digit years', () => {
		// A negative year formats with a sign and sorts below every real date; a
		// five-digit one sorts above. Both are rejected rather than compared.
		expect( dateRange( { value: '2026-06-15' }, { value: { start: relative( -1000000 ) } } ) ).toBe( false );
		expect( dateRange( { value: '2026-06-15' }, { value: { end: relative( 10000000 ) } } ) ).toBe( false );
	} );
} );

describe( 'range matching function', () => {
	it( 'matches a number inside the bounds, edges included', () => {
		const config = { value: { min: 1, max: 10 } };
		expect( range( { value: 5 }, config ) ).toBe( true );
		expect( range( { value: 1 }, config ) ).toBe( true );
		expect( range( { value: 10 }, config ) ).toBe( true );
		expect( range( { value: 0 }, config ) ).toBe( false );
		expect( range( { value: 11 }, config ) ).toBe( false );
	} );

	it( 'never matches a reader holding no number, matching the server side', () => {
		// A blank provider field is stored as JSON null, and the store returns null
		// for a key it never held. Neither may read as 0 and pass a max.
		const config = { value: { max: 10 } };
		expect( range( { value: null }, config ) ).toBe( false );
		expect( range( { value: undefined }, config ) ).toBe( false );
		expect( range( { value: '' }, config ) ).toBe( false );
		expect( range( { value: ' ' }, config ) ).toBe( false );
		expect( range( { value: false }, config ) ).toBe( false );
		expect( range( { value: true }, config ) ).toBe( false );
		expect( range( { value: [] }, config ) ).toBe( false );
		expect( range( { value: [ 5 ] }, config ) ).toBe( false );
		expect( range( { value: 'abc' }, config ) ).toBe( false );
		expect( range( { value: '0x5' }, config ) ).toBe( false );
		// Whitespace PHP's is_numeric() does not trim: a non-breaking space, a byte order mark.
		expect( range( { value: '5\u00a0' }, config ) ).toBe( false );
		expect( range( { value: '\ufeff5' }, config ) ).toBe( false );
		expect( range( { value: null }, { value: { min: 0 } } ) ).toBe( false );
	} );

	it( 'reads a numeric string as a number', () => {
		expect( range( { value: '5' }, { value: { max: 10 } } ) ).toBe( true );
		expect( range( { value: ' 5 ' }, { value: { max: 10 } } ) ).toBe( true );
		expect( range( { value: '1e3' }, { value: { min: 100 } } ) ).toBe( true );
		// Bounds saved as strings compare as numbers too: as text, '5' sorts after
		// '10' and '100' before '20'.
		expect( range( { value: '5' }, { value: { min: '1', max: '10' } } ) ).toBe( true );
		expect( range( { value: '100' }, { value: { max: '20' } } ) ).toBe( false );
	} );

	it( 'never matches a reader value too large for a float', () => {
		expect( range( { value: Infinity }, { value: { min: 1 } } ) ).toBe( false );
		expect( range( { value: '1e400' }, { value: { min: 1 } } ) ).toBe( false );
		expect( range( { value: -Infinity }, { value: { max: 10 } } ) ).toBe( false );
		expect( range( { value: NaN }, { value: {} } ) ).toBe( false );
	} );

	it( 'never matches when the segment value is not a set of bounds', () => {
		// A value left from exact matching, before the field was switched to a range.
		expect( range( { value: 500 }, { value: '5' } ) ).toBe( false );
		expect( range( { value: 5 }, { value: 5 } ) ).toBe( false );
		expect( range( { value: 5 }, { value: [ 1, 10 ] } ) ).toBe( false );
		expect( range( { value: 5 }, { value: [ '5' ] } ) ).toBe( false );
		expect( range( { value: 5 }, { value: { min: 1, start: 2 } } ) ).toBe( false );
		expect( range( { value: 5 }, { value: null } ) ).toBe( false );
		expect( range( { value: 5 }, {} ) ).toBe( false );
	} );

	it( 'treats an absent bound as unbounded', () => {
		expect( range( { value: 5 }, { value: {} } ) ).toBe( true );
		expect( range( { value: 5 }, { value: { min: null, max: '' } } ) ).toBe( true );
		expect( range( { value: -5 }, { value: { max: 10 } } ) ).toBe( true );
	} );

	it( 'fails closed on a bound that is present but not a number', () => {
		expect( range( { value: 5 }, { value: { min: 'abc' } } ) ).toBe( false );
		expect( range( { value: 5 }, { value: { max: 'abc' } } ) ).toBe( false );
		expect( range( { value: 5 }, { value: { min: false } } ) ).toBe( false );
	} );
} );

describe( 'boolean matching function', () => {
	it( 'matches Yes against a stored true', () => {
		expect( boolean( { value: true }, { value: 'yes' } ) ).toBe( true );
		expect( boolean( { value: true }, { value: 'no' } ) ).toBe( false );
	} );

	it( 'matches No against a stored false', () => {
		expect( boolean( { value: false }, { value: 'no' } ) ).toBe( true );
		expect( boolean( { value: false }, { value: 'yes' } ) ).toBe( false );
	} );

	it( 'counts a reader with no stored value as No, matching the server side', () => {
		expect( boolean( { value: undefined }, { value: 'no' } ) ).toBe( true );
		expect( boolean( { value: null }, { value: 'yes' } ) ).toBe( false );
	} );

	it( 'reads the stored value the way PHP empty() does', () => {
		expect( boolean( { value: '0' }, { value: 'no' } ) ).toBe( true );
		expect( boolean( { value: 0 }, { value: 'no' } ) ).toBe( true );
		expect( boolean( { value: '' }, { value: 'no' } ) ).toBe( true );
		// PHP decodes both of these to an empty array.
		expect( boolean( { value: [] }, { value: 'no' } ) ).toBe( true );
		expect( boolean( { value: {} }, { value: 'no' } ) ).toBe( true );
		expect( boolean( { value: 1 }, { value: 'yes' } ) ).toBe( true );
	} );

	it( 'reads the segment value without regard to case', () => {
		expect( boolean( { value: true }, { value: 'Yes' } ) ).toBe( true );
		expect( boolean( { value: false }, { value: 'NO' } ) ).toBe( true );
	} );

	it( 'never matches a segment value other than Yes or No', () => {
		expect( boolean( { value: true }, { value: 'true' } ) ).toBe( false );
		expect( boolean( { value: false }, { value: undefined } ) ).toBe( false );
	} );
} );
