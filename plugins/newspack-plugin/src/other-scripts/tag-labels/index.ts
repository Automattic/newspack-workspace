/* globals jQuery */

( function ( $ ) {
	function toggleLabelSetting() {
		const checkbox = $( '.newspack-label-enable input[type="checkbox"]' );
		const labelSettingRow = $( '.newspack-label-setting' );

		if ( checkbox.is( ':checked' ) ) {
			labelSettingRow.show();
			labelSettingRow.find( 'input' ).prop( 'disabled', false );
		} else {
			labelSettingRow.hide();
			labelSettingRow.find( 'input' ).prop( 'disabled', true );
		}
	}

	// Match by name rather than ID: a site can carry an older custom module that
	// renders its own checkbox for the same private-tag setting. Only the add and
	// edit forms count; the Quick Edit template has its own copy of the box.
	const privateCheckboxes = $( '#addtag, #edittag' ).find( 'input[type="checkbox"][name="np_private_tag"]' );

	function togglePrivateNote() {
		$( '.newspack-label-private-note' ).prop( 'hidden', ! privateCheckboxes.is( ':checked' ) );
	}

	// Set initial state on page load, which may differ from the server's if the
	// browser restored the form.
	toggleLabelSetting();
	if ( privateCheckboxes.length ) {
		togglePrivateNote();
	}

	// Update on checkbox change.
	$( '.newspack-label-enable input[type="checkbox"]' ).on( 'change', toggleLabelSetting );
	privateCheckboxes.on( 'change', togglePrivateNote );
} )( jQuery );
