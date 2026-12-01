/**
 * Profile photo: with JavaScript, the Upload photo button opens the file picker and
 * choosing a photo submits the form, marking it busy.
 */

import { enhanceAvatarForm } from './avatar';

/**
 * Render the photo form as the server prints it.
 *
 * @return {Object} The form, its file input and its upload button.
 */
function renderForm() {
	document.body.innerHTML = `
		<form class="newspack-my-account__avatar-form" method="post" enctype="multipart/form-data">
			<label for="newspack_avatar">Profile photo</label>
			<input type="file" id="newspack_avatar" name="newspack_avatar" aria-describedby="newspack_avatar_hint" />
			<span id="newspack_avatar_hint">Shows next to your comments.</span>
			<button type="submit" name="newspack_avatar_action" value="upload">Upload photo</button>
			<button type="submit" name="newspack_avatar_action" value="remove">Remove photo</button>
		</form>
	`;
	const form = document.querySelector( 'form' );
	form.requestSubmit = jest.fn();
	return {
		form,
		input: form.querySelector( 'input[type="file"]' ),
		button: form.querySelector( 'button[value="upload"]' ),
	};
}

describe( 'enhanceAvatarForm', () => {
	it( 'takes the file field out of the tab order and describes the button with the hint', () => {
		const { form, input, button } = renderForm();
		enhanceAvatarForm( form );

		expect( form.classList.contains( 'is-enhanced' ) ).toBe( true );
		expect( input.tabIndex ).toBe( -1 );
		expect( button.getAttribute( 'aria-describedby' ) ).toBe( 'newspack_avatar_hint' );
	} );

	it( 'opens the file picker instead of submitting when the button is pressed', () => {
		const { form, input, button } = renderForm();
		const pick = jest.spyOn( input, 'click' );
		enhanceAvatarForm( form );

		button.click();

		expect( pick ).toHaveBeenCalledTimes( 1 );
		expect( form.requestSubmit ).not.toHaveBeenCalled();
	} );

	it( 'submits with the upload button once a photo is chosen, and shows it busy', () => {
		const { form, input, button } = renderForm();
		enhanceAvatarForm( form );

		Object.defineProperty( input, 'files', { value: [ new File( [ 'x' ], 'photo.jpg', { type: 'image/jpeg' } ) ] } );
		input.dispatchEvent( new Event( 'change' ) );

		expect( form.requestSubmit ).toHaveBeenCalledWith( button );
		expect( form.getAttribute( 'aria-busy' ) ).toBe( 'true' );
		expect( button.classList.contains( 'newspack-ui__button--loading' ) ).toBe( true );
	} );

	it( 'does nothing when the picker is closed without a photo', () => {
		const { form, input } = renderForm();
		enhanceAvatarForm( form );

		Object.defineProperty( input, 'files', { value: [] } );
		input.dispatchEvent( new Event( 'change' ) );

		expect( form.requestSubmit ).not.toHaveBeenCalled();
		expect( form.hasAttribute( 'aria-busy' ) ).toBe( false );
	} );

	it( 'leaves a form without a file field, such as Remove only, untouched', () => {
		document.body.innerHTML = `
			<form class="newspack-my-account__avatar-form" method="post">
				<button type="submit" name="newspack_avatar_action" value="remove">Remove photo</button>
			</form>
		`;
		const form = document.querySelector( 'form' );
		enhanceAvatarForm( form );

		expect( form.classList.contains( 'is-enhanced' ) ).toBe( false );
	} );
} );
